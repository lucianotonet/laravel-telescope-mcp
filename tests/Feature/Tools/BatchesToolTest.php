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

test('batches tool filters by name and status on the batch fields, not tags', function () {
    $entries = collect([
        new EntryResult('batch-a', 4, 'batch-a', 'batch', null, ['id' => 'batch-a', 'name' => 'Import invoices', 'totalJobs' => 5, 'pendingJobs' => 2, 'failedJobs' => 1], now(), []),
        new EntryResult('batch-b', 3, 'batch-b', 'batch', null, ['id' => 'batch-b', 'name' => 'Import invoices', 'totalJobs' => 5, 'pendingJobs' => 0, 'failedJobs' => 0], now(), []),
        new EntryResult('batch-c', 2, 'batch-c', 'batch', null, ['id' => 'batch-c', 'name' => 'Send reminders', 'totalJobs' => 5, 'pendingJobs' => 1, 'failedJobs' => 3], now(), []),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::BATCH, Mockery::on(fn(EntryQueryOptions $options) => $options->tag === null && $options->limit === 100))
        ->once()
        ->andReturn($entries);

    $tool = new BatchesTool();
    $text = $tool->handle(new Request(['name' => 'IMPORT', 'status' => 'failed']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('batch-a')->not->toContain('batch-b')->not->toContain('batch-c');
});

test('batches tool counts a batch Laravel cancelled after a failure as failed', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->once()->andReturn(collect([
        new EntryResult('batch-a', 1, 'batch-a', 'batch', null, ['id' => 'batch-a', 'name' => 'A', 'totalJobs' => 4, 'pendingJobs' => 3, 'failedJobs' => 1, 'cancelledAt' => '2026-12-15 10:00:00'], now(), []),
    ]));

    $tool = new BatchesTool();
    $text = $tool->handle(new Request(['status' => 'failed']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('batch-a')->toContain('FAILED');
});

test('batches tool shows a status worked out from the batch rather than Unknown', function () {
    $entries = collect([
        new EntryResult('batch-a', 5, 'batch-a', 'batch', null, ['id' => 'batch-a', 'name' => 'A', 'totalJobs' => 4, 'pendingJobs' => 4, 'failedJobs' => 0], now(), []),
        new EntryResult('batch-b', 4, 'batch-b', 'batch', null, ['id' => 'batch-b', 'name' => 'B', 'totalJobs' => 4, 'pendingJobs' => 2, 'failedJobs' => 0], now(), []),
        new EntryResult('batch-c', 3, 'batch-c', 'batch', null, ['id' => 'batch-c', 'name' => 'C', 'totalJobs' => 4, 'pendingJobs' => 0, 'failedJobs' => 0], now(), []),
        new EntryResult('batch-d', 2, 'batch-d', 'batch', null, ['id' => 'batch-d', 'name' => 'D', 'totalJobs' => 4, 'pendingJobs' => 1, 'failedJobs' => 1], now(), []),
        new EntryResult('batch-e', 1, 'batch-e', 'batch', null, ['id' => 'batch-e', 'name' => 'E', 'totalJobs' => 4, 'pendingJobs' => 3, 'failedJobs' => 0, 'cancelledAt' => '2026-12-15 10:00:00'], now(), []),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->once()->andReturn($entries);

    $tool = new BatchesTool();
    $text = $tool->handle(new Request([]), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->not->toContain('UNKNOWN')
        ->toMatch('/^batch-a\s+A\s+PENDING\s/m')
        ->toMatch('/^batch-b\s+B\s+PROCESSING\s/m')
        ->toMatch('/^batch-c\s+C\s+FINISHED\s/m')
        ->toMatch('/^batch-d\s+D\s+FAILED\s/m')
        ->toMatch('/^batch-e\s+E\s+CANCELLED\s/m');
});

test('batches tool carries on from the 50th match when all 100 batches read match the filter', function () {
    $entries = collect(range(200, 101))->map(fn(int $i) => new EntryResult("batch-{$i}", $i, "batch-{$i}", 'batch', null, ['id' => "batch-{$i}", 'name' => "Import {$i}", 'totalJobs' => 2, 'pendingJobs' => 2, 'failedJobs' => 0], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::BATCH, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new BatchesTool();
    $text = $tool->handle(new Request(['status' => 'pending']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Pass before: 151 to search further back');
    expect(preg_match_all('/^batch-\d+ /m', $text))->toBe(50);
    expect($text)->toMatch('/^batch-151 /m')->not->toMatch('/^batch-150 /m');
});

test('batches tool reads batches recorded before the given sequence', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::BATCH, Mockery::on(fn(EntryQueryOptions $options) => $options->beforeSequence === 50))
        ->once()
        ->andReturn(collect([
            new EntryResult('batch-49', 49, 'batch-49', 'batch', null, ['id' => "batch-49", 'name' => "Import 49", 'totalJobs' => 2, 'pendingJobs' => 2, 'failedJobs' => 0], now(), []),
        ]));

    $tool = new BatchesTool();
    $text = $tool->handle(new Request(['before' => 50]), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('batch-49');
});

test('batches tool refuses a negative limit rather than dropping matches from the end', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldNotReceive('get');

    $tool = new BatchesTool();
    $response = $tool->handle(new Request(['name' => 'Import', 'limit' => -5]), $repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain('limit must be 0 or more');
});

test('batches tool counts a failed job as not finished rather than finished minus one', function () {
    $entry = new EntryResult('batch-a', 1, 'batch-a', 'batch', null, ['id' => 'batch-a', 'name' => 'A', 'totalJobs' => 1, 'pendingJobs' => 1, 'failedJobs' => 1], now(), []);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->once()->andReturn(collect([$entry]));
    $repository->shouldReceive('find')->with('batch-a')->once()->andReturn($entry);

    $tool = new BatchesTool();
    $list = $tool->handle(new Request([]), $repository)->content()->toArray()['text'] ?? '';
    $details = $tool->handle(new Request(['id' => 'batch-a']), $repository)->content()->toArray()['text'] ?? '';

    expect($list)->toMatch('/^batch-a\s+A\s+FAILED \[!\]\s+1\s+0\s+1\s+1\s/m')->not->toMatch('/\s-1\s/');
    expect($details)->toContain('Finished Jobs: 0')->not->toContain('Finished Jobs: -1');
});
