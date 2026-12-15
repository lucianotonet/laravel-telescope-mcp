<?php

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryResult;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Mcp\Tools\JobsTool;

test('jobs tool lists no jobs when repository returns empty', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::JOB, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([]));

    $tool = new JobsTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Jobs');
    expect($response->content()->toArray()['text'] ?? '')->toContain('"total": 0');
});

test('jobs tool lists jobs when repository returns entries', function () {
    $entry = new EntryResult(
        'job-1',
        null,
        'batch-1',
        'job',
        null,
        [
            'name' => 'App\Jobs\ProcessOrder',
            'status' => 'processed',
            'queue' => 'default',
            'attempts' => 1,
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::JOB, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new JobsTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Jobs');
    expect($response->content()->toArray()['text'] ?? '')->toContain('ProcessOrder');
});

test('jobs tool returns details when id is provided', function () {
    $entry = new EntryResult(
        'job-123',
        null,
        'batch-1',
        'job',
        null,
        [
            'name' => 'App\Jobs\SendEmail',
            'status' => 'processed',
            'queue' => 'emails',
            'attempts' => 2,
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('job-123')->once()->andReturn($entry);

    $tool = new JobsTool();
    $response = $tool->handle(new Request(['id' => 'job-123']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Job Details');
    expect($response->content()->toArray()['text'] ?? '')->toContain('SendEmail');
});

test('jobs tool returns error when id not found', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('missing')->once()->andThrow(new \Exception('Not found'));

    $tool = new JobsTool();
    $response = $tool->handle(new Request(['id' => 'missing']), $repository);

    expect($response->isError())->toBeTrue();
});

test('jobs tool filters by status', function () {
    $entries = collect([
        new EntryResult('job-1', null, 'batch-1', 'job', null, [
            'name' => 'JobOne',
            'status' => 'processed',
            'queue' => 'default',
            'attempts' => 1,
        ], now(), []),
        new EntryResult('job-2', null, 'batch-2', 'job', null, [
            'name' => 'JobTwo',
            'status' => 'failed',
            'queue' => 'default',
            'attempts' => 1,
        ], now(), []),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::JOB, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new JobsTool();
    $response = $tool->handle(new Request(['status' => 'processed']), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('job-1');
    expect($text)->not->toContain('job-2');
});

test('jobs tool reads jobs recorded before the given sequence', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::JOB, Mockery::on(fn(EntryQueryOptions $options) => $options->beforeSequence === 50))
        ->once()
        ->andReturn(collect([
            new EntryResult('job-49', 49, 'batch-49', 'job', null, ['name' => "App\\Jobs\\SyncItem49", 'status' => 'processed', 'queue' => 'default', 'attempts' => 1], now(), []),
        ]));

    $tool = new JobsTool();
    $response = $tool->handle(new Request(['before' => 50]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('SyncItem49');
});

test('jobs tool gives the sequence to carry on from when a filter reads 100 jobs', function () {
    $entries = collect(range(100, 1))->map(fn(int $i) => new EntryResult("job-{$i}", $i, "batch-{$i}", 'job', null, ['name' => "App\\Jobs\\SyncItem{$i}", 'status' => 'processed', 'queue' => 'default', 'attempts' => 1], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::JOB, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new JobsTool();
    $response = $tool->handle(new Request(['status' => 'failed']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Searched 100 jobs')->toContain('Pass before: 1 to search further back');
});

test('jobs tool carries on from the last match shown when more match than the limit', function () {
    $entries = collect(range(3, 1))->map(fn(int $i) => new EntryResult("job-{$i}", $i, "batch-{$i}", 'job', null, ['name' => "App\\Jobs\\SyncItem{$i}", 'status' => 'failed', 'queue' => 'default', 'attempts' => 1], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::JOB, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new JobsTool();
    $text = $tool->handle(new Request(['status' => 'failed', 'limit' => 2]), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Showing the first 2 matching jobs')->toContain('Pass before: 2 to search further back');
});

test('jobs tool carries on from the 50th match when all 100 jobs read match the filter', function () {
    $entries = collect(range(200, 101))->map(fn(int $i) => new EntryResult("job-{$i}", $i, "batch-{$i}", 'job', null, ['name' => "App\\Jobs\\SyncItem{$i}", 'status' => 'processed', 'queue' => 'default', 'attempts' => 1], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::JOB, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new JobsTool();
    $text = $tool->handle(new Request(['status' => 'processed']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('"total": 50')->toContain('Pass before: 151 to search further back');
});
