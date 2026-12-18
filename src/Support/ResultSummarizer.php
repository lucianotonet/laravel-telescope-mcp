<?php

namespace LucianoTonet\TelescopeMcp\Support;

/**
 * Turn a list of formatted rows into a compact breakdown plus a small sample.
 */
class ResultSummarizer
{
    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{total: int, breakdown: array<string, int>, recent: array<int, array<string, mixed>>}
     */
    public static function summarize(array $rows, string $groupBy, int $sampleSize = 3, ?callable $groupKey = null): array
    {
        $counts = [];

        foreach ($rows as $row) {
            $value = $row[$groupBy] ?? null;
            $key = $groupKey !== null
                ? (string) $groupKey($value, $row)
                : self::key($value);

            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        arsort($counts);

        return [
            'total' => count($rows),
            'breakdown' => $counts,
            'recent' => array_slice($rows, 0, $sampleSize),
        ];
    }

    /** A short, printable version of a value used as a breakdown key. */
    public static function key(mixed $value): string
    {
        if (is_array($value) || is_object($value) || $value === null || $value === '') {
            return 'Unknown';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return self::short((string) $value, 80);
    }

    /** Collapse whitespace and truncate so one entry stays on one line. */
    public static function short(mixed $value, int $length = 80): string
    {
        if ($value === null) {
            return '';
        }

        if (is_array($value) || is_object($value)) {
            $value = json_encode($value);
        }

        $text = preg_replace('/\s+/', ' ', trim((string) $value)) ?? '';

        return strlen($text) > $length ? substr($text, 0, $length - 3) . '...' : $text;
    }
}
