<?php

use Illuminate\Support\Facades\DB;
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
use Tests\Helpers\TelescopeTestHelpers;

function userTagEntry(string $id, int $sequence, string $type, array $content): EntryResult
{
    return new EntryResult($id, $sequence, 'batch-1', $type, null, $content, now()->subMinutes($sequence), []);
}

beforeEach(function () {
    // Only the integration test touches the database; migrations are cheap on
    // the in-memory testbench database.
    $this->artisan('migrate', [
        '--path' => 'vendor/laravel/telescope/database/migrations',
        '--realpath' => true,
        '--force' => true,
    ]);
});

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

test('a non scalar or garbage user id fails with a clear message', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldNotReceive('get');

    foreach (['user id; drop', ['7'], true] as $badUser) {
        $response = (new RequestsTool())->handle(new Request(['user' => $badUser]), $repository);

        expect($response->isError())->toBeTrue();
        expect($response->content()->toArray()['text'] ?? '')->toContain('user must be the authenticated user ID');
    }
});

test('user ids other than plain numbers work — UUIDs and ULIDs are valid auth identifiers', function () {
    $entries = collect([
        userTagEntry('req-1', 1, 'request', ['method' => 'GET', 'uri' => '/uuid-user', 'response_status' => 200]),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REQUEST, Mockery::on(function (EntryQueryOptions $options) {
            return $options->tag === 'Auth:018d6a1e-2c4e-7f3a-9b1c-2f4e6a8b0c1d';
        }))
        ->once()
        ->andReturn($entries);

    $text = (new RequestsTool())->handle(new Request(['user' => '018d6a1e-2c4e-7f3a-9b1c-2f4e6a8b0c1d']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('/uuid-user');
});

test('numeric user ids with leading zeros normalise to the canonical tag', function () {
    $entries = collect([
        userTagEntry('req-1', 1, 'request', ['method' => 'GET', 'uri' => '/james-bond', 'response_status' => 200]),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::REQUEST, Mockery::on(function (EntryQueryOptions $options) {
            return $options->tag === 'Auth:7';
        }))
        ->once()
        ->andReturn($entries);

    $text = (new RequestsTool())->handle(new Request(['user' => '007']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('/james-bond');
});

test('a result narrowed by user names the tag and suggests the cross-tool filter', function () {
    $entries = collect([
        userTagEntry('req-1', 1, 'request', ['method' => 'GET', 'uri' => '/mine', 'response_status' => 200]),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andReturn($entries);

    $response = (new RequestsTool())->handle(new Request(['user' => 7]), $repository);
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Filtered by user 7 (tag Auth:7) — the same user filter works on requests, exceptions, queries, logs and http-client.')
        ->toContain('"user_tag": "Auth:7"');
});

test('exceptions tool unbounded listing handles an empty Collection with a user filter', function () {
    // The repository returns a Collection, which empty() never treats as
    // empty — the tagged empty message must still come through.
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::EXCEPTION, Mockery::on(function (EntryQueryOptions $options) {
            return $options->tag === 'Auth:7';
        }))
        ->once()
        ->andReturn(collect([]));

    $response = (new ExceptionsTool())->handle(new Request(['user' => 7]), $repository);

    expect($response->isError())->toBeFalse();
    expect($response->content()->toArray()['text'] ?? '')->toContain('No exceptions found for user 7 (tag Auth:7).');
});

test('an empty result with a user filter explains which tag was searched', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andReturn(collect([]));

    $response = (new RequestsTool())->handle(new Request(['user' => 7]), $repository);
    $text = $response->content()->toArray()['text'] ?? '';

    expect($response->isError())->toBeFalse();
    expect($text)->toContain('No requests found for user 7 (tag Auth:7).')
        ->toContain('Telescope only records the Auth:7 tag on entries made while the default guard had a user');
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

test('the user tag filter works against the real repository binding', function () {
    // Two request entries, tagged as different users — as Telescope does when
    // each request runs under an authenticated user.
    $id7 = TelescopeTestHelpers::createRequestEntry('batch-7', ['uri' => '/for-user-7', 'method' => 'GET', 'response_status' => 200, 'duration' => 5]);
    $id9 = TelescopeTestHelpers::createRequestEntry('batch-9', ['uri' => '/for-user-9', 'method' => 'GET', 'response_status' => 200, 'duration' => 5]);

    DB::connection(TelescopeTestHelpers::telescopeConnection())
        ->table('telescope_entries_tags')->insert([
            ['entry_uuid' => $id7, 'tag' => 'Auth:7'],
        ]);
    DB::connection(TelescopeTestHelpers::telescopeConnection())
        ->table('telescope_entries_tags')->insert([
            ['entry_uuid' => $id9, 'tag' => 'Auth:9'],
        ]);

    $text = (new RequestsTool())->handle(new Request(['user' => 7]), app(EntriesRepository::class))->content()->toArray()['text'] ?? '';

    expect($text)->toContain('/for-user-7')
        ->not->toContain('/for-user-9');
});
