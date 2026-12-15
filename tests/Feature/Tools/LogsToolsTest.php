<?php

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryResult;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Mcp\Tools\LogsTool;

test('logs tool lists no logs when repository returns empty', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::LOG, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([]));

    $tool = new LogsTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response)->toBeInstanceOf(Response::class);
    expect($response->content()->toArray()['text'] ?? '')->toContain('Log Entries');
    expect($response->content()->toArray()['text'] ?? '')->toContain('"total": 0');
});

test('logs tool lists logs when repository returns entries', function () {
    $entry = new EntryResult(
        'log-1',
        null,
        'batch-1',
        'log',
        null,
        ['level' => 'info', 'message' => 'Test message'],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::LOG, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new LogsTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Log Entries');
    expect($response->content()->toArray()['text'] ?? '')->toContain('Test message');
});

test('logs tool returns details when id is provided', function () {
    $entry = new EntryResult(
        'log-123',
        null,
        'batch-1',
        'log',
        null,
        ['level' => 'error', 'message' => 'Error detail', 'context' => []],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('log-123')->once()->andReturn($entry);

    $tool = new LogsTool();
    $response = $tool->handle(new Request(['id' => 'log-123']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Log Entry Details');
    expect($response->content()->toArray()['text'] ?? '')->toContain('Error detail');
});

test('logs tool returns error when id not found', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('missing')->once()->andThrow(new \Exception('Not found'));

    $tool = new LogsTool();
    $response = $tool->handle(new Request(['id' => 'missing']), $repository);

    expect($response->isError())->toBeTrue();
});

test('logs tool filters past limit entries rather than within them', function () {
    $entries = collect([
        new EntryResult('log-2', 2, 'batch-2', 'log', null, ['level' => 'info', 'message' => 'Synced'], now(), []),
        new EntryResult('log-1', 1, 'batch-1', 'log', null, ['level' => 'error', 'message' => 'Sync failed'], now(), []),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::LOG, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturnUsing(fn(string $type, EntryQueryOptions $options) => $entries->take($options->limit));

    $tool = new LogsTool();
    $response = $tool->handle(new Request(['level' => 'error', 'limit' => 1]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Sync failed');
});

test('logs tool reads log entries recorded before the given sequence', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::LOG, Mockery::on(fn(EntryQueryOptions $options) => $options->beforeSequence === 50))
        ->once()
        ->andReturn(collect([
            new EntryResult('log-49', 49, 'batch-49', 'log', null, ['level' => 'error', 'message' => 'Older failure'], now(), []),
        ]));

    $tool = new LogsTool();
    $response = $tool->handle(new Request(['before' => 50]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Older failure');
});

test('logs tool gives the sequence to carry on from when a filter reads 100 log entries', function () {
    $entries = collect(range(100, 1))->map(fn(int $i) => new EntryResult("log-{$i}", $i, "batch-{$i}", 'log', null, ['level' => 'info', 'message' => "Synced {$i}"], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::LOG, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new LogsTool();
    $response = $tool->handle(new Request(['level' => 'error']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Searched 100 log entries')->toContain('Pass before: 1 to search further back');
});

test('logs tool refuses before with request_id rather than ignoring it', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldNotReceive('get');

    $tool = new LogsTool();
    $response = $tool->handle(new Request(['request_id' => 'batch-1', 'before' => 50]), $repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain("before can't be combined with request_id");
});
