<?php

use Laravel\Mcp\Request;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryResult;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Mcp\Tools\ExceptionsTool;
use LucianoTonet\TelescopeMcp\Mcp\Tools\HttpClientTool;
use LucianoTonet\TelescopeMcp\Mcp\Tools\LogsTool;
use LucianoTonet\TelescopeMcp\Mcp\Tools\QueriesTool;
use LucianoTonet\TelescopeMcp\Mcp\Tools\RequestsTool;

function timeRangeFeatureEntry(string $id, int $sequence, string $type, array $content, \Carbon\Carbon $createdAt): EntryResult
{
    return new EntryResult($id, $sequence, 'batch-1', $type, null, $content, $createdAt, []);
}

test('exceptions tool filters entries by since and until', function () {
    $now = now();
    $entries = collect([
        timeRangeFeatureEntry('ex-3', 3, 'exception', ['class' => 'RuntimeException', 'message' => 'Recent failure'], $now->copy()->subMinutes(5)),
        timeRangeFeatureEntry('ex-2', 2, 'exception', ['class' => 'ParseError', 'message' => 'Older failure'], $now->copy()->subMinutes(90)),
        timeRangeFeatureEntry('ex-1', 1, 'exception', ['class' => 'TypeError', 'message' => 'Oldest failure'], $now->copy()->subMinutes(120)),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::EXCEPTION, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturnUsing(fn(string $type, EntryQueryOptions $options) => $entries->take($options->limit));

    $response = (new ExceptionsTool())->handle(new Request([
        'since' => $now->copy()->subHour()->toDateTimeString(),
        'until' => $now->toDateTimeString(),
    ]), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('Recent failure')
        ->not->toContain('Older failure')
        ->not->toContain('Oldest failure')
        ->toContain('"total": 1');
});

test('logs tool combines a time window with its level filter', function () {
    $now = now();
    $entries = collect([
        timeRangeFeatureEntry('log-4', 4, 'log', ['level' => 'error', 'message' => 'Recent error'], $now->copy()->subMinutes(5)),
        timeRangeFeatureEntry('log-3', 3, 'log', ['level' => 'info', 'message' => 'Recent info'], $now->copy()->subMinutes(10)),
        timeRangeFeatureEntry('log-2', 2, 'log', ['level' => 'error', 'message' => 'Older error'], $now->copy()->subMinutes(90)),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andReturnUsing(fn(string $type, EntryQueryOptions $options) => $entries->take($options->limit));

    $response = (new LogsTool())->handle(new Request([
        'level' => 'error',
        'since' => '-60 minutes',
    ]), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('Recent error')
        ->not->toContain('Recent info')
        ->not->toContain('Older error');
});

test('queries tool keeps slow filtering inside the time window', function () {
    $now = now();
    $entries = collect([
        timeRangeFeatureEntry('q-2', 2, 'query', ['sql' => 'select recent', 'duration' => 250], $now->copy()->subMinutes(5)),
        timeRangeFeatureEntry('q-1', 1, 'query', ['sql' => 'select old', 'duration' => 900], $now->copy()->subMinutes(120)),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andReturnUsing(fn(string $type, EntryQueryOptions $options) => $entries->take($options->limit));

    $response = (new QueriesTool())->handle(new Request([
        'slow' => true,
        'since' => '-60 minutes',
    ]), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('select recent')
        ->not->toContain('select old');
});

test('requests tool filters by time window', function () {
    $now = now();
    $entries = collect([
        timeRangeFeatureEntry('req-2', 2, 'request', ['method' => 'GET', 'uri' => '/recent', 'response_status' => 200], $now->copy()->subMinutes(5)),
        timeRangeFeatureEntry('req-1', 1, 'request', ['method' => 'GET', 'uri' => '/older', 'response_status' => 200], $now->copy()->subMinutes(120)),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andReturnUsing(fn(string $type, EntryQueryOptions $options) => $entries->take($options->limit));

    $response = (new RequestsTool())->handle(new Request(['since' => '-60 minutes']), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('/recent')->not->toContain('/older');
});

test('http client tool filters by until', function () {
    $now = now();
    $entries = collect([
        timeRangeFeatureEntry('client-2', 2, 'client_request', ['method' => 'GET', 'uri' => 'https://example.com/recent', 'response_status' => 200], $now->copy()->subMinutes(5)),
        timeRangeFeatureEntry('client-1', 1, 'client_request', ['method' => 'GET', 'uri' => 'https://example.com/older', 'response_status' => 200], $now->copy()->subMinutes(120)),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andReturnUsing(fn(string $type, EntryQueryOptions $options) => $entries->take($options->limit));

    $response = (new HttpClientTool())->handle(new Request(['until' => '-60 minutes']), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('/older')->not->toContain('/recent');
});

test('time window is refused with a single entry lookup', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldNotReceive('find');

    $response = (new ExceptionsTool())->handle(new Request(['id' => 'ex-1', 'since' => '-1 hour']), $repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain("since/until can't be combined with id");
});

test('an unparsable time boundary returns an error instead of a crash', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldNotReceive('get');

    $response = (new ExceptionsTool())->handle(new Request(['since' => 'yesterday-ish']), $repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain('Invalid time value');
});
