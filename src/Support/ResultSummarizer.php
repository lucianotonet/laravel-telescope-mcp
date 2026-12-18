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
    public static function summarize(
        array $rows,
        string $groupBy,
        int $sampleSize = 3,
        ?callable $groupKey = null,
        string $atField = 'created_at'
    ): array {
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
            'recent' => array_slice(self::mostRecent($rows, $atField), 0, $sampleSize),
        ];
    }

    /**
     * The sample is chosen by recorded time, not by input order: request-scoped
     * listings come oldest-first while global ones come newest-first.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    protected static function mostRecent(array $rows, string $atField): array
    {
        usort($rows, function (array $a, array $b) use ($atField): int {
            $atA = self::timeValue($a, $atField);
            $atB = self::timeValue($b, $atField);

            if ($atA === $atB) {
                return 0;
            }

            if ($atB === null) {
                return -1;
            }

            if ($atA === null) {
                return 1;
            }

            return strcmp($atB, $atA);
        });

        return $rows;
    }

    protected static function timeValue(array $row, string $atField): ?string
    {
        $at = $row[$atField] ?? $row['created_at'] ?? null;
        $at = is_array($at) || is_object($at) ? null : trim((string) $at);

        return $at === '' ? null : $at;
    }

    /** A printable version of a value used as a breakdown key. Not truncated: distinct values must not share a bucket. */
    public static function key(mixed $value): string
    {
        if (is_array($value) || is_object($value) || $value === null || $value === '') {
            return 'Unknown';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        $key = preg_replace('/\s+/', ' ', trim((string) $value)) ?? '';

        return $key === '' ? 'Unknown' : $key;
    }

    /**
     * The complete normalised form of a value (whitespace collapsed, uppercased),
     * used as a grouping key: two different statements must never share a
     * bucket. Truncate only when displaying, with short().
     */
    public static function shape(mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'Unknown';
        }

        if (is_array($value) || is_object($value)) {
            $value = json_encode($value);
        }

        return strtoupper(self::key($value) === 'Unknown' ? 'Unknown' : self::key($value));
    }

    /** Collapse whitespace and truncate on UTF-8 character boundaries so one entry stays on one line. */
    public static function short(mixed $value, int $length = 80): string
    {
        if ($value === null) {
            return '';
        }

        if (is_array($value) || is_object($value)) {
            $value = json_encode($value);
        }

        $text = preg_replace('/\s+/', ' ', trim((string) $value)) ?? '';

        if (mb_strlen($text) > $length) {
            $text = mb_substr($text, 0, $length - 3) . '...';
        }

        return $text;
    }
}
