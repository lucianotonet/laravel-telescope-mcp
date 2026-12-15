<?php

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryResult;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Mcp\Tools\RedisTool;

test('redis tool lists no redis operations when repository returns empty', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REDIS, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn([]);

    $tool = new RedisTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response)->toBeInstanceOf(Response::class);
    expect($response->content()->toArray()['text'] ?? '')->toContain('No Redis operations found');
});

test('redis tool lists redis operations when repository returns entries', function () {
    $entry = new EntryResult(
        'redis-1',
        null,
        'batch-1',
        'redis',
        null,
        [
            'command' => 'GET',
            'parameters' => ['key:123'],
            'duration' => 0.5,
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REDIS, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new RedisTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Redis Operations');
    expect($response->content()->toArray()['text'] ?? '')->toContain('GET');
});

test('redis tool returns details when id is provided', function () {
    $entry = new EntryResult(
        'redis-123',
        null,
        'batch-123',
        'redis',
        null,
        [
            'command' => 'SET',
            'parameters' => ['key:456', 'value'],
            'duration' => 1.2,
            'connection' => 'default',
            'result' => 'OK',
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('redis-123')->once()->andReturn($entry);

    $tool = new RedisTool();
    $response = $tool->handle(new Request(['id' => 'redis-123']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Redis Operation Details');
    expect($response->content()->toArray()['text'] ?? '')->toContain('SET');
});

test('redis tool returns error when id not found', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')
        ->with('non-existent')
        ->once()
        ->andThrow(new \Exception('Not found'));

    $tool = new RedisTool();
    $response = $tool->handle(new Request(['id' => 'non-existent']), $repository);

    expect($response->isError())->toBeTrue();
});

test('redis tool filters by command', function () {
    $entry = new EntryResult(
        'redis-1',
        null,
        'batch-1',
        'redis',
        null,
        [
            'command' => 'DEL',
            'parameters' => ['key:789'],
            'duration' => 0.3,
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REDIS, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new RedisTool();
    $response = $tool->handle(new Request(['command' => 'DEL']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('DEL');
});

test('redis tool reads operations recorded before the given sequence', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REDIS, Mockery::on(fn(EntryQueryOptions $options) => $options->beforeSequence === 50))
        ->once()
        ->andReturn(collect([
            new EntryResult('redis-49', 49, 'batch-49', 'redis', null, ['command' => 'get old:key', 'time' => '0.2'], now(), []),
        ]));

    $tool = new RedisTool();
    $response = $tool->handle(new Request(['before' => 50]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('old:key');
});

test('redis tool gives the sequence to carry on from when a filter reads 100 operations', function () {
    $entries = collect(range(100, 1))->map(fn(int $i) => new EntryResult("redis-{$i}", $i, "batch-{$i}", 'redis', null, ['command' => 'get key', 'time' => '0.1'], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REDIS, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new RedisTool();
    $response = $tool->handle(new Request(['command' => 'nothing-matches']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Searched 100 Redis operations')->toContain('Pass before: 1 to search further back');
});

test('redis tool command filter matches the formatted command case-insensitively', function () {
    $entry = new EntryResult('redis-1', 1, 'batch-1', 'redis', null, ['command' => 'get user:1', 'time' => '0.1'], now(), []);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REDIS, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new RedisTool();
    $response = $tool->handle(new Request(['command' => 'GET']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('get user:1');
});
