<?php

use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Telescope\Contracts\EntriesRepository;
use LucianoTonet\TelescopeMcp\Mcp\Tools\QueriesTool;

/**
 * The rows look exactly like what QueryWatcher stores: `sql` with bindings
 * already replaced and `hash` as md5 of the prepared SQL (placeholders
 * intact) — the fingerprint an N+1 leaves behind.
 */
function n1DbRow(string $uuid, string $sql, string $hash, float $duration, string $file, int $line): object
{
    return (object) [
        'uuid' => $uuid,
        'batch_id' => 'batch-42',
        'type' => 'query',
        'content' => json_encode(['sql' => $sql, 'hash' => $hash, 'duration' => $duration, 'file' => $file, 'line' => $line]),
        'created_at' => '2026-12-18 11:00:00',
    ];
}

function mockN1Database(): void
{
    DB::shouldReceive('connection')->andReturnSelf();
    DB::shouldReceive('table')->with('telescope_entries')->andReturnSelf();
    DB::shouldReceive('where')->with('uuid', 'req-n1')->andReturnSelf();
    DB::shouldReceive('first')->andReturn((object) ['batch_id' => 'batch-42']);
    DB::shouldReceive('where')->with('batch_id', 'batch-42')->andReturnSelf();
    DB::shouldReceive('where')->with('type', 'query')->andReturnSelf();
    DB::shouldReceive('orderBy')->andReturnSelf();
    DB::shouldReceive('limit')->with(50)->andReturnSelf();
    DB::shouldReceive('limit')->with(1000)->andReturnSelf();
    DB::shouldReceive('count')->andReturn(42);
}

test('a prepared statement running 5+ times with different values is flagged as an N+1', function () {
    mockN1Database();

    $prepared = 'select * from users where id = ?';
    $hash = md5($prepared);

    $rows = collect();
    foreach (range(1, 41) as $i) {
        $rows->push(n1DbRow("q-{$i}", "select * from users where id = {$i}", $hash, 1.0, '/app/User.php', 10));
    }
    $rows->push(n1DbRow('q-42', "select * from posts where user_id = '77'", md5("select * from posts where user_id = ?"), 2.0, '/app/Post.php', 20));

    DB::shouldReceive('get')->andReturn($rows);

    $response = (new QueriesTool())->handle(new Request(['request_id' => 'req-n1', 'repeated' => true]), Mockery::mock(EntriesRepository::class));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Likely N+1 patterns (same prepared SQL running 5+ times in this request, read statements only):')
        ->toContain('select * from users where id = 1')
        ->toContain('41 runs, 41.00 ms total')
        ->toContain('first at /app/User.php:10')
        ->toContain('N+1 analysis covered all 42 queries in this request.')
        ->toContain('"repeated_analysis"');
});

test('write statements are not reported as an N+1', function () {
    mockN1Database();

    $rows = collect();
    foreach (range(1, 6) as $i) {
        $rows->push(n1DbRow("q-{$i}", "insert into audit_logs (user_id) values ({$i})", md5('insert into audit_logs (user_id) values (?)'), 1.0, '/app/Audit.php', 5));
    }

    DB::shouldReceive('get')->andReturn($rows);

    $response = (new QueriesTool())->handle(new Request(['request_id' => 'req-n1', 'repeated' => true]), Mockery::mock(EntriesRepository::class));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->not->toContain('Likely N+1 patterns')
        ->not->toContain('"repeated"');
});

test('the analysis covers every query of the request, past the display limit', function () {
    mockN1Database();

    $prepared = 'select * from orders where customer_id = ?';
    $hash = md5($prepared);

    // 12 identical statements, all of them past position 50 of the request.
    $rows = collect();
    foreach (range(1, 12) as $i) {
        $rows->push(n1DbRow("q-{$i}", "select * from orders where customer_id = {$i}", $hash, 3.0, '/app/Order.php', 30));
    }
    $rows->push(n1DbRow('q-0', 'select * from settings', md5('select * from settings'), 0.5, '/app/Settings.php', 1));

    DB::shouldReceive('limit')->with(5)->andReturnSelf();
    DB::shouldReceive('count')->andReturn(13);
    DB::shouldReceive('get')->andReturn($rows);

    $response = (new QueriesTool())->handle(new Request(['request_id' => 'req-n1', 'repeated' => true, 'limit' => 5]), Mockery::mock(EntriesRepository::class));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Likely N+1 patterns')
        ->toContain('12 runs, 36.00 ms total')
        ->toContain('N+1 analysis covered 13 of 42 queries in this request');
});

test('shapes below the threshold are not reported', function () {
    mockN1Database();

    $prepared = 'select * from users where id = ?';
    $rows = collect([
        n1DbRow('q-1', 'select * from users where id = 1', md5($prepared), 1.0, '/app/User.php', 10),
        n1DbRow('q-2', 'select * from users where id = 2', md5($prepared), 1.0, '/app/User.php', 10),
    ]);

    DB::shouldReceive('get')->andReturn($rows);

    $response = (new QueriesTool())->handle(new Request(['request_id' => 'req-n1', 'repeated' => true]), Mockery::mock(EntriesRepository::class));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->not->toContain('Likely N+1 patterns')
        ->not->toContain('"repeated"');
});

test('repeated is refused on a global listing without request_id or path', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldNotReceive('get');

    $response = (new QueriesTool())->handle(new Request(['repeated' => true]), $repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain('repeated requires request_id or path');
});

test('repeated is refused on a single query lookup', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldNotReceive('find');

    $response = (new QueriesTool())->handle(new Request(['id' => 'q-1', 'repeated' => true]), $repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain("repeated can't be combined with id");
});

test('repeated is refused on an id lookup even when a lookup parameter is also present', function () {
    // id wins over request_id, so repeated would be silently ignored — the
    // Copilot review caught this combination slipping past the guard.
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldNotReceive('find');
    $repository->shouldNotReceive('get');

    $response = (new QueriesTool())->handle(new Request(['id' => 'q-1', 'repeated' => true, 'request_id' => 'req-n1']), $repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain("repeated can't be combined with id");
});

test('repeated is refused with mode summary instead of being silently ignored', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldNotReceive('get');

    $response = (new QueriesTool())->handle(new Request(['request_id' => 'req-n1', 'repeated' => true, 'mode' => 'summary']), $repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain("repeated can't be combined with mode=summary");
});

test('an empty request_id is treated as unset by the repeated guard', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldNotReceive('get');

    $response = (new QueriesTool())->handle(new Request(['repeated' => true, 'request_id' => '']), $repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain('repeated requires request_id or path');
});

test('queries for a request without repeated stays unchanged', function () {
    DB::shouldReceive('connection')->andReturnSelf();
    DB::shouldReceive('table')->with('telescope_entries')->andReturnSelf();
    DB::shouldReceive('where')->with('uuid', 'req-n1')->once()->andReturnSelf();
    DB::shouldReceive('first')->once()->andReturn((object) ['batch_id' => 'batch-42']);
    DB::shouldReceive('where')->with('batch_id', 'batch-42')->once()->andReturnSelf();
    DB::shouldReceive('where')->with('type', 'query')->once()->andReturnSelf();
    DB::shouldReceive('orderBy')->with('sequence', 'asc')->once()->andReturnSelf();
    DB::shouldReceive('limit')->with(50)->once()->andReturnSelf();
    DB::shouldReceive('get')->once()->andReturn(collect([
        n1DbRow('q-1', 'select * from users where id = 1', md5('select * from users where id = ?'), 1.0, '/app/User.php', 10),
    ]));

    $response = (new QueriesTool())->handle(new Request(['request_id' => 'req-n1']), Mockery::mock(EntriesRepository::class));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Queries for Request: req-n1')
        ->not->toContain('Likely N+1 patterns');
});
