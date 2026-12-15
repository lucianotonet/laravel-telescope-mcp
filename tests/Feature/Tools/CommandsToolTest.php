<?php

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryResult;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Mcp\Tools\CommandsTool;

test('commands tool lists no commands when repository returns empty', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::COMMAND, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn([]);

    $tool = new CommandsTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response)->toBeInstanceOf(Response::class);
    expect($response->content()->toArray()['text'] ?? '')->toContain('No command executions found');
});

test('commands tool lists commands when repository returns entries', function () {
    $entry = new EntryResult(
        'cmd-1',
        null,
        'batch-1',
        'command',
        null,
        [
            'command' => 'test:command',
            'exit_code' => 0,
            'arguments' => ['--option=value'],
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::COMMAND, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new CommandsTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Command Executions');
    expect($response->content()->toArray()['text'] ?? '')->toContain('test:command');
});

test('commands tool returns details when id is provided', function () {
    $entry = new EntryResult(
        'cmd-123',
        null,
        'batch-123',
        'command',
        null,
        [
            'command' => 'detail:command',
            'exit_code' => 0,
            'arguments' => ['arg1', 'arg2'],
            'options' => ['verbose' => true],
            'output' => 'Command output',
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('cmd-123')->once()->andReturn($entry);

    $tool = new CommandsTool();
    $response = $tool->handle(new Request(['id' => 'cmd-123']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Command Details');
    expect($response->content()->toArray()['text'] ?? '')->toContain('detail:command');
});

test('commands tool returns error when id not found', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')
        ->with('non-existent')
        ->once()
        ->andThrow(new \Exception('Not found'));

    $tool = new CommandsTool();
    $response = $tool->handle(new Request(['id' => 'non-existent']), $repository);

    expect($response->isError())->toBeTrue();
});

test('commands tool filters by command name', function () {
    $entry = new EntryResult(
        'cmd-1',
        null,
        'batch-1',
        'command',
        null,
        [
            'command' => 'migrate:run',
            'exit_code' => 0,
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::COMMAND, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new CommandsTool();
    $response = $tool->handle(new Request(['command' => 'migrate:run']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('migrate:run');
});

test('commands tool shows error status for failed commands', function () {
    $entry = new EntryResult(
        'cmd-1',
        null,
        'batch-1',
        'command',
        null,
        [
            'command' => 'failed:command',
            'exit_code' => 1,
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::COMMAND, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new CommandsTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Error');
});

test('commands tool handles array-valued arguments without crashing', function () {
    $entry = new EntryResult(
        'cmd-tinker',
        null,
        'batch-1',
        'command',
        null,
        [
            'command' => 'tinker',
            'exit_code' => 0,
            'arguments' => ['command' => 'tinker', 'include' => []],
            'options' => ['include' => [], 'execute' => 'some code'],
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::COMMAND, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new CommandsTool();
    $response = $tool->handle(new Request([]), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('Command Executions');
    expect($text)->toContain('tinker');
});

test('commands tool details render array-valued arguments and options', function () {
    $entry = new EntryResult(
        'cmd-tinker',
        null,
        'batch-1',
        'command',
        null,
        [
            'command' => 'tinker',
            'exit_code' => 0,
            'arguments' => ['command' => 'tinker', 'include' => []],
            'options' => ['include' => [], 'execute' => 'some code'],
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('cmd-tinker')->once()->andReturn($entry);

    $tool = new CommandsTool();
    $response = $tool->handle(new Request(['id' => 'cmd-tinker']), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('Command Details');
    expect($text)->toContain('tinker');
    expect($text)->not->toContain('Array to string conversion');
});

test('commands tool falls back to entry timestamp when content has no created_at', function () {
    $entry = new EntryResult(
        'cmd-1',
        null,
        'batch-1',
        'command',
        null,
        [
            'command' => 'test:command',
            'exit_code' => 0,
            // no created_at in content (Telescope real shape)
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::COMMAND, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new CommandsTool();
    $response = $tool->handle(new Request([]), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('test:command');
    expect($text)->not->toContain('Unknown');
});

test('commands tool reads commands recorded before the given sequence', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::COMMAND, Mockery::on(fn(EntryQueryOptions $options) => $options->beforeSequence === 50))
        ->once()
        ->andReturn(collect([
            new EntryResult('cmd-49', 49, 'batch-49', 'command', null, ['command' => 'migrate:old', 'exit_code' => 0], now(), []),
        ]));

    $tool = new CommandsTool();
    $response = $tool->handle(new Request(['before' => 50]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('migrate:old');
});

test('commands tool gives the sequence to carry on from when a filter reads 100 commands', function () {
    $entries = collect(range(100, 1))->map(fn(int $i) => new EntryResult("cmd-{$i}", $i, "batch-{$i}", 'command', null, ['command' => "inspire", 'exit_code' => 0], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::COMMAND, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new CommandsTool();
    $response = $tool->handle(new Request(['command' => 'nothing-matches']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Searched 100 command executions')->toContain('Pass before: 1 to search further back');
});

test('commands tool carries on from the 50th match when all 100 commands read match the filter', function () {
    $entries = collect(range(200, 101))->map(fn(int $i) => new EntryResult("cmd-{$i}", $i, "batch-{$i}", 'command', null, ['command' => "inspire", 'exit_code' => 0], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::COMMAND, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new CommandsTool();
    $text = $tool->handle(new Request(['command' => 'inspire']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('"total": 50')->toContain('Pass before: 151 to search further back');
});

test('commands tool status filter separates success error and unknown exit codes', function () {
    $success = new EntryResult('cmd-1', 1, 'batch-1', 'command', null, ['command' => 'ok', 'exit_code' => 0], now(), []);
    $failed = new EntryResult('cmd-2', 2, 'batch-2', 'command', null, ['command' => 'boom', 'exit_code' => 1], now(), []);
    $unknown = new EntryResult('cmd-3', 3, 'batch-3', 'command', null, ['command' => 'partial', 'exit_code' => null], now(), []);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::COMMAND, Mockery::type(EntryQueryOptions::class))
        ->twice()
        ->andReturn(collect([$success, $failed, $unknown]));

    $tool = new CommandsTool();

    $errors = $tool->handle(new Request(['status' => 'error']), $repository)->content()->toArray()['text'] ?? '';
    expect($errors)->toContain('boom')->not->toContain('ok')->not->toContain('partial');

    $successes = $tool->handle(new Request(['status' => 'success']), $repository)->content()->toArray()['text'] ?? '';
    expect($successes)->toContain('ok')->not->toContain('boom')->not->toContain('partial');
});
