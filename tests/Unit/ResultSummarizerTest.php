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

    $summary = ResultSummarizer::summarize($rows, 'sql', 3, [ResultSummarizer::class, 'shape']);

    expect($summary['breakdown'])->toBe([
        'SELECT * FROM USERS' => 2,
        'SELECT * FROM POSTS' => 1,
    ]);
});

test('distinct statements that share a long prefix never share a bucket', function () {
    $long = 'select id, username, email, created_at, updated_at, deleted_at from ';
    $rows = [
        ['sql' => $long . 'users'],
        ['sql' => $long . 'posts'],
    ];

    $summary = ResultSummarizer::summarize($rows, 'sql', 3, [ResultSummarizer::class, 'shape']);

    expect($summary['breakdown'])->toBe([
        strtoupper(ResultSummarizer::key($long . 'users')) => 1,
        strtoupper(ResultSummarizer::key($long . 'posts')) => 1,
    ]);
});

test('the recent sample follows recorded time, not input order', function () {
    $rows = [
        ['class' => 'A', 'occurred_at' => '2026-12-18 08:00:00'],
        ['class' => 'B', 'occurred_at' => '2026-12-18 10:00:00'],
        ['class' => 'C', 'occurred_at' => '2026-12-18 12:00:00'],
        ['class' => 'D', 'occurred_at' => '2026-12-18 09:00:00'],
    ];

    $summary = ResultSummarizer::summarize($rows, 'class', 3, null, 'occurred_at');

    expect(array_column($summary['recent'], 'class'))->toBe(['C', 'B', 'D']);
});

test('numeric grouping keys survive json_encode as an object', function () {
    $summary = ResultSummarizer::summarize([
        ['status' => '0', 'uri' => '/x'],
    ], 'status', 3);

    $encoded = json_encode(['breakdown' => (object) $summary['breakdown']]);

    expect($encoded)->toBe('{"breakdown":{"0":1}}');
});

test('truncation keeps UTF-8 characters whole so json_encode never fails', function () {
    $text = "select 'a' " . str_repeat('a', 48) . 'ééé';

    $key = ResultSummarizer::short($text, 60);

    expect(json_encode(['key' => $key]))->not->toBeFalse();
    expect(mb_substr($key, 0, 1))->toBe('s');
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
