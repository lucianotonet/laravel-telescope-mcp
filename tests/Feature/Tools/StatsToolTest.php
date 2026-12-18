<?php

use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use LucianoTonet\TelescopeMcp\Mcp\Tools\StatsTool;
use Tests\Helpers\TelescopeTestHelpers;

beforeEach(function () {
    // The other tool tests mock the repository; this one counts real rows, so
    // the Telescope tables must exist on the testbench database.
    $this->artisan('migrate', [
        '--path' => 'vendor/laravel/telescope/database/migrations',
        '--realpath' => true,
        '--force' => true,
    ]);
});

test('stats tool counts entries per hourly bucket with exact SQL', function () {
    // Fixed times keep the fixture in one bucket regardless of when the test
    // runs; relative times would split across hours near an hour boundary.
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => '2026-12-18 11:40:00',
    ]);
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => '2026-12-18 11:50:00',
    ]);
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'request',
        'created_at' => '2026-12-18 11:55:00',
    ]);
    // Outside the window
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => '2026-12-15 12:00:00',
    ]);

    $response = (new StatsTool())->handle(new Request([
        'since' => '2026-12-18 11:00:00',
        'until' => '2026-12-18 12:00:00',
    ]));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Telescope Entry Counts (hourly, all types):')
        ->toContain('Exact SQL aggregation over the entries table.')
        ->toContain('exception 2')
        ->toContain('request 1');

    $jsonText = trim(substr($text, (int) strpos($text, '--- JSON Data ---') + strlen('--- JSON Data ---')));
    $json = json_decode($jsonText, true);
    $bucket = $json['buckets'][0];
    expect($json['group_by'])->toBe('hour');
    expect($bucket['total'])->toBe(3);
    expect((array) $bucket['types'])->toBe(['exception' => 2, 'request' => 1]);
    expect(strlen($bucket['bucket']))->toBe(13);
});

test('stats tool honours the type filter', function () {
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'exception']);
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'request']);

    $response = (new StatsTool())->handle(new Request(['type' => 'exception']));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('(hourly, type: exception)')
        ->toContain('exception 1')
        ->not->toContain('request 1');
});

test('stats tool supports daily buckets', function () {
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => '2026-12-17 10:00:00',
    ]);
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => '2026-12-18 10:00:00',
    ]);

    $response = (new StatsTool())->handle(new Request([
        'group_by' => 'day',
        'since' => '2026-12-17 09:00:00',
        'until' => '2026-12-18 11:00:00',
    ]));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('(daily, all types)');

    $jsonText = trim(substr($text, (int) strpos($text, '--- JSON Data ---') + strlen('--- JSON Data ---')));
    $json = json_decode($jsonText, true);
    expect(count($json['buckets']))->toBe(2);
    expect($json['group_by'])->toBe('day');
    expect(strlen($json['buckets'][0]['bucket']))->toBe(10);
    expect(array_column($json['buckets'], 'bucket'))->toBe(['2026-12-18', '2026-12-17']);
});

test('stats tool counts only entries kept on Telescope index', function () {
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => '2026-12-18 11:10:00',
    ]);
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => '2026-12-18 11:20:00',
        'should_display_on_index' => false,
    ]);

    $response = (new StatsTool())->handle(new Request([
        'since' => '2026-12-18 11:00:00',
        'until' => '2026-12-18 12:00:00',
    ]));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('exception 1')
        ->not->toContain('exception 2');

    $empty = (new StatsTool())->handle(new Request([
        'since' => '2026-12-18 11:15:00',
        'until' => '2026-12-18 11:25:00',
    ]));
    expect($empty->content()->toArray()['text'] ?? '')->toContain('No entries found in the window.');
});

test('stats tool converts a timezone offset to the application timezone', function () {
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => '2026-12-18 18:30:00',
    ]);

    // 15:00 in -03:00 is 18:00 UTC, where Telescope stored the entry.
    $response = (new StatsTool())->handle(new Request([
        'since' => '2026-12-18T15:00:00-03:00',
        'until' => '2026-12-18T15:59:59-03:00',
    ]));
    $text = $response->content()->toArray()['text'] ?? '';
    $json = json_decode(trim(substr($text, (int) strpos($text, '--- JSON Data ---') + strlen('--- JSON Data ---'))), true);

    expect($text)->toContain('Window: 2026-12-18 18:00:00 → 2026-12-18 18:59:59 (UTC)')
        ->toContain('2026-12-18 18')
        ->toContain('exception 1')
        ->toContain('should_display_on_index');
    expect($json['window']['timezone'])->toBe('UTC');
});

test('stats buckets are ordered newest first and types alphabetically', function () {
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'view', 'created_at' => '2026-12-18 11:10:00']);
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'cache', 'created_at' => '2026-12-18 11:20:00']);
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'view', 'created_at' => '2026-12-18 10:10:00']);

    $response = (new StatsTool())->handle(new Request([
        'since' => '2026-12-18 10:00:00',
        'until' => '2026-12-18 12:00:00',
    ]));
    $text = $response->content()->toArray()['text'] ?? '';
    $json = json_decode(trim(substr($text, (int) strpos($text, '--- JSON Data ---') + strlen('--- JSON Data ---'))), true);

    expect(array_column($json['buckets'], 'bucket'))->toBe(['2026-12-18 11', '2026-12-18 10']);
    expect(array_keys((array) $json['buckets'][0]['types']))->toBe(['cache', 'view']);
});

test('stats bucket expression adapts to each database driver', function (string $driver, string $groupBy, string $expected) {
    DB::shouldReceive('connection')->andReturnSelf();
    DB::shouldReceive('getDriverName')->andReturn($driver);

    $tool = new StatsTool();
    $method = new ReflectionMethod($tool, 'bucketExpression');
    $method->setAccessible(true);

    expect($method->invoke($tool, 'mysql', $groupBy))->toBe($expected);
})->with([
    'mysql hour' => ['mysql', 'hour', 'SUBSTR(created_at, 1, 13)'],
    'sqlite day' => ['sqlite', 'day', 'SUBSTR(created_at, 1, 10)'],
    'postgres hour' => ['pgsql', 'hour', 'SUBSTRING(CAST(created_at AS TEXT), 1, 13)'],
    'sql server hour' => ['sqlsrv', 'hour', 'CONVERT(VARCHAR(13), created_at, 120)'],
    'sql server day' => ['sqlsrv', 'day', 'CONVERT(VARCHAR(10), created_at, 120)'],
]);

test('stats tool reports an empty window honestly', function () {
    $response = (new StatsTool())->handle(new Request(['since' => '2030-01-01', 'until' => '2030-01-02']));

    expect($response->content()->toArray()['text'] ?? '')->toContain('No entries found in the window.')
        ->toContain('"buckets": []');
});

test('an invalid group_by fails clearly', function () {
    $response = (new StatsTool())->handle(new Request(['group_by' => 'week']));

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain("group_by must be 'hour' or 'day'");
});

test('a non-string type is rejected cleanly', function () {
    foreach ([123, ['exception'], true] as $type) {
        $response = (new StatsTool())->handle(new Request(['type' => $type]));

        expect($response->isError())->toBeTrue();
        expect($response->content()->toArray()['text'] ?? '')->toContain('type must be a string');
    }
});

test('stats tool refuses a reversed window', function () {
    $response = (new StatsTool())->handle(new Request(['since' => '-1 hour', 'until' => '-2 hours']));

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain('since must be earlier than or equal to until');
});
