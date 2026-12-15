<?php

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryResult;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Mcp\Tools\BatchesTool;

test('batches tool lists no batches when repository returns empty', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::BATCH, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn([]);

    $tool = new BatchesTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response)->toBeInstanceOf(Response::class);
    expect($response->content()->toArray()['text'] ?? '')->toContain('No batch operations found');
});

test('batches tool lists batches when repository returns entries', function () {
    $entry = new EntryResult(
        'batch-1',
        null,
        'batch-1',
        'batch',
        null,
        [
            'name' => 'Test Batch',
            'status' => 'finished',
            'totalJobs' => 10,
            'pendingJobs' => 0,
            'failedJobs' => 0,
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::BATCH, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new BatchesTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Batch Operations');
    expect($response->content()->toArray()['text'] ?? '')->toContain('Test Batch');
});

test('batches tool returns details when id is provided', function () {
    $entry = new EntryResult(
        'batch-123',
        null,
        'batch-123',
        'batch',
        null,
        [
            'name' => 'Detail Batch',
            'status' => 'finished',
            'totalJobs' => 5,
            'pendingJobs' => 0,
            'failedJobs' => 0,
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('batch-123')->once()->andReturn($entry);

    $tool = new BatchesTool();
    $response = $tool->handle(new Request(['id' => 'batch-123']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Batch Operation Details');
    expect($response->content()->toArray()['text'] ?? '')->toContain('Detail Batch');
});

test('batches tool returns error when id not found', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')
        ->with('non-existent')
        ->once()
        ->andThrow(new \Exception('Not found'));

    $tool = new BatchesTool();
    $response = $tool->handle(new Request(['id' => 'non-existent']), $repository);

    expect($response->isError())->toBeTrue();
});

test('batches tool respects limit parameter', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::BATCH, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn([]);

    $tool = new BatchesTool();
    $response = $tool->handle(new Request(['limit' => 10]), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('No batch operations found');
});

test('batches tool filters by status', function () {
    $entry = new EntryResult(
        'batch-1',
        null,
        'batch-1',
        'batch',
        null,
        [
            'name' => 'Failed Batch',
            'status' => 'failed',
            'totalJobs' => 5,
            'pendingJobs' => 0,
            'failedJobs' => 2,
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::BATCH, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new BatchesTool();
    $response = $tool->handle(new Request(['status' => 'failed']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Failed Batch');
});

test('batches tool reads batches recorded before the given sequence', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::BATCH, Mockery::on(fn(EntryQueryOptions $options) => $options->beforeSequence === 50))
        ->once()
        ->andReturn(collect([
            new EntryResult('batch-49', 49, 'batch-49', 'batch', null, ['name' => 'OlderBatch', 'totalJobs' => 1], now(), []),
        ]));

    $tool = new BatchesTool();
    $response = $tool->handle(new Request(['before' => 50]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('OlderBatch');
});

test('batches tool gives the sequence to carry on from when a filter reads 100 batches', function () {
    $entries = collect(range(100, 1))->map(fn(int $i) => new EntryResult("batch-{$i}", $i, "batch-{$i}", 'batch', null, ['name' => "Batch{$i}", 'totalJobs' => 1], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::BATCH, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new BatchesTool();
    $response = $tool->handle(new Request(['name' => 'nothing-matches']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Searched 100 batches')->toContain('Pass before: 1 to search further back');
});

test('batches tool carries on from the 50th match when all 100 batches read match the filter', function () {
    $entries = collect(range(200, 101))->map(fn(int $i) => new EntryResult("batch-{$i}", $i, "batch-{$i}", 'batch', null, ['name' => "Batch{$i}", 'totalJobs' => 1], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::BATCH, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new BatchesTool();
    $text = $tool->handle(new Request(['name' => 'Batch']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Showing the first 50 matching batches')->toContain('Pass before: 151 to search further back');
});

test('batches tool derives status from counters and timestamps for real entries', function () {
    $failed = new EntryResult('batch-1', 1, 'batch-1', 'batch', null, ['name' => 'FailedBatch', 'failedJobs' => 2, 'totalJobs' => 2], now(), []);
    $finished = new EntryResult('batch-2', 2, 'batch-2', 'batch', null, ['name' => 'FinishedBatch', 'finishedAt' => now()->toIso8601String(), 'totalJobs' => 2], now(), []);
    $cancelled = new EntryResult('batch-3', 3, 'batch-3', 'batch', null, ['name' => 'CancelledBatch', 'cancelledAt' => now()->toIso8601String(), 'totalJobs' => 2], now(), []);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::BATCH, Mockery::type(EntryQueryOptions::class))
        ->times(2)
        ->andReturn(collect([$failed, $finished, $cancelled]));

    $tool = new BatchesTool();

    $failedText = $tool->handle(new Request(['status' => 'failed']), $repository)->content()->toArray()['text'] ?? '';
    expect($failedText)->toContain('FailedBatch')->not->toContain('FinishedBatch');

    $cancelledText = $tool->handle(new Request(['status' => 'cancelled']), $repository)->content()->toArray()['text'] ?? '';
    expect($cancelledText)->toContain('CancelledBatch')->not->toContain('FailedBatch');
});
