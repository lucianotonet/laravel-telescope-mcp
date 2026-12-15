<?php

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryResult;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Mcp\Tools\GatesTool;

test('gates tool lists no gate checks when repository returns empty', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::GATE, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn([]);

    $tool = new GatesTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response)->toBeInstanceOf(Response::class);
    expect($response->content()->toArray()['text'] ?? '')->toContain('No gate checks found');
});

test('gates tool lists gate checks when repository returns entries', function () {
    $entry = new EntryResult(
        'gate-1',
        null,
        'batch-1',
        'gate',
        null,
        [
            'ability' => 'edit-post',
            'result' => true,
            'user' => 'user@example.com',
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::GATE, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new GatesTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Gate Checks');
    expect($response->content()->toArray()['text'] ?? '')->toContain('edit-post');
});

test('gates tool returns details when id is provided', function () {
    $entry = new EntryResult(
        'gate-123',
        null,
        'batch-123',
        'gate',
        null,
        [
            'ability' => 'delete-post',
            'result' => false,
            'user' => 'user@example.com',
            'arguments' => ['post_id' => 123],
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('gate-123')->once()->andReturn($entry);

    $tool = new GatesTool();
    $response = $tool->handle(new Request(['id' => 'gate-123']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Gate Check Details');
    expect($response->content()->toArray()['text'] ?? '')->toContain('delete-post');
});

test('gates tool returns error when id not found', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')
        ->with('non-existent')
        ->once()
        ->andThrow(new \Exception('Not found'));

    $tool = new GatesTool();
    $response = $tool->handle(new Request(['id' => 'non-existent']), $repository);

    expect($response->isError())->toBeTrue();
});

test('gates tool filters by ability', function () {
    $entry = new EntryResult(
        'gate-1',
        null,
        'batch-1',
        'gate',
        null,
        [
            'ability' => 'view-post',
            'result' => true,
            'user' => 'user@example.com',
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::GATE, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new GatesTool();
    $response = $tool->handle(new Request(['ability' => 'view-post']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('view-post');
});

test('gates tool shows denied status correctly', function () {
    $entry = new EntryResult(
        'gate-1',
        null,
        'batch-1',
        'gate',
        null,
        [
            'ability' => 'admin-access',
            'result' => false,
            'user' => 'user@example.com',
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::GATE, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new GatesTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Denied');
});

test('gates tool reads gate checks recorded before the given sequence', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::GATE, Mockery::on(fn(EntryQueryOptions $options) => $options->beforeSequence === 50))
        ->once()
        ->andReturn(collect([
            new EntryResult('gate-49', 49, 'batch-49', 'gate', null, ['ability' => 'old-ability', 'result' => true, 'user' => 'u@x.com'], now(), []),
        ]));

    $tool = new GatesTool();
    $response = $tool->handle(new Request(['before' => 50]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('old-ability');
});

test('gates tool gives the sequence to carry on from when a filter reads 100 gate checks', function () {
    $entries = collect(range(100, 1))->map(fn(int $i) => new EntryResult("gate-{$i}", $i, "batch-{$i}", 'gate', null, ['ability' => 'view', 'result' => true, 'user' => 'u@x.com'], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::GATE, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new GatesTool();
    $response = $tool->handle(new Request(['ability' => 'nothing-matches']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Searched 100 gate checks')->toContain('Pass before: 1 to search further back');
});

test('gates tool carries on from the 50th match when all 100 gate checks read match the filter', function () {
    $entries = collect(range(200, 101))->map(fn(int $i) => new EntryResult("gate-{$i}", $i, "batch-{$i}", 'gate', null, ['ability' => 'view', 'result' => true, 'user' => 'u@x.com'], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::GATE, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new GatesTool();
    $text = $tool->handle(new Request(['ability' => 'view']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('"total": 50')->toContain('Pass before: 151 to search further back');
});

test('gates tool displays and filters the denied string result recorded by Telescope', function () {
    $denied = new EntryResult('gate-1', 1, 'batch-1', 'gate', null, ['ability' => 'admin', 'result' => 'denied', 'user' => 'u@x.com'], now(), []);
    $allowed = new EntryResult('gate-2', 2, 'batch-2', 'gate', null, ['ability' => 'edit', 'result' => 'allowed', 'user' => 'u@x.com'], now(), []);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::GATE, Mockery::type(EntryQueryOptions::class))
        ->twice()
        ->andReturn(collect([$denied, $allowed]));

    $tool = new GatesTool();

    $filtered = $tool->handle(new Request(['result' => 'denied']), $repository)->content()->toArray()['text'] ?? '';
    expect($filtered)->toContain('admin')->not->toContain('edit');

    $all = $tool->handle(new Request([]), $repository)->content()->toArray()['text'] ?? '';
    expect($all)->toContain('Denied');
});
