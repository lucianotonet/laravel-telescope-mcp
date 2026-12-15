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

test('gates tool filters by ability and result on entry content, not tags', function () {
    $entries = collect([
        new EntryResult('gate-1', 3, 'batch-1', 'gate', null, ['ability' => 'update-post', 'result' => 'denied', 'arguments' => []], now(), []),
        new EntryResult('gate-2', 2, 'batch-2', 'gate', null, ['ability' => 'update-post', 'result' => 'allowed', 'arguments' => []], now(), []),
        new EntryResult('gate-3', 1, 'batch-3', 'gate', null, ['ability' => 'view-post', 'result' => 'denied', 'arguments' => []], now(), []),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::GATE, Mockery::on(fn(EntryQueryOptions $options) => $options->tag === null && $options->limit === 100))
        ->once()
        ->andReturn($entries);

    $tool = new GatesTool();
    $text = $tool->handle(new Request(['ability' => 'Update-Post', 'result' => 'DENIED']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('gate-1')->not->toContain('gate-2')->not->toContain('gate-3');
});

test('gates tool shows a denied check as denied', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->once()->andReturn(collect([
        new EntryResult('gate-1', 1, 'batch-1', 'gate', null, ['ability' => 'update-post', 'result' => 'denied', 'arguments' => []], now(), []),
    ]));

    $tool = new GatesTool();
    $text = $tool->handle(new Request([]), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('"result": "Denied"')->not->toContain('"result": "Allowed"');
});

test('gates tool carries on from the 50th match when all 100 gate checks read match the filter', function () {
    $entries = collect(range(200, 101))->map(fn(int $i) => new EntryResult("gate-{$i}", $i, "batch-{$i}", 'gate', null, ['ability' => 'view-post', 'result' => 'allowed', 'arguments' => []], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::GATE, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new GatesTool();
    $text = $tool->handle(new Request(['result' => 'allowed']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Pass before: 151 to search further back');
});

test('gates tool reads gate checks recorded before the given sequence', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::GATE, Mockery::on(fn(EntryQueryOptions $options) => $options->beforeSequence === 50))
        ->once()
        ->andReturn(collect([
            new EntryResult('gate-49', 49, 'batch-49', 'gate', null, ['ability' => 'view-post', 'result' => 'allowed', 'arguments' => []], now(), []),
        ]));

    $tool = new GatesTool();
    $text = $tool->handle(new Request(['before' => 50]), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('gate-49');
});

test('gates tool still accepts a limit of 0', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->once()->andReturn(collect([
        new EntryResult('gate-1', 1, 'batch-1', 'gate', null, ['ability' => 'view-post', 'result' => 'allowed', 'arguments' => []], now(), []),
    ]));

    $tool = new GatesTool();
    $response = $tool->handle(new Request(['result' => 'allowed', 'limit' => 0]), $repository);

    expect($response->isError())->toBeFalse();
    expect($response->content()->toArray()['text'] ?? '')->toContain('"total": 0');
});
