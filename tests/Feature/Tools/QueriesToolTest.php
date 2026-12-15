<?php

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryResult;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Mcp\Tools\QueriesTool;

test('queries tool lists no queries when repository returns empty', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::QUERY, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([]));

    $tool = new QueriesTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Database Queries');
    expect($response->content()->toArray()['text'] ?? '')->toContain('"total": 0');
});

test('queries tool lists queries when repository returns entries', function () {
    $entry = new EntryResult(
        'q-1',
        null,
        'batch-1',
        'query',
        null,
        [
            'sql' => 'select * from users',
            'time' => 5.2,
            'connection' => 'mysql',
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::QUERY, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new QueriesTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Database Queries');
    expect($response->content()->toArray()['text'] ?? '')->toContain('select * from users');
});

test('queries tool returns details when id is provided', function () {
    $entry = new EntryResult(
        'q-123',
        null,
        'batch-1',
        'query',
        null,
        [
            'sql' => 'SELECT * FROM posts',
            'time' => 10,
            'connection' => 'mysql',
            'bindings' => [],
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('q-123')->once()->andReturn($entry);

    $tool = new QueriesTool();
    $response = $tool->handle(new Request(['id' => 'q-123']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Database Query Details');
    expect($response->content()->toArray()['text'] ?? '')->toContain('SELECT * FROM posts');
});

test('queries tool returns error when id not found', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('missing')->once()->andThrow(new \Exception('Not found'));

    $tool = new QueriesTool();
    $response = $tool->handle(new Request(['id' => 'missing']), $repository);

    expect($response->isError())->toBeTrue();
});

test('queries tool slow filter supports time field', function () {
    $entries = collect([
        new EntryResult('q-fast', null, 'batch-1', 'query', null, [
            'sql' => 'select 1',
            'time' => 10,
            'connection' => 'mysql',
            'created_at' => now()->toIso8601String(),
        ], now(), []),
        new EntryResult('q-slow', null, 'batch-1', 'query', null, [
            'sql' => 'select sleep(1)',
            'time' => 250,
            'connection' => 'mysql',
            'created_at' => now()->toIso8601String(),
        ], now(), []),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::QUERY, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new QueriesTool();
    $response = $tool->handle(new Request(['slow' => true]), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('q-slow');
    expect($text)->not->toContain('q-fast');
});

test('queries tool details uses duration when available', function () {
    $entry = new EntryResult(
        'q-duration',
        null,
        'batch-1',
        'query',
        null,
        [
            'sql' => 'SELECT 1',
            'duration' => 150,
            'time' => 10,
            'connection' => 'mysql',
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('q-duration')->once()->andReturn($entry);

    $tool = new QueriesTool();
    $response = $tool->handle(new Request(['id' => 'q-duration']), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('Duration: 150.00ms');
    expect($text)->toContain('"duration": 150');
});

test('queries tool widens the fetch window when filtering slow queries', function () {
    $captured = null;
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::QUERY, Mockery::capture($captured))
        ->once()
        ->andReturn(collect());

    $tool = new QueriesTool();
    $tool->handle(new Request(['slow' => true, 'limit' => 50]), $repository);

    expect($captured)->toBeInstanceOf(EntryQueryOptions::class);
    expect($captured->limit)->toBe(1000);
});

test('queries tool uses the requested limit when not filtering slow queries', function () {
    $captured = null;
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::QUERY, Mockery::capture($captured))
        ->once()
        ->andReturn(collect());

    $tool = new QueriesTool();
    $tool->handle(new Request(['limit' => 25]), $repository);

    expect($captured->limit)->toBe(25);
});

test('queries tool reads queries recorded before the given sequence', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::QUERY, Mockery::on(fn(EntryQueryOptions $options) => $options->beforeSequence === 50))
        ->once()
        ->andReturn(collect([
            new EntryResult('query-49', 49, 'batch-49', 'query', null, ['sql' => 'select * from items_49', 'time' => '250.00', 'connection' => 'sqlite'], now(), []),
        ]));

    $tool = new QueriesTool();
    $response = $tool->handle(new Request(['slow' => true, 'before' => 50]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('items_49');
});

test('queries tool gives the sequence to carry on from when a slow search reads a full window', function () {
    $entries = collect(range(1000, 1))->map(fn(int $i) => new EntryResult("query-{$i}", $i, "batch-{$i}", 'query', null, ['sql' => "select * from items_{$i}", 'time' => '1.00', 'connection' => 'sqlite'], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::QUERY, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new QueriesTool();
    $response = $tool->handle(new Request(['slow' => true, 'limit' => 50]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Searched 1000 queries')->toContain('Pass before: 1 to search further back');
});

test('queries tool refuses before with path or request_id rather than ignoring it', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldNotReceive('get');

    $tool = new QueriesTool();

    foreach ([['path' => '/api/users'], ['request_id' => 'batch-1']] as $lookup) {
        $response = $tool->handle(new Request($lookup + ['before' => 50]), $repository);

        expect($response->isError())->toBeTrue();
        expect($response->content()->toArray()['text'] ?? '')->toContain("before can't be combined with " . array_key_first($lookup));
    }
});
