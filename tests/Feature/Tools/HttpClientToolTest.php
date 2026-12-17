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

test('http client tool details include the response headers and body', function () {
    $entry = new EntryResult(
        'http-401',
        null,
        'batch-401',
        'client_request',
        null,
        [
            'method' => 'GET',
            'uri' => 'https://api.example.com/session',
            'headers' => ['authorization' => '********'],
            'response_status' => 401,
            'response_headers' => ['content-type' => 'application/json'],
            'response' => ['message' => 'Unauthenticated'],
            'duration' => 300,
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('http-401')->once()->andReturn($entry);

    $text = (new HttpClientTool())->handle(new Request(['id' => 'http-401']), $repository)
        ->content()->toArray()['text'] ?? '';

    expect($text)->toContain("Response Headers:\n- content-type: application/json");
    expect($text)->toContain('Response Body:');
    expect($text)->toContain('"message": "Unauthenticated"');
});

/** HTTP client request details for an entry recorded with the given content. */
function httpClientDetailsText(array $content): string
{
    $entry = new EntryResult('http-shape', null, 'batch-shape', 'client_request', null, ['method' => 'GET', 'uri' => 'https://api.example.com/shape', 'response_status' => 200, 'duration' => 100, ...$content], now(), []);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('http-shape')->once()->andReturn($entry);

    return (new HttpClientTool())->handle(new Request(['id' => 'http-shape']), $repository)
        ->content()->toArray()['text'] ?? '';
}

test('http client tool shows a non-json response as telescope stored it rather than quoting it', function (string $stored) {
    expect(httpClientDetailsText(['response' => $stored]))->toContain("Response Body:\n{$stored}\n");
})->with([
    'purged' => 'Purged By Telescope',
    'redirect' => 'Redirected to https://example.test/login',
    'empty' => 'Empty Response',
    'plain text' => 'OK',
]);

test('http client tool shows an empty json body rather than leaving it out', function () {
    expect(httpClientDetailsText(['response' => []]))->toContain("Response Body:\n[]\n");
});

test('http client tool leaves the response out of entries recorded without one', function () {
    $text = httpClientDetailsText([]);

    expect($text)->not->toContain('Response Body:');
    expect($text)->not->toContain('Response Headers:');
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
