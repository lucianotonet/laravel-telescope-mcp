<?php

namespace LucianoTonet\TelescopeMcp\Mcp\Tools\Traits;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use LucianoTonet\TelescopeMcp\Support\ResultSummarizer;

/**
 * Optional compact output for list tools whose full response can be large.
 *
 * The default stays `full`, so existing clients keep receiving the table and
 * the complete JSON data. `mode: summary` trades the full rows for counts by
 * type and a few recent examples.
 */
trait SummarySupport
{
    protected function summaryRequested(Request $request): bool
    {
        return strtolower((string) $request->get('mode', 'full')) === 'summary';
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $context
     */
    protected function summaryResponse(
        string $heading,
        array $rows,
        string $groupBy,
        string $labelField,
        array $context = [],
        ?callable $groupKey = null,
        string $atField = 'created_at',
        string $scanNote = ''
    ): Response {
        $summary = ResultSummarizer::summarize($rows, $groupBy, 3, $groupKey, $atField);
        $total = $summary['total'];

        $output = "{$heading} (summary):\n\n";
        $output .= "Scanned {$total} entries.\n";
        $output .= "Breakdown by {$groupBy}:\n";

        foreach ($summary['breakdown'] as $key => $count) {
            $percent = $total > 0 ? number_format($count / $total * 100, 1) : '0.0';
            $output .= "- " . ResultSummarizer::short($key, 80) . ": {$count} ({$percent}%)\n";
        }

        $output .= "\nMost recent 3:\n";
        foreach ($summary['recent'] as $row) {
            $key = ResultSummarizer::short($row[$groupBy] ?? 'Unknown', 60);
            $label = ResultSummarizer::short($row[$labelField] ?? '');
            $at = ResultSummarizer::short($row[$atField] ?? $row['created_at'] ?? 'Unknown', 19);
            $output .= "- [{$at}] {$key}: {$label}\n";
        }

        $output .= $scanNote;
        $output .= "\nTip: omit mode=summary to get the full table and JSON data.";

        $json = array_merge([
            'total' => $total,
            // PHP turns numeric string keys into integers, which json_encode()
            // would print as a list; an object cast keeps every status/class
            // label explicit, and empty breakdowns always encode as {}.
            'breakdown' => (object) $summary['breakdown'],
            'recent' => $summary['recent'],
        ], $context);

        return Response::text($output . "\n\n--- JSON Data ---\n" . json_encode($json, JSON_PRETTY_PRINT));
    }
}
