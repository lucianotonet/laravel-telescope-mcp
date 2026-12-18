<?php

use Laravel\Mcp\Request;
use Laravel\Telescope\Contracts\EntriesRepository;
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
        ->toContain('Top exception classes')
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
