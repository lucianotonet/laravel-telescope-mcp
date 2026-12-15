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

test('commands tool filters by command and status on entry content, not tags', function () {
    $entries = collect([
        new EntryResult('command-1', 4, 'batch-1', 'command', null, ['command' => 'migrate', 'exit_code' => 1, 'arguments' => [], 'options' => []], now(), []),
        new EntryResult('command-2', 3, 'batch-2', 'command', null, ['command' => 'migrate', 'exit_code' => 0, 'arguments' => [], 'options' => []], now(), []),
        new EntryResult('command-3', 2, 'batch-3', 'command', null, ['command' => 'queue:work', 'exit_code' => 1, 'arguments' => [], 'options' => []], now(), []),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::COMMAND, Mockery::on(fn(EntryQueryOptions $options) => $options->tag === null && $options->limit === 100))
        ->once()
        ->andReturn($entries);

    $tool = new CommandsTool();
    $text = $tool->handle(new Request(['command' => 'MIGR', 'status' => 'error']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('command-1')->not->toContain('command-2')->not->toContain('command-3');
});

test('commands tool counts exit code 0 as success and a missing exit code as neither', function () {
    $entries = collect([
        new EntryResult('command-1', 2, 'batch-1', 'command', null, ['command' => 'about', 'exit_code' => 0, 'arguments' => [], 'options' => []], now(), []),
        new EntryResult('command-2', 1, 'batch-2', 'command', null, ['command' => 'about', 'exit_code' => null, 'arguments' => [], 'options' => []], now(), []),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->twice()->andReturn($entries);

    $tool = new CommandsTool();
    $success = $tool->handle(new Request(['status' => 'success']), $repository)->content()->toArray()['text'] ?? '';
    $error = $tool->handle(new Request(['status' => 'error']), $repository)->content()->toArray()['text'] ?? '';

    expect($success)->toContain('command-1')->not->toContain('command-2');
    expect($error)->not->toContain('command-1')->not->toContain('command-2');
});

test('commands tool carries on from the 50th match when all 100 command executions read match the filter', function () {
    $entries = collect(range(200, 101))->map(fn(int $i) => new EntryResult("command-{$i}", $i, "batch-{$i}", 'command', null, ['command' => 'about', 'exit_code' => 0, 'arguments' => [], 'options' => []], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::COMMAND, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new CommandsTool();
    $text = $tool->handle(new Request(['command' => 'about']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Pass before: 151 to search further back');
});

test('commands tool reads command executions recorded before the given sequence', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::COMMAND, Mockery::on(fn(EntryQueryOptions $options) => $options->beforeSequence === 50))
        ->once()
        ->andReturn(collect([
            new EntryResult('command-49', 49, 'batch-49', 'command', null, ['command' => 'about', 'exit_code' => 0, 'arguments' => [], 'options' => []], now(), []),
        ]));

    $tool = new CommandsTool();
    $text = $tool->handle(new Request(['before' => 50]), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('command-49');
});

test('commands tool refuses a negative limit rather than dropping matches from the end', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldNotReceive('get');

    $tool = new CommandsTool();
    $response = $tool->handle(new Request(['status' => 'error', 'limit' => -1]), $repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain('limit must be 0 or more');
});
