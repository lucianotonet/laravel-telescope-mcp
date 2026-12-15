<?php

namespace LucianoTonet\TelescopeMcp\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryType;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\BatchQuerySupport;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\PagingSupport;
use LucianoTonet\TelescopeMcp\Support\DateFormatter;

/**
 * Tool for interacting with notifications recorded by Telescope
 */
class NotificationsTool extends Tool
{
    use BatchQuerySupport;
    use PagingSupport;

    protected string $name = 'notifications';
    protected string $title = 'Telescope Notifications';
    protected string $description = 'Lists and analyzes notifications recorded by Telescope.';

    public function handle(Request $request, EntriesRepository $repository): Response
    {
        try {
            if ($id = $request->get('id')) {
                $includeRelated = $request->boolean('include_related', true);
                return $this->getNotificationDetails($id, $includeRelated, $repository);
            }
            return $this->listNotifications($request, $repository);
        } catch (\Exception $e) {
            return Response::error('Error: ' . $e->getMessage());
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->description('ID of specific notification'),
            'limit' => $schema->integer()->default(50)->description('Max notifications'),
            'channel' => $schema->string()->description('Filter by channel (mail, database, etc.), within 100 notifications at a time (see before)'),
            'status' => $schema->string()->enum(['sent', 'failed'])->description('Filter by status. Telescope records only sent notifications, so sent matches every one and failed matches none'),
            'before' => $schema->integer()->description('Only notifications recorded before this sequence number, the cursor Telescope\'s dashboard uses to load older entries. A filtered search that reads 100 notifications gives the number to pass here to keep searching'),
            'include_related' => $schema->boolean()->default(true),
        ];
    }

    protected function listNotifications(Request $request, EntriesRepository $repository): Response
    {
        if ($refused = $this->refuseNegativeLimit($request)) {
            return $refused;
        }

        $limit = min($request->integer('limit', 50), 100);
        $channel = (string) $request->get('channel');
        $status = (string) $request->get('status');

        // NotificationWatcher tags entries with the notifiable, not the channel or
        // status, so filter on the entry content instead.
        $filter = null;
        if ($channel !== '' || $status !== '') {
            $filter = function ($entry) use ($channel, $status): bool {
                $content = is_array($entry->content) ? $entry->content : [];

                if ($channel !== '' && strcasecmp((string) ($content['channel'] ?? ''), $channel) !== 0) {
                    return false;
                }

                // NotificationWatcher only records NotificationSent, so every entry was sent.
                return $status === '' || strcasecmp($status, 'sent') === 0;
            };
        }

        $read = $this->readEntries($repository, EntryType::NOTIFICATION, $request, $limit, $filter);
        if ($read['empty']) {
            return Response::text("No notifications found.");
        }

        $notifications = [];
        foreach (array_slice($read['matches'], 0, $limit) as $entry) {
            $content = is_array($entry->content) ? $entry->content : [];
            $notifications[] = [
                'id' => $entry->id,
                'channel' => $content['channel'] ?? 'Unknown',
                'notification' => $content['notification'] ?? 'Unknown',
                'notifiable' => $content['notifiable'] ?? 'Unknown',
                'created_at' => DateFormatter::format($entry->createdAt ?? null),
            ];
        }

        $table = "Notifications:\n\n";
        $table .= sprintf(
            "%-5s %-15s %-30s %-30s %-20s\n",
            "ID",
            "Channel",
            "Notifiable",
            "Notification",
            "Created At"
        );
        $table .= str_repeat("-", 120) . "\n";

        foreach ($notifications as $notif) {
            $notifiable = strlen($notif['notifiable']) > 30 ? substr($notif['notifiable'], 0, 27) . "..." : $notif['notifiable'];
            $notification = strlen($notif['notification']) > 30 ? substr($notif['notification'], 0, 27) . "..." : $notif['notification'];

            $table .= sprintf(
                "%-5s %-15s %-30s %-30s %-20s\n",
                $notif['id'],
                $notif['channel'],
                $notifiable,
                $notification,
                $notif['created_at']
            );
        }

        $table .= $this->carryOnNote($read, $limit, 'notifications');
        $table .= "\n\n--- JSON Data ---\n" . json_encode(['total' => count($notifications), 'notifications' => $notifications], JSON_PRETTY_PRINT);
        return Response::text($table);
    }

    protected function getNotificationDetails(string $id, bool $includeRelated, EntriesRepository $repository): Response
    {
        $entry = $repository->find($id);
        if (!$entry) {
            return Response::error("Notification not found: {$id}");
        }

        $content = is_array($entry->content) ? $entry->content : [];
        $createdAt = DateFormatter::format($entry->createdAt ?? null);

        $output = "Notification Details:\n\n";
        $output .= "ID: {$entry->id}\n";
        $output .= "Channel: " . ($content['channel'] ?? 'Unknown') . "\n";
        $output .= "Notification: " . ($content['notification'] ?? 'Unknown') . "\n";
        $output .= "Notifiable: " . ($content['notifiable'] ?? 'Unknown') . "\n";
        $output .= "Created At: {$createdAt}\n";

        $relatedSummary = [];
        if ($includeRelated && isset($entry->batchId) && $entry->batchId) {
            $summary = $this->getBatchSummary($entry->batchId);
            $typeLabels = ['query' => 'Queries', 'log' => 'Logs', 'cache' => 'Cache Operations',
                'model' => 'Model Events', 'view' => 'Views', 'exception' => 'Exceptions',
                'event' => 'Events', 'job' => 'Jobs', 'mail' => 'Mails',
                'request' => 'Requests', 'redis' => 'Redis Operations'];

            $output .= "\n--- Related Entries ---\n";
            $hasRelated = false;
            foreach ($summary as $type => $count) {
                if ($type !== 'notification') {
                    $label = $typeLabels[$type] ?? ucfirst($type);
                    $output .= "- {$label}: {$count}\n";
                    $relatedSummary[$type] = $count;
                    $hasRelated = true;
                }
            }
            if (!$hasRelated) {
                $output .= "(No related entries found)\n";
            }
        }

        $output .= "\n";

        // Response (if available)
        if (!empty($content['response'])) {
            $output .= "Response:\n" . json_encode($content['response'], JSON_PRETTY_PRINT) . "\n\n";
        }

        // Exception (if failed)
        if (!empty($content['exception'])) {
            $output .= "Exception:\n";
            $output .= "Message: " . ($content['exception']['message'] ?? 'Unknown') . "\n";
            if (!empty($content['exception']['trace'])) {
                $output .= "Stack Trace:\n" . implode("\n", array_slice($content['exception']['trace'], 0, 5)) . "\n";
                if (count($content['exception']['trace']) > 5) {
                    $output .= "... (truncated)\n";
                }
            }
            $output .= "\n";
        }

        // Data
        if (!empty($content['data'])) {
            $output .= "Data:\n" . json_encode($content['data'], JSON_PRETTY_PRINT) . "\n";
        }

        $jsonData = [
            'id' => $entry->id,
            'batch_id' => $entry->batchId ?? null,
            'channel' => $content['channel'] ?? 'Unknown',
            'notification' => $content['notification'] ?? 'Unknown',
            'notifiable' => $content['notifiable'] ?? 'Unknown',
            'created_at' => $createdAt,
        ];
        if (!empty($relatedSummary)) {
            $jsonData['related_entries'] = $relatedSummary;
        }

        $output .= "\n\n--- JSON Data ---\n" . json_encode($jsonData, JSON_PRETTY_PRINT);
        return Response::text($output);
    }
}
