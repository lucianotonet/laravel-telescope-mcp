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

function userTagEntry(string $id, int $sequence, string $type, array $content): EntryResult
{
    return new EntryResult($id, $sequence, 'batch-1', $type, null, $content, now()->subMinutes($sequence), []);
}

test('requests tool narrows the read through the Auth tag', function () {
    $entries = collect([
        userTagEntry('req-1', 1, 'request', ['method' => 'GET', 'uri' => '/mine', 'response_status' => 200]),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REQUEST, Mockery::on(function (EntryQueryOptions $options) {
            return $options->tag === 'Auth:7';
        }))
        ->once()
        ->andReturnUsing(fn(string $type, EntryQueryOptions $options) => $entries->take($options->limit));

    $text = (new RequestsTool())->handle(new Request(['user' => 7]), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('/mine');
});

test('logs tool combines the user tag with its content filters', function () {
    $entries = collect([
        userTagEntry('log-2', 2, 'log', ['level' => 'error', 'message' => 'User error']),
        userTagEntry('log-1', 1, 'log', ['level' => 'info', 'message' => 'User info']),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::LOG, Mockery::on(function (EntryQueryOptions $options) {
            return $options->tag === 'Auth:3';
        }))
        ->once()
        ->andReturnUsing(fn(string $type, EntryQueryOptions $options) => $entries->take($options->limit));

    $text = (new LogsTool())->handle(new Request(['user' => 3, 'level' => 'error']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('User error')->not->toContain('User info');
});

test('queries tool narrows by tag and keeps the slow filter', function () {
    $entries = collect([
        userTagEntry('q-2', 2, 'query', ['sql' => 'select slow', 'duration' => 400]),
        userTagEntry('q-1', 1, 'query', ['sql' => 'select fast', 'duration' => 2]),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::QUERY, Mockery::on(function (EntryQueryOptions $options) {
            return $options->tag === 'Auth:1' && $options->limit === 1000;
        }))
        ->once()
        ->andReturnUsing(fn(string $type, EntryQueryOptions $options) => $entries->take($options->limit));

    $text = (new QueriesTool())->handle(new Request(['user' => 1, 'slow' => true]), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('select slow')->not->toContain('select fast');
});

test('http client tool narrows by tag', function () {
    $entries = collect([
        userTagEntry('cl-1', 1, 'client_request', ['method' => 'GET', 'uri' => 'https://example.com/api', 'response_status' => 200]),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::CLIENT_REQUEST, Mockery::on(function (EntryQueryOptions $options) {
            return $options->tag === 'Auth:9';
        }))
        ->once()
        ->andReturn($entries);

    $text = (new HttpClientTool())->handle(new Request(['user' => 9]), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('https://example.com/api');
});

test('exceptions tool narrows by tag on the global listing', function () {
    $entries = collect([
        userTagEntry('ex-1', 1, 'exception', ['class' => 'RuntimeException', 'message' => 'Tagged failure']),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::EXCEPTION, Mockery::on(function (EntryQueryOptions $options) {
            return $options->tag === 'Auth:5';
        }))
        ->once()
        ->andReturn($entries);

    $text = (new ExceptionsTool())->handle(new Request(['user' => 5]), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Tagged failure');
});

test('exceptions tool keeps the tag while scanning a time window', function () {
    $entries = collect([
        userTagEntry('ex-1', 1, 'exception', ['class' => 'RuntimeException', 'message' => 'Tagged window failure'], ),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::EXCEPTION, Mockery::on(function (EntryQueryOptions $options) {
            return $options->tag === 'Auth:5';
        }))
        ->once()
        ->andReturn($entries);

    $text = (new ExceptionsTool())->handle(new Request(['user' => 5, 'since' => '-1 hour']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Tagged window failure');
});

test('a user filter is refused on single entry and request scoped lookups', function () {
    $refused = (new ExceptionsTool())->handle(new Request(['id' => 'ex-1', 'user' => 5]), Mockery::mock(EntriesRepository::class));
    expect($refused->isError())->toBeTrue();
    expect($refused->content()->toArray()['text'])->toContain("user can't be combined with id");

    $refused = (new LogsTool())->handle(new Request(['request_id' => 'req-1', 'user' => 5]), Mockery::mock(EntriesRepository::class));
    expect($refused->isError())->toBeTrue();
    expect($refused->content()->toArray()['text'])->toContain("user can't be combined with request_id");

    $refused = (new QueriesTool())->handle(new Request(['path' => '/api', 'user' => 5]), Mockery::mock(EntriesRepository::class));
    expect($refused->isError())->toBeTrue();
    expect($refused->content()->toArray()['text'])->toContain("user can't be combined with path");

    $refused = (new HttpClientTool())->handle(new Request(['id' => 'cl-1', 'user' => 5]), Mockery::mock(EntriesRepository::class));
    expect($refused->isError())->toBeTrue();

    $refused = (new RequestsTool())->handle(new Request(['id' => 'req-1', 'user' => 5]), Mockery::mock(EntriesRepository::class));
    expect($refused->isError())->toBeTrue();
});

test('a non numeric user id fails with a clear message', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldNotReceive('get');

    $response = (new RequestsTool())->handle(new Request(['user' => 'admin']), $repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain('user must be the authenticated user ID');
});

test('an empty user parameter behaves as unset', function () {
    $entries = collect([
        userTagEntry('req-1', 1, 'request', ['method' => 'GET', 'uri' => '/any', 'response_status' => 200]),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REQUEST, Mockery::on(function (EntryQueryOptions $options) {
            return $options->tag === null;
        }))
        ->once()
        ->andReturn($entries);

    $text = (new RequestsTool())->handle(new Request(['user' => '']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('/any');
});
