<?php

namespace LucianoTonet\TelescopeMcp\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryType;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\PagingSupport;
use LucianoTonet\TelescopeMcp\Support\DateFormatter;

/**
 * Tool for interacting with batch operations recorded by Telescope
 */
class BatchesTool extends Tool
{
    use PagingSupport;

    protected string $name = 'batches';
    protected string $title = 'Telescope Batches';
    protected string $description = 'Lists and analyzes batch operations recorded by Telescope.';

    public function handle(Request $request, EntriesRepository $repository): Response
    {
        try {
            if ($id = $request->get('id')) {
                return $this->getBatchDetails($id, $repository);
            }
            return $this->listBatches($request, $repository);
        } catch (\Exception $e) {
            return Response::error('Error: ' . $e->getMessage());
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->description('ID of specific batch operation'),
            'limit' => $schema->integer()->default(50)->description('Maximum number of batch operations to return'),
            'status' => $schema->string()->enum(['pending', 'processing', 'finished', 'failed', 'cancelled'])->description('Filter by batch status, within 100 batches at a time (see before)'),
            'name' => $schema->string()->description('Filter by batch name (partial match), within 100 batches at a time (see before)'),
            'before' => $schema->integer()->description('Only batches recorded before this sequence number, the cursor Telescope\'s dashboard uses to load older entries. A filtered search that reads 100 batches gives the number to pass here to keep searching'),
        ];
    }

    protected function listBatches(Request $request, EntriesRepository $repository): Response
    {
        if ($refused = $this->refuseNegativeLimit($request)) {
            return $refused;
        }

        $limit = min($request->integer('limit', 50), 100);
        $status = (string) $request->get('status');
        $name = (string) $request->get('name');

        // BatchWatcher records no tags and no status, so filter on the batch's own
        // fields instead and work the status out from its counts.
        $filter = null;
        if ($status !== '' || $name !== '') {
            $filter = function ($entry) use ($status, $name): bool {
                $batch = $this->batchState($entry);

                if ($name !== '' && stripos((string) ($batch['name'] ?? ''), $name) === false) {
                    return false;
                }

                return $status === '' || strcasecmp($this->batchStatus($batch), $status) === 0;
            };
        }

        $read = $this->readEntries($repository, EntryType::BATCH, $request, $limit, $filter);

        if ($read['empty']) {
            return Response::text("No batch operations found.");
        }

        $batches = [];
        foreach (array_slice($read['matches'], 0, $limit) as $entry) {
            $content = $this->batchState($entry);
            $createdAt = DateFormatter::format($entry->createdAt);

            $name = $content['name'] ?? 'Unknown';
            $status = $this->batchStatus($content);
            $totalJobs = $content['totalJobs'] ?? 0;
            $pendingJobs = $content['pendingJobs'] ?? 0;
            $failedJobs = $content['failedJobs'] ?? 0;
            // Laravel keeps failed jobs in pendingJobs, so finished is total minus pending.
            $finishedJobs = $totalJobs - $pendingJobs;

            $batches[] = [
                'id' => $entry->id,
                'name' => $name,
                'status' => $status,
                'total' => $totalJobs,
                'finished' => $finishedJobs,
                'pending' => $pendingJobs,
                'failed' => $failedJobs,
                'created_at' => $createdAt,
            ];
        }

        $table = "Batch Operations:\n\n";
        $table .= sprintf(
            "%-5s %-30s %-10s %-8s %-8s %-8s %-8s %-20s\n",
            "ID",
            "Name",
            "Status",
            "Total",
            "Done",
            "Pending",
            "Failed",
            "Created At"
        );
        $table .= str_repeat("-", 105) . "\n";

        foreach ($batches as $batch) {
            $statusStr = strtoupper($batch['status']);
            switch (strtolower($batch['status'])) {
                case 'failed':
                    $statusStr .= ' [!]';
                    break;
                case 'finished':
                    $statusStr .= ' [✓]';
                    break;
                case 'processing':
                    $statusStr .= ' [→]';
                    break;
            }

            $name = $this->safeString($batch['name']);
            if (strlen($name) > 30) {
                $name = substr($name, 0, 27) . "...";
            }

            $table .= sprintf(
                "%-5s %-30s %-10s %-8d %-8d %-8d %-8d %-20s\n",
                $batch['id'],
                $name,
                $statusStr,
                $batch['total'],
                $batch['finished'],
                $batch['pending'],
                $batch['failed'],
                $batch['created_at']
            );
        }

        $table .= $this->carryOnNote($read, $limit, 'batches');

        return Response::text($table);
    }

    /**
     * The batch's fields as Telescope recorded them. Telescope refreshes them
     * each time one of the batch's jobs is processed or fails (JobWatcher's
     * updateBatch()), so they stay current wherever the workers record.
     *
     * @return array<string, mixed>
     */
    protected function batchState(object $entry): array
    {
        return is_array($entry->content) ? $entry->content : [];
    }

    /**
     * The batch's status from its counts, as Telescope's batch list works it out:
     * failed once a job fails (Laravel also cancels the batch then, unless it
     * allows failures), cancelled, finished when none are pending, processing
     * once one has run, and pending until then.
     *
     * @param  array<string, mixed>  $batch
     */
    protected function batchStatus(array $batch): string
    {
        $total = (int) ($batch['totalJobs'] ?? 0);
        $pending = (int) ($batch['pendingJobs'] ?? 0);

        return match (true) {
            (int) ($batch['failedJobs'] ?? 0) > 0 => 'failed',
            ! empty($batch['cancelledAt']) => 'cancelled',
            ! empty($batch['finishedAt']) || ($total > 0 && $pending === 0) => 'finished',
            $pending < $total => 'processing',
            default => 'pending',
        };
    }

    protected function getBatchDetails(string $id, EntriesRepository $repository): Response
    {
        $entry = $repository->find($id);
        if (!$entry) {
            return Response::error("Batch operation not found: {$id}");
        }

        $content = $this->batchState($entry);

        $output = "Batch Operation Details:\n\n";
        $output .= "ID: {$entry->id}\n";
        $output .= "Name: " . ($content['name'] ?? 'Unknown') . "\n";
        $output .= "Status: " . strtoupper($this->batchStatus($content)) . "\n";

        $totalJobs = $content['totalJobs'] ?? 0;
        $pendingJobs = $content['pendingJobs'] ?? 0;
        $failedJobs = $content['failedJobs'] ?? 0;
        // Laravel keeps failed jobs in pendingJobs, as Batch::processedJobs() counts them.
        $finishedJobs = $totalJobs - $pendingJobs;

        $output .= "\nProgress:\n";
        $output .= "Total Jobs: {$totalJobs}\n";
        $output .= "Finished Jobs: {$finishedJobs}\n";
        $output .= "Pending Jobs: {$pendingJobs}\n";
        $output .= "Failed Jobs: {$failedJobs}\n";

        if ($totalJobs > 0) {
            $progress = ($finishedJobs / $totalJobs) * 100;
            $output .= "Completion: " . number_format($progress, 1) . "%\n";
        }

        $createdAt = DateFormatter::format($entry->createdAt);
        $output .= "\nCreated At: {$createdAt}\n";

        if (!empty($content['options'])) {
            $output .= "\nOptions:\n" . json_encode($content['options'], JSON_PRETTY_PRINT) . "\n";
        }

        // Telescope stores failedJobs as a count, so there is only a list to show
        // when content holds one.
        if ($failedJobs > 0 && is_array($content['failedJobs'] ?? null)) {
            $output .= "\nFailed Jobs:\n";
            foreach ($content['failedJobs'] as $job) {
                $output .= "- Job: " . ($job['name'] ?? 'Unknown') . "\n";
                $output .= "  Error: " . ($job['error'] ?? 'Unknown error') . "\n";
                if (!empty($job['stack'])) {
                    $output .= "  Stack Trace:\n    " . implode("\n    ", array_slice($job['stack'], 0, 5)) . "\n";
                    if (count($job['stack']) > 5) {
                        $output .= "    ... (truncated)\n";
                    }
                }
                $output .= "\n";
            }
        }

        return Response::text($output);
    }

    protected function safeString($value): string
    {
        if (!is_string($value)) {
            return (string) $value;
        }
        return $value;
    }
}
