<?php

use LucianoTonet\TelescopeMcp\Support\ResultSummarizer;

test('summarize counts rows by key, sorts by count and keeps a recent sample', function () {
    $rows = [
        ['class' => 'RuntimeException', 'message' => 'first'],
        ['class' => 'ParseError', 'message' => 'second'],
        ['class' => 'RuntimeException', 'message' => 'third'],
        ['class' => 'TypeError', 'message' => 'fourth'],
    ];

    $summary = ResultSummarizer::summarize($rows, 'class', 2);

    expect($summary['total'])->toBe(4);
    expect($summary['breakdown'])->toBe([
        'RuntimeException' => 2,
        'ParseError' => 1,
        'TypeError' => 1,
    ]);
    expect($summary['recent'])->toBe(array_slice($rows, 0, 2));
});

test('summarize accepts a custom key function', function () {
    $rows = [
        ['sql' => 'select * from users'],
        ['sql' => 'SELECT  *   FROM users'],
        ['sql' => 'select * from posts'],
    ];

    $summary = ResultSummarizer::summarize($rows, 'sql', 3, fn($sql) => strtoupper(ResultSummarizer::short($sql, 60)));

    expect($summary['breakdown'])->toBe([
        'SELECT * FROM USERS' => 2,
        'SELECT * FROM POSTS' => 1,
    ]);
});

test('key falls back to Unknown for values that cannot be printed', function () {
    expect(ResultSummarizer::key(null))->toBe('Unknown');
    expect(ResultSummarizer::key([]))->toBe('Unknown');
    expect(ResultSummarizer::key(''))->toBe('Unknown');
    expect(ResultSummarizer::key(false))->toBe('false');
    expect(ResultSummarizer::key(500))->toBe('500');
});

test('short collapses whitespace and truncates long values', function () {
    expect(ResultSummarizer::short("  a\n  b  "))->toBe('a b');
    expect(ResultSummarizer::short(str_repeat('x', 10), 6))->toBe('xxx...');
    expect(ResultSummarizer::short(null))->toBe('');
});
