<?php

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryResult;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Mcp\Tools\HttpClientTool;

test('http client tool lists no requests when repository returns empty', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::CLIENT_REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn([]);

    $tool = new HttpClientTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response)->toBeInstanceOf(Response::class);
    expect($response->content()->toArray()['text'] ?? '')->toContain('No HTTP client requests found');
});

test('http client tool lists requests when repository returns entries', function () {
    $entry = new EntryResult(
        'http-1',
        null,
        'batch-1',
        'client_request',
        null,
        [
            'method' => 'GET',
            'uri' => 'https://api.example.com/test',
            'response_status' => 200,
            'duration' => 150,
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::CLIENT_REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new HttpClientTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('HTTP Client Requests');
    expect($response->content()->toArray()['text'] ?? '')->toContain('api.example.com');
});

test('http client tool returns details when id is provided', function () {
    $entry = new EntryResult(
        'http-123',
        null,
        'batch-123',
        'client_request',
        null,
        [
            'method' => 'POST',
            'uri' => 'https://api.example.com/create',
            'response_status' => 201,
            'duration' => 250,
            'headers' => ['Content-Type' => 'application/json'],
            'payload' => ['name' => 'Test'],
            'response' => ['id' => 123],
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('http-123')->once()->andReturn($entry);

    $tool = new HttpClientTool();
    $response = $tool->handle(new Request(['id' => 'http-123']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('HTTP Client Request Details');
    expect($response->content()->toArray()['text'] ?? '')->toContain('POST');
});

test('http client tool returns error when id not found', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')
        ->with('non-existent')
        ->once()
        ->andThrow(new \Exception('Not found'));

    $tool = new HttpClientTool();
    $response = $tool->handle(new Request(['id' => 'non-existent']), $repository);

    expect($response->isError())->toBeTrue();
});

test('http client tool filters by method', function () {
    $entry = new EntryResult(
        'http-1',
        null,
        'batch-1',
        'client_request',
        null,
        [
            'method' => 'DELETE',
            'uri' => 'https://api.example.com/delete',
            'response_status' => 204,
            'duration' => 100,
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::CLIENT_REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new HttpClientTool();
    $response = $tool->handle(new Request(['method' => 'DELETE']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('DELETE');
});

test('http client tool filters by status code', function () {
    $entry = new EntryResult(
        'http-1',
        null,
        'batch-1',
        'client_request',
        null,
        [
            'method' => 'GET',
            'uri' => 'https://api.example.com/error',
            'response_status' => 404,
            'duration' => 50,
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::CLIENT_REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new HttpClientTool();
    $response = $tool->handle(new Request(['status' => 404]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('404');
});

test('http client tool filters by method status and url without tags', function () {
    $entries = collect([
        new EntryResult('http-1', null, 'batch-1', 'client_request', null, [
            'method' => 'POST',
            'uri' => 'https://api.example.com/v1/orders?page=2',
            'response_status' => 422,
            'duration' => 120,
        ], now(), []),
        new EntryResult('http-2', null, 'batch-2', 'client_request', null, [
            'method' => 'GET',
            'uri' => 'https://api.example.com/v1/orders',
            'response_status' => 422,
            'duration' => 80,
        ], now(), []),
        new EntryResult('http-3', null, 'batch-3', 'client_request', null, [
            'method' => 'POST',
            'uri' => 'https://other.example.com/v1/orders',
            'response_status' => 200,
            'duration' => 60,
        ], now(), []),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::CLIENT_REQUEST, Mockery::on(fn(EntryQueryOptions $options) => $options->tag === null && $options->limit === 100))
        ->once()
        ->andReturn($entries);

    $tool = new HttpClientTool();
    $response = $tool->handle(new Request([
        'method' => 'post',
        'status' => 422,
        'url' => 'API.example.com/v1/orders',
    ]), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('http-1');
    expect($text)->not->toContain('http-2');
    expect($text)->not->toContain('http-3');
});

test('http client tool applies the limit after filtering', function () {
    $entries = collect(range(1, 5))->map(fn(int $i) => new EntryResult("http-{$i}", null, "batch-{$i}", 'client_request', null, [
        'method' => 'GET',
        'uri' => "https://api.example.com/items/{$i}",
        'response_status' => 500,
        'duration' => 10,
    ], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::CLIENT_REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new HttpClientTool();
    $response = $tool->handle(new Request(['status' => 500, 'limit' => 2]), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('"total": 2');
    expect($text)->not->toContain('http-3');
});

test('http client tool filters by status 0 for failed connections', function () {
    $entries = collect([
        // Telescope records a ConnectionFailed request without a response_status.
        new EntryResult('http-1', null, 'batch-1', 'client_request', null, [
            'method' => 'GET',
            'uri' => 'https://down.example.com/health',
            'headers' => [],
            'payload' => [],
        ], now(), []),
        new EntryResult('http-2', null, 'batch-2', 'client_request', null, [
            'method' => 'GET',
            'uri' => 'https://api.example.com/health',
            'response_status' => 200,
            'duration' => 40,
        ], now(), []),
        new EntryResult('http-3', null, 'batch-3', 'client_request', null, [
            'method' => 'GET',
            'uri' => 'https://api.example.com/broken',
            'response_status' => 500,
            'duration' => 70,
        ], now(), []),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::CLIENT_REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new HttpClientTool();
    $response = $tool->handle(new Request(['status' => 0]), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('http-1');
    expect($text)->not->toContain('http-2');
    expect($text)->not->toContain('http-3');
});

test('http client tool reads requests recorded before the given sequence', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::CLIENT_REQUEST, Mockery::on(fn(EntryQueryOptions $options) => $options->beforeSequence === 50))
        ->once()
        ->andReturn(collect([
            new EntryResult('http-49', 49, 'batch-49', 'client_request', null, [
                'method' => 'GET',
                'uri' => 'https://api.example.com/items/49',
                'response_status' => 200,
            ], now(), []),
        ]));

    $tool = new HttpClientTool();
    $response = $tool->handle(new Request(['before' => 50]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('http-49');
});

test('http client tool gives the sequence to carry on from when a filter reads 100 requests', function () {
    $entries = collect(range(100, 1))->map(fn(int $i) => new EntryResult("http-{$i}", $i, "batch-{$i}", 'client_request', null, [
        'method' => 'GET',
        'uri' => "https://api.example.com/items/{$i}",
        'response_status' => 200,
    ], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::CLIENT_REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new HttpClientTool();
    $response = $tool->handle(new Request(['method' => 'POST']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Pass before: 1 to search further back');
});

test('http client tool does not offer to carry on when a filter reads fewer than 100 requests', function () {
    $entries = collect(range(3, 1))->map(fn(int $i) => new EntryResult("http-{$i}", $i, "batch-{$i}", 'client_request', null, [
        'method' => 'GET',
        'uri' => "https://api.example.com/items/{$i}",
        'response_status' => 200,
    ], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::CLIENT_REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new HttpClientTool();
    $response = $tool->handle(new Request(['method' => 'POST']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->not->toContain('Pass before');
});

test('http client tool reads nothing for before 0 rather than the latest requests', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::CLIENT_REQUEST, Mockery::on(fn(EntryQueryOptions $options) => $options->beforeSequence === 1))
        ->once()
        ->andReturn(collect([]));

    $tool = new HttpClientTool();
    $response = $tool->handle(new Request(['before' => 0]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('"total": 0');
});

test('http client tool carries on from the last match shown when more match than the limit', function () {
    $entries = collect(range(3, 1))->map(fn(int $i) => new EntryResult("client_request-{$i}", $i, "batch-{$i}", 'client_request', null, ['method' => 'GET', 'uri' => "https://api.example.com/items/{$i}", 'response_status' => 200], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::CLIENT_REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new HttpClientTool();
    $text = $tool->handle(new Request(['status' => 200, 'limit' => 2]), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Showing the first 2 matching requests')->toContain('Pass before: 2 to search further back');
});

test('http client tool carries on from the 50th match when all 100 requests read match the filter', function () {
    $entries = collect(range(200, 101))->map(fn(int $i) => new EntryResult("client_request-{$i}", $i, "batch-{$i}", 'client_request', null, ['method' => 'GET', 'uri' => "https://api.example.com/items/{$i}", 'response_status' => 200], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::CLIENT_REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new HttpClientTool();
    $text = $tool->handle(new Request(['status' => 200]), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('"total": 50')->toContain('Pass before: 151 to search further back');
});

test('http client tool refuses a negative limit rather than dropping matches from the end', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldNotReceive('get');

    $tool = new HttpClientTool();
    $response = $tool->handle(new Request(['url' => 'api.example.com', 'limit' => -2]), $repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain('limit must be 0 or more');
});

test('http client tool gives no carry-on cursor when a limit of 0 shows nothing', function () {
    $entries = collect(range(100, 1))->map(fn(int $i) => new EntryResult("http-{$i}", $i, "batch-{$i}", 'client_request', null, [
        'method' => 'GET',
        'uri' => "https://api.example.com/items/{$i}",
        'response_status' => 200,
    ], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::CLIENT_REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new HttpClientTool();
    $text = $tool->handle(new Request(['method' => 'GET', 'limit' => 0]), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('"total": 0')->not->toContain('Pass before');
});
