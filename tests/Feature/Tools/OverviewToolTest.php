<?php

use Laravel\Mcp\Request;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryResult;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Mcp\Tools\OverviewTool;
use Tests\Helpers\TelescopeTestHelpers;

beforeEach(function () {
    // The overview reads real repository data, so the Telescope tables and the
    // real EntriesRepository binding are required.
    $this->artisan('migrate', [
        '--path' => 'vendor/laravel/telescope/database/migrations',
        '--realpath' => true,
        '--force' => true,
    ]);

    $this->repository = app(EntriesRepository::class);
});

function overviewJson(string $text): array
{
    return json_decode(trim(substr($text, (int) strpos($text, '--- JSON Data ---') + strlen('--- JSON Data ---'))), true);
}

test('overview returns exact counts, top exceptions and the slowest request in one call', function () {
    $slowBatch = 'batch-slow';
    $slowId = TelescopeTestHelpers::createRequestEntry($slowBatch, ['uri' => '/api/reprice', 'method' => 'POST', 'response_status' => 200, 'duration' => 1500]);
    TelescopeTestHelpers::createRequestEntry('batch-fast', ['uri' => '/ok', 'method' => 'GET', 'response_status' => 200, 'duration' => 12]);
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'exception', 'batch_id' => $slowBatch, 'content' => ['class' => \RuntimeException::class, 'message' => 'boom']]);
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'exception', 'batch_id' => $slowBatch, 'content' => ['class' => \RuntimeException::class, 'message' => 'boom again']]);
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'exception', 'batch_id' => 'batch-fast', 'content' => ['class' => \TypeError::class, 'message' => 'types']]);
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'job', 'batch_id' => 'batch-jobs', 'content' => ['status' => 'failed', 'name' => 'ExportJob']]);
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'job', 'batch_id' => 'batch-jobs', 'content' => ['status' => 'processed', 'name' => 'PingJob']]);
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'query',
        'batch_id' => $slowBatch,
        'content' => ['sql' => 'select * from users where id = ?', 'duration' => 5],
        'created_at' => now()->subDays(3)->format('Y-m-d H:i:s'),
    ]);

    $response = (new OverviewTool())->handle(new Request(['since' => '-24 hours']), $this->repository);
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Telescope Overview:')
        ->toContain('Counts (exact SQL):')
        ->toContain('exception: 3')
        ->toContain('request: 2')
        ->toContain('Top exception classes (of 3 scanned):')
        ->toContain('RuntimeException: 2 (66.7%)')
        ->toContain('TypeError: 1 (33.3%)')
        ->toContain('Slowest request: POST /api/reprice — 1,500.00 ms')
        ->toContain('Failed jobs: 1')
        ->toContain('queries --request_id');

    $json = overviewJson($text);
    expect($json['counts']['exception'])->toBe(3);
    expect($json['counts']['request'])->toBe(2);
    expect($json['counts']['job'])->toBe(2);
    expect($json['counts']['query'] ?? null)->toBeNull(); // the query row is 3 days back, outside the window
    expect($json['slowest_request']['id'])->toBe($slowId);
    expect($json['slowest_request']['duration'])->toBe(1500);
    expect($json['failed_jobs'])->toBe(1);
    expect($json['derived_from']['exceptions_scanned'])->toBe(3);
    expect($json['derived_from']['exceptions_complete'])->toBeTrue();
});

test('percentages stay relative to every scanned exception when the top list is cut', function () {
    // 10 classes with distinct counts; only the top 5 are shown. If the
    // percentage were relative to the shown five, A would read 33.3%.
    foreach (['A' => 10, 'B' => 8, 'C' => 6, 'D' => 4, 'E' => 2, 'F' => 1, 'G' => 1, 'H' => 1, 'I' => 1, 'J' => 1] as $class => $times) {
        foreach (range(1, $times) as $i) {
            TelescopeTestHelpers::createTelescopeEntry(['type' => 'exception', 'content' => ['class' => "App\\Exceptions\\{$class}Exception"]]);
        }
    }

    $response = (new OverviewTool())->handle(new Request(['since' => '-24 hours']), $this->repository);
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Top exception classes (of 35 scanned):')
        ->toContain('AException: 10 (28.6%)')
        ->toContain('BException: 8 (22.9%)')
        ->not->toContain('(33.3%)')
        ->not->toContain('FException');
});

test('the derived numbers say they are partial when the scan hits the page cap', function () {
    $page = collect(range(1, 100))->map(fn(int $i) => new EntryResult(
        "req-{$i}",
        10000 - $i,
        'batch-1',
        'request',
        null,
        ['method' => 'GET', 'uri' => "/uri-{$i}", 'response_status' => 200, 'duration' => $i],
        now(),
        []
    ));

    $repository = Mockery::mock(EntriesRepository::class);
    // Exceptions scan: empty (exhausted). Jobs scan: empty (exhausted).
    // Requests scan: full pages until the safety cap stops it.
    $repository->shouldReceive('get')->with(EntryType::EXCEPTION, Mockery::type(EntryQueryOptions::class))->andReturn(collect([]));
    $repository->shouldReceive('get')->with(EntryType::JOB, Mockery::type(EntryQueryOptions::class))->andReturn(collect([]));
    $repository->shouldReceive('get')->with(EntryType::REQUEST, Mockery::type(EntryQueryOptions::class))->andReturn($page);

    $response = (new OverviewTool())->handle(new Request(['since' => '-24 hours']), $repository);
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Note: the derived numbers above are partial')
        ->toContain('safety cap on requests: 5000 entries')
        ->not->toContain('0/5000/0');

    $json = overviewJson($text);
    expect($json['derived_from']['requests_scanned'])->toBe(5000);
    expect($json['derived_from']['requests_complete'])->toBeFalse();
    expect($json['derived_from']['exceptions_complete'])->toBeTrue();
});

test('overview accepts until without since', function () {
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'request',
        'content' => ['uri' => '/inside', 'method' => 'GET', 'response_status' => 200, 'duration' => 5],
        'created_at' => now()->subHours(3)->format('Y-m-d H:i:s'),
    ]);
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'request',
        'content' => ['uri' => '/outside', 'method' => 'GET', 'response_status' => 200, 'duration' => 9],
        'created_at' => now()->subMinutes(10)->format('Y-m-d H:i:s'),
    ]);

    $response = (new OverviewTool())->handle(new Request(['until' => '-1 hour']), $this->repository);
    $text = $response->content()->toArray()['text'] ?? '';

    // until alone makes the window [until - 24h, until]: the 3-hour-old
    // request is inside, the 10-minute-old one is after the window.
    expect($text)->toContain('request: 1')
        ->toContain('/inside');
});

test('overview follows the app timezone even when PHP default timezone differs', function () {
    config(['app.timezone' => 'America/Sao_Paulo']);
    date_default_timezone_set('UTC');

    // Stored in America/Sao_Paulo wall-clock time, just like Telescope does.
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'request',
        'batch_id' => 'batch-tz',
        'content' => ['uri' => '/tz', 'method' => 'GET', 'response_status' => 200, 'duration' => 3],
        'created_at' => now('America/Sao_Paulo')->subMinutes(5)->format('Y-m-d H:i:s'),
    ]);

    $response = (new OverviewTool())->handle(new Request(), $this->repository);
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('request: 1');

    config(['app.timezone' => 'UTC']);
});

test('overview rejects a future since without until', function () {
    $response = (new OverviewTool())->handle(new Request(['since' => '2030-01-01']), $this->repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain('since must be earlier than or equal to until');
});

test('overview reports an empty window honestly', function () {
    $response = (new OverviewTool())->handle(new Request(['since' => '2030-01-01', 'until' => '2030-01-02']), $this->repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('No entries in the window.');
});

test('overview rejects a reversed window', function () {
    $response = (new OverviewTool())->handle(new Request(['since' => '-1 hour', 'until' => '-2 hours']), $this->repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain('since must be earlier than or equal to until');
});
