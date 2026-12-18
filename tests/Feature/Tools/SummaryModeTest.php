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

function summaryEntry(string $id, int $sequence, string $type, array $content): EntryResult
{
    return new EntryResult($id, $sequence, 'batch-1', $type, null, $content, now()->subMinutes($sequence), []);
}

test('exceptions summary shows a breakdown instead of every row', function () {
    $entries = collect([
        summaryEntry('ex-4', 4, 'exception', ['class' => 'RuntimeException', 'message' => 'Fourth failure']),
        summaryEntry('ex-3', 3, 'exception', ['class' => 'ParseError', 'message' => 'Third failure']),
        summaryEntry('ex-2', 2, 'exception', ['class' => 'RuntimeException', 'message' => 'Second failure']),
        summaryEntry('ex-1', 1, 'exception', ['class' => 'TypeError', 'message' => 'First failure']),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andReturn($entries);

    $response = (new ExceptionsTool())->handle(new Request(['mode' => 'summary']), $repository);
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Application Exceptions (summary)')
        ->toContain('Breakdown by class')
        ->toContain('RuntimeException: 2 (50.0%)')
        ->toContain('Most recent 3')
        ->toContain('Fourth failure')
        ->not->toContain('First failure')
        ->not->toContain('[Unknown]')
        ->toContain('"total": 4');
});

test('default mode still returns the full table and all rows', function () {
    $entries = collect([
        summaryEntry('ex-2', 2, 'exception', ['class' => 'RuntimeException', 'message' => 'Newer failure']),
        summaryEntry('ex-1', 1, 'exception', ['class' => 'TypeError', 'message' => 'Older failure']),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andReturn($entries);

    $response = (new ExceptionsTool())->handle(new Request(), $repository);
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Application Exceptions:')
        ->toContain('Newer failure')
        ->toContain('Older failure')
        ->not->toContain('Breakdown by class');
});

test('logs summary groups by level', function () {
    $entries = collect([
        summaryEntry('log-3', 3, 'log', ['level' => 'error', 'message' => 'Boom']),
        summaryEntry('log-2', 2, 'log', ['level' => 'error', 'message' => 'Bang']),
        summaryEntry('log-1', 1, 'log', ['level' => 'info', 'message' => 'Fine']),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andReturn($entries);

    $text = (new LogsTool())->handle(new Request(['mode' => 'summary']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Breakdown by level')
        ->toContain('error: 2 (66.7%)')
        ->toContain('info: 1 (33.3%)');
});

test('queries summary normalises SQL whitespace into one bucket', function () {
    $entries = collect([
        summaryEntry('q-2', 2, 'query', ['sql' => 'SELECT  * FROM users', 'duration' => 10]),
        summaryEntry('q-1', 1, 'query', ['sql' => 'select * from users', 'duration' => 10]),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andReturn($entries);

    $text = (new QueriesTool())->handle(new Request(['mode' => 'summary']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('SELECT * FROM USERS: 2 (100.0%)');
});

test('requests and http client summaries group by status code', function () {
    $requests = collect([
        summaryEntry('req-2', 2, 'request', ['method' => 'GET', 'uri' => '/ok', 'response_status' => 200]),
        summaryEntry('req-1', 1, 'request', ['method' => 'GET', 'uri' => '/missing', 'response_status' => 404]),
    ]);
    $client = collect([
        summaryEntry('cl-2', 2, 'client_request', ['method' => 'GET', 'uri' => 'https://example.com/ok', 'response_status' => 200]),
        summaryEntry('cl-1', 1, 'client_request', ['method' => 'GET', 'uri' => 'https://example.com/fail', 'response_status' => 500]),
    ]);

    $requestRepository = Mockery::mock(EntriesRepository::class);
    $requestRepository->shouldReceive('get')->andReturn($requests);
    $clientRepository = Mockery::mock(EntriesRepository::class);
    $clientRepository->shouldReceive('get')->andReturn($client);

    $requestText = (new RequestsTool())->handle(new Request(['mode' => 'summary']), $requestRepository)->content()->toArray()['text'] ?? '';
    $clientText = (new HttpClientTool())->handle(new Request(['mode' => 'summary']), $clientRepository)->content()->toArray()['text'] ?? '';

    expect($requestText)->toContain('Breakdown by status')->toContain('200: 1 (50.0%)');
    expect($clientText)->toContain('Breakdown by status')->toContain('500: 1 (50.0%)');
});
