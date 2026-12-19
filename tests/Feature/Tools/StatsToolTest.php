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
    'postgres hour' => ['pgsql', 'hour', "to_char(created_at, 'YYYY-MM-DD HH24')"],
    'postgres day' => ['pgsql', 'day', "to_char(created_at, 'YYYY-MM-DD')"],
    'sql server hour' => ['sqlsrv', 'hour', 'CONVERT(VARCHAR(13), created_at, 120)'],
    'sql server day' => ['sqlsrv', 'day', 'CONVERT(VARCHAR(10), created_at, 120)'],
]);

test('stats tool rejects an inverted window after applying the default until', function () {
    $response = (new StatsTool())->handle(new Request(['since' => '2030-01-01']));

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain('since must be earlier than or equal to until');
});

test('stats tool rounds a fractional lower bound up and keeps whole seconds inclusive', function () {
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => '2026-12-18 11:00:00',
    ]);
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => '2026-12-18 11:00:01',
    ]);

    $fractional = (new StatsTool())->handle(new Request([
        'since' => '2026-12-18 11:00:00.500000',
        'until' => '2026-12-18 11:00:02',
    ]));
    $fractionalText = $fractional->content()->toArray()['text'] ?? '';

    expect($fractionalText)->toContain('Window: 2026-12-18 11:00:00.500000 → 2026-12-18 11:00:02 (UTC)')
        ->toContain('exception 1')
        ->not->toContain('exception 2');

    $wholeSecond = (new StatsTool())->handle(new Request([
        'since' => '2026-12-18 11:00:00',
        'until' => '2026-12-18 11:00:00',
    ]));
    $wholeText = $wholeSecond->content()->toArray()['text'] ?? '';

    expect($wholeText)->toContain('exception 1')
        ->not->toContain('exception 2');
});

test('stats tool rejects boundaries inside a daylight-saving fallback hour but allows spanning it', function () {
    config(['app.timezone' => 'America/New_York']);

    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => '2026-11-01 00:45:00',
    ]);
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => '2026-11-01 01:30:00',
    ]);
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => '2026-11-01 02:15:00',
    ]);

    // 2026-11-01: 02:00 EDT falls back to 01:00 EST, repeating 01:00-01:59.
    $inverted = (new StatsTool())->handle(new Request([
        'since' => '2026-11-01T01:30:00-04:00',
        'until' => '2026-11-01T01:15:00-05:00',
    ]));
    expect($inverted->isError())->toBeTrue();
    expect($inverted->content()->toArray()['text'] ?? '')->toContain('daylight-saving fallback hour');

    $secondOccurrence = (new StatsTool())->handle(new Request([
        'since' => '2026-11-01T01:10:00-05:00',
        'until' => '2026-11-01T01:20:00-05:00',
    ]));
    expect($secondOccurrence->isError())->toBeTrue();

    $endInFallback = (new StatsTool())->handle(new Request([
        'since' => '2026-11-01T00:30:00-04:00',
        'until' => '2026-11-01T01:20:00-04:00',
    ]));
    expect($endInFallback->isError())->toBeTrue();

    $roundedIntoFallback = (new StatsTool())->handle(new Request([
        'since' => '2026-11-01T00:59:59.500000-04:00',
        'until' => '2026-11-01T02:30:00-05:00',
    ]));
    expect($roundedIntoFallback->isError())->toBeFalse();
    expect($roundedIntoFallback->content()->toArray()['text'] ?? '')
        ->toContain('Window: 2026-11-01 00:59:59.500000 → 2026-11-01 02:30:00 (America/New_York)')
        ->toContain('both occurrences of that repeated local hour are combined');

    $spannedHourly = (new StatsTool())->handle(new Request([
        'since' => '2026-11-01T00:30:00-04:00',
        'until' => '2026-11-01T02:30:00-05:00',
    ]));
    expect($spannedHourly->isError())->toBeFalse();
    expect($spannedHourly->content()->toArray()['text'] ?? '')
        ->toContain('Window: 2026-11-01 00:30:00 → 2026-11-01 02:30:00 (America/New_York)')
        ->toContain('both occurrences of that repeated local hour are combined')
        ->toContain('2026-11-01 01');

    $spannedDaily = (new StatsTool())->handle(new Request([
        'group_by' => 'day',
        'since' => '2026-10-31 00:00:00',
        'until' => '2026-11-02 00:00:00',
    ]));
    $dailyText = $spannedDaily->content()->toArray()['text'] ?? '';
    expect($spannedDaily->isError())->toBeFalse();
    expect($dailyText)->toContain('exception 3')
        ->not->toContain('both occurrences of that repeated local hour are combined');

    $unaffected = (new StatsTool())->handle(new Request([
        'since' => '2026-11-01T00:30:00-04:00',
        'until' => '2026-11-01T00:45:00-04:00',
    ]));
    expect($unaffected->isError())->toBeFalse();
    expect($unaffected->content()->toArray()['text'] ?? '')
        ->toContain('Window: 2026-11-01 00:30:00 → 2026-11-01 00:45:00 (America/New_York)');
});

test('stats tool checks window span cap before DST transition inspection', function () {
    config(['app.timezone' => 'America/New_York']);

    $response = (new StatsTool())->handle(new Request([
        'since' => '2026-10-01 00:00:00',
        'until' => '2026-11-02 00:00:00', // 32 days, spans DST fallback
    ]));
    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')
        ->toContain('window too large for hour buckets (max 31 days)');
});

test('stats tool caps the window span per bucket size', function () {
    $tooWideHourly = (new StatsTool())->handle(new Request([
        'since' => '2026-01-01 00:00:00',
        'until' => '2026-02-02 00:00:00', // 32 days
    ]));
    expect($tooWideHourly->isError())->toBeTrue();
    expect($tooWideHourly->content()->toArray()['text'] ?? '')
        ->toContain('window too large for hour buckets (max 31 days)');

    $daily32Days = (new StatsTool())->handle(new Request([
        'group_by' => 'day',
        'since' => '2026-01-01 00:00:00',
        'until' => '2026-02-02 00:00:00',
    ]));
    expect($daily32Days->isError())->toBeFalse();

    $tooWideDaily = (new StatsTool())->handle(new Request([
        'group_by' => 'day',
        'since' => '2025-01-01 00:00:00',
        'until' => '2026-01-03 00:00:00', // 367 days
    ]));
    expect($tooWideDaily->isError())->toBeTrue();
    expect($tooWideDaily->content()->toArray()['text'] ?? '')
        ->toContain('window too large for day buckets (max 366 days)');
});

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

test('stats tool works with CarbonImmutable bounds', function () {
    \Illuminate\Support\Facades\Date::use(\Carbon\CarbonImmutable::class);
    try {
        TelescopeTestHelpers::createTelescopeEntry([
            'type' => 'exception',
            'created_at' => now()->format('Y-m-d H:i:s'),
        ]);

        $response = (new StatsTool())->handle(new Request());
        $text = $response->content()->toArray()['text'] ?? '';

        expect($response->isError())->toBeFalse()
            ->and($text)->toContain('exception 1');
    } finally {
        \Illuminate\Support\Facades\Date::useDefault();
    }
});
