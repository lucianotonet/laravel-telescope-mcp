<?php

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryResult;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Mcp\Tools\RequestsTool;

test('requests tool lists no requests when repository returns empty', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn([]);

    $tool = new RequestsTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response)->toBeInstanceOf(Response::class);
    expect($response->content()->toArray()['text'] ?? '')->toContain('No requests found');
});

test('requests tool lists requests when repository returns entries', function () {
    $entry = new EntryResult(
        'id-1',
        null,
        'batch-1',
        'request',
        null,
        [
            'method' => 'GET',
            'uri' => '/api/test',
            'response_status' => 200,
            'duration' => 10,
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new RequestsTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('HTTP Requests');
    expect($response->content()->toArray()['text'] ?? '')->toContain('/api/test');
});

test('requests tool returns details when id is provided', function () {
    $entry = new EntryResult(
        'req-123',
        null,
        'batch-1',
        'request',
        null,
        [
            'method' => 'GET',
            'uri' => '/detail',
            'response_status' => 200,
            'duration' => 5,
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('req-123')->once()->andReturn($entry);

    $tool = new RequestsTool();
    $response = $tool->handle(new Request(['id' => 'req-123', 'include_related' => false]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('HTTP Request Details');
    expect($response->content()->toArray()['text'] ?? '')->toContain('/detail');
});

test('requests tool details include the response headers and body', function () {
    $entry = new EntryResult(
        'req-401',
        null,
        'batch-401',
        'request',
        null,
        [
            'method' => 'POST',
            'uri' => '/webhooks',
            'headers' => ['x-signature' => '********'],
            'payload' => ['type' => 'Integration.Activated'],
            'response_status' => 401,
            'response_headers' => ['content-type' => 'application/json'],
            'response' => ['message' => 'Missing agencyRef'],
            'duration' => 10,
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('req-401')->once()->andReturn($entry);

    $text = (new RequestsTool())->handle(new Request(['id' => 'req-401', 'include_related' => false]), $repository)
        ->content()->toArray()['text'] ?? '';

    expect($text)->toContain("Response Headers:\n- content-type: application/json");
    expect($text)->toContain('Response Body:');
    expect($text)->toContain('"message": "Missing agencyRef"');
});

/** Request details for an entry recorded with the given content. */
function requestDetailsText(array $content): string
{
    $entry = new EntryResult('req-shape', null, 'batch-shape', 'request', null, ['method' => 'GET', 'uri' => '/shape', 'response_status' => 200, ...$content], now(), []);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('req-shape')->once()->andReturn($entry);

    return (new RequestsTool())->handle(new Request(['id' => 'req-shape', 'include_related' => false]), $repository)
        ->content()->toArray()['text'] ?? '';
}

test('requests tool shows a non-json response as telescope stored it', function (string $stored) {
    expect(requestDetailsText(['response' => $stored]))->toContain("Response Body:\n{$stored}\n");
})->with([
    'html' => 'HTML Response',
    'redirect' => 'Redirected to https://example.test/login',
    'empty' => 'Empty Response',
    'over the size limit' => 'Purged By Telescope',
    'plain text' => 'OK',
]);

test('requests tool shows an empty json body rather than leaving it out', function () {
    expect(requestDetailsText(['response' => []]))->toContain("Response Body:\n[]\n");
});

test('requests tool shows a view response as its name and data', function () {
    $text = requestDetailsText(['response' => ['view' => '/views/welcome.blade.php', 'data' => ['title' => 'Home']]]);

    expect($text)->toContain('"view": "\/views\/welcome.blade.php"');
    expect($text)->toContain('"title": "Home"');
});

test('requests tool leaves the response out of entries recorded without one', function () {
    $text = requestDetailsText([]);

    expect($text)->not->toContain('Response Body:');
    expect($text)->not->toContain('Response Headers:');
});

test('requests tool returns error when id not found', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')
        ->with('non-existent')
        ->once()
        ->andThrow(new \Exception('Not found'));

    $tool = new RequestsTool();
    $response = $tool->handle(new Request(['id' => 'non-existent']), $repository);

    expect($response->isError())->toBeTrue();
});

test('requests tool respects limit parameter', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([]));

    $tool = new RequestsTool();
    $response = $tool->handle(new Request(['limit' => 2]), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('HTTP Requests');
    expect($text)->toContain('"total": 0');
});

test('requests tool filters by method status and path', function () {
    $entries = collect([
        new EntryResult('req-1', null, 'batch-1', 'request', null, [
            'method' => 'POST',
            'uri' => '/api/admin/terminal?foo=bar',
            'response_status' => 200,
            'duration' => 5,
            'created_at' => now()->toIso8601String(),
        ], now(), []),
        new EntryResult('req-2', null, 'batch-2', 'request', null, [
            'method' => 'GET',
            'uri' => '/api/other',
            'response_status' => 403,
            'duration' => 5,
            'created_at' => now()->toIso8601String(),
        ], now(), []),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new RequestsTool();
    $response = $tool->handle(new Request([
        'method' => 'POST',
        'status' => 200,
        'path' => '/api/admin/terminal',
    ]), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('req-1');
    expect($text)->not->toContain('req-2');
});

test('requests tool handles malformed uri path parsing fallback', function () {
    $malformedUri = 'http://[::1';

    $entries = collect([
        new EntryResult('req-bad-uri', null, 'batch-1', 'request', null, [
            'method' => 'GET',
            'uri' => $malformedUri,
            'response_status' => 200,
            'duration' => 1,
            'created_at' => now()->toIso8601String(),
        ], now(), []),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new RequestsTool();
    $response = $tool->handle(new Request(['path' => $malformedUri]), $repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('req-bad-uri');
});

test('requests tool reads requests recorded before the given sequence', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REQUEST, Mockery::on(fn(EntryQueryOptions $options) => $options->beforeSequence === 50))
        ->once()
        ->andReturn(collect([
            new EntryResult('request-49', 49, 'batch-49', 'request', null, ['method' => 'GET', 'uri' => "/items/49", 'response_status' => 200, 'duration' => 5], now(), []),
        ]));

    $tool = new RequestsTool();
    $response = $tool->handle(new Request(['before' => 50]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('/items/49');
});

test('requests tool gives the sequence to carry on from when a filter reads 100 requests', function () {
    $entries = collect(range(100, 1))->map(fn(int $i) => new EntryResult("request-{$i}", $i, "batch-{$i}", 'request', null, ['method' => 'GET', 'uri' => "/items/{$i}", 'response_status' => 200, 'duration' => 5], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new RequestsTool();
    $response = $tool->handle(new Request(['method' => 'POST']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Searched 100 requests')->toContain('Pass before: 1 to search further back');
});

test('requests tool carries on from the last match shown when more match than the limit', function () {
    $entries = collect(range(3, 1))->map(fn(int $i) => new EntryResult("request-{$i}", $i, "batch-{$i}", 'request', null, ['method' => 'GET', 'uri' => "/items/{$i}", 'response_status' => 200, 'duration' => 5], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new RequestsTool();
    $text = $tool->handle(new Request(['status' => 200, 'limit' => 2]), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Showing the first 2 matching requests')->toContain('Pass before: 2 to search further back');
});

test('requests tool carries on from the 50th match when all 100 requests read match the filter', function () {
    $entries = collect(range(200, 101))->map(fn(int $i) => new EntryResult("request-{$i}", $i, "batch-{$i}", 'request', null, ['method' => 'GET', 'uri' => "/items/{$i}", 'response_status' => 200, 'duration' => 5], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REQUEST, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new RequestsTool();
    $text = $tool->handle(new Request(['status' => 200]), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('"total": 50')->toContain('Pass before: 151 to search further back');
});
