<?php

use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Telescope\Contracts\EntriesRepository;
use LucianoTonet\TelescopeMcp\Mcp\Tools\QueriesTool;
use Tests\Helpers\TelescopeTestHelpers;

beforeEach(function () {
    // Only the integration test touches the database; migrations are cheap on
    // the in-memory testbench database.
    $this->artisan('migrate', [
        '--path' => 'vendor/laravel/telescope/database/migrations',
        '--realpath' => true,
        '--force' => true,
    ]);
});

/**
 * The rows look exactly like what QueryWatcher stores: `sql` with bindings
 * already replaced, `hash` as md5 of the prepared SQL (placeholders intact),
 * and `time` as the numeric-string duration.
 */
function n1DbRow(string $uuid, string $sql, string $hash, string $time, string $file, int $line): object
{
    return (object) [
        'uuid' => $uuid,
        'batch_id' => 'batch-42',
        'type' => 'query',
        'content' => json_encode(['sql' => $sql, 'hash' => $hash, 'time' => $time, 'file' => $file, 'line' => $line]),
        'created_at' => '2026-12-18 11:00:00',
    ];
}

function mockN1Database(int $totalQueries = 42, ?\Illuminate\Support\Collection $rows = null): void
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
    DB::shouldReceive('count')->andReturn($totalQueries);
    DB::shouldReceive('get')->andReturn($rows ?? collect([]));
}

test('a prepared statement running 5+ times with different values is flagged as an N+1', function () {
    $prepared = 'select * from users where id = ?';
    $hash = md5($prepared);

    $rows = collect();
    foreach (range(1, 41) as $i) {
        $rows->push(n1DbRow("q-{$i}", "select * from users where id = {$i}", $hash, '1.00', '/app/User.php', 10));
    }
    $rows->push(n1DbRow('q-42', "select * from posts where user_id = '77'", md5("select * from posts where user_id = ?"), '2.00', '/app/Post.php', 20));

    mockN1Database(42, $rows);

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
    $rows = collect();
    foreach (range(1, 6) as $i) {
        $rows->push(n1DbRow("q-{$i}", "insert into audit_logs (user_id) values ({$i})", md5('insert into audit_logs (user_id) values (?)'), '1.00', '/app/Audit.php', 5));
    }

    mockN1Database(6, $rows);

    $response = (new QueriesTool())->handle(new Request(['request_id' => 'req-n1', 'repeated' => true]), Mockery::mock(EntriesRepository::class));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->not->toContain('Likely N+1 patterns')
        ->not->toContain('"repeated"');
});

test('the analysis covers every query of the request, past the display limit', function () {
    $prepared = 'select * from orders where customer_id = ?';
    $hash = md5($prepared);

    // Five unrelated queries fill the display slice; the twelve that share a
    // fingerprint sit past position 5, so only the full analysis read sees
    // them — if the code analysed the display slice, this test would fail.
    $rows = collect();
    foreach (range(1, 5) as $i) {
        $rows->push(n1DbRow("q-top-{$i}", "select * from settings where key = 'k{$i}'", md5("select * from settings"), '0.50', '/app/Settings.php', $i));
    }
    foreach (range(1, 12) as $i) {
        $rows->push(n1DbRow("q-{$i}", "select * from orders where customer_id = {$i}", $hash, '3.00', '/app/Order.php', 30));
    }

    mockN1Database(17, $rows);

    $response = (new QueriesTool())->handle(new Request(['request_id' => 'req-n1', 'repeated' => true, 'limit' => 5]), Mockery::mock(EntriesRepository::class));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Total: 5 queries')
        ->toContain('Likely N+1 patterns')
        ->toContain('12 runs, 36.00 ms total')
        ->toContain('N+1 analysis covered all 17 queries in this request.')
        // The display table shows only the five unrelated queries; the twelve
        // N+1 rows appear only inside the analysis block, which legitimately
        // quotes their SQL.
        ->not->toContain('q-5   select * from orders');
});

test('shapes below the threshold are not reported', function () {
    $prepared = 'select * from users where id = ?';
    $rows = collect([
        n1DbRow('q-1', 'select * from users where id = 1', md5($prepared), '1.00', '/app/User.php', 10),
        n1DbRow('q-2', 'select * from users where id = 2', md5($prepared), '1.00', '/app/User.php', 10),
    ]);

    mockN1Database(2, $rows);

    $response = (new QueriesTool())->handle(new Request(['request_id' => 'req-n1', 'repeated' => true]), Mockery::mock(EntriesRepository::class));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->not->toContain('Likely N+1 patterns')
        ->not->toContain('"repeated"');
});

test('an empty hash value does not collapse unrelated queries into one bucket', function () {
    $rows = collect();
    foreach (range(1, 6) as $i) {
        $rows->push(n1DbRow("q-{$i}", "select * from users where id = {$i}", '', '1.00', '/app/User.php', 10));
    }

    mockN1Database(6, $rows);

    $response = (new QueriesTool())->handle(new Request(['request_id' => 'req-n1', 'repeated' => true]), Mockery::mock(EntriesRepository::class));
    $text = $response->content()->toArray()['text'] ?? '';

    // Each statement has different values and an empty hash, so md5 of the
    // stored SQL is the only grouping key — six buckets, none above the
    // threshold.
    expect($text)->not->toContain('Likely N+1 patterns');
});

test('repeated keeps the analysis when the display limit is zero', function () {
    $hash = md5('select * from users where id = ?');
    $rows = collect();
    foreach (range(1, 6) as $i) {
        $rows->push(n1DbRow("q-{$i}", "select * from users where id = {$i}", $hash, '1.00', '/app/User.php', 10));
    }

    mockN1Database(6, $rows);

    $response = (new QueriesTool())->handle(
        new Request(['request_id' => 'req-n1', 'repeated' => true, 'limit' => 0]),
        Mockery::mock(EntriesRepository::class)
    );
    $text = $response->content()->toArray()['text'] ?? '';

    // The display slice is empty, but the analysis read the whole batch —
    // returning "No queries found" here would discard it.
    expect($text)->not->toContain('No queries found')
        ->toContain('Total: 0 queries')
        ->toContain('Likely N+1 patterns')
        ->toContain('6 runs, 6.00 ms total')
        ->toContain('N+1 analysis covered all 6 queries in this request.')
        ->toContain('"queries": []')
        ->not->toContain('q-1');
});

test('repeated with limit zero still reports when the request has no queries', function () {
    mockN1Database(0, collect());

    $response = (new QueriesTool())->handle(
        new Request(['request_id' => 'req-n1', 'repeated' => true, 'limit' => 0]),
        Mockery::mock(EntriesRepository::class)
    );

    expect($response->content()->toArray()['text'] ?? '')->toContain('No queries found for request: req-n1');
});

test('leading SQL comments do not hide read statements from N+1 detection', function () {
    $hash = md5('select * from users where id = ?');
    $rows = collect();
    foreach (range(1, 6) as $i) {
        $prefix = match ($i % 3) {
            0 => '/* trace */ ',
            1 => "-- trace\n",
            default => "/* outer /* inner */ still outer */\n",
        };
        $rows->push(n1DbRow("q-{$i}", $prefix . "select * from users where id = {$i}", $hash, '1.00', '/app/User.php', 10));
    }

    mockN1Database(6, $rows);

    $response = (new QueriesTool())->handle(
        new Request(['request_id' => 'req-n1', 'repeated' => true]),
        Mockery::mock(EntriesRepository::class)
    );
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Likely N+1 patterns')
        ->toContain('6 runs, 6.00 ms total')
        // Original SQL with its comment is kept verbatim, not normalized.
        ->toContain('/* trace */ select * from users where id = 3');
});

test('comments before a write statement do not make it look like a read', function () {
    $rows = collect();
    foreach (range(1, 6) as $i) {
        $rows->push(n1DbRow(
            "q-{$i}",
            "/* select */\ninsert into audit_logs (user_id) values ({$i})",
            md5('insert into audit_logs (user_id) values (?)'),
            '1.00',
            '/app/Audit.php',
            5
        ));
    }

    mockN1Database(6, $rows);

    $response = (new QueriesTool())->handle(
        new Request(['request_id' => 'req-n1', 'repeated' => true]),
        Mockery::mock(EntriesRepository::class)
    );
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->not->toContain('Likely N+1 patterns')
        ->not->toContain('"repeated"');
});

test('an unterminated SQL comment is not treated as a read statement', function () {
    $rows = collect();
    foreach (range(1, 6) as $i) {
        $rows->push(n1DbRow("q-{$i}", "/* unterminated select * from users where id = {$i}", md5('x'), '1.00', '/app/X.php', 1));
    }

    mockN1Database(6, $rows);

    $response = (new QueriesTool())->handle(
        new Request(['request_id' => 'req-n1', 'repeated' => true]),
        Mockery::mock(EntriesRepository::class)
    );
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
    $rows = collect([
        n1DbRow('q-1', 'select * from users where id = 1', md5('select * from users where id = ?'), '1.00', '/app/User.php', 10),
    ]);

    mockN1Database(1, $rows);

    $response = (new QueriesTool())->handle(new Request(['request_id' => 'req-n1']), Mockery::mock(EntriesRepository::class));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Queries for Request: req-n1')
        ->not->toContain('Likely N+1 patterns');
});

test('queries tool lists queries for request when request_id is provided against the real database', function () {
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'request',
        'uuid' => 'req-integration',
        'batch_id' => 'batch-integration',
        'content' => ['method' => 'GET', 'uri' => '/integration', 'response_status' => 200],
    ]);
    foreach (range(1, 6) as $i) {
        TelescopeTestHelpers::createTelescopeEntry([
            'type' => 'query',
            'uuid' => "q-int-{$i}",
            'batch_id' => 'batch-integration',
            'content' => [
                'sql' => "select * from users where id = {$i}",
                'hash' => md5('select * from users where id = ?'),
                'time' => '1.00',
                'file' => '/app/User.php',
                'line' => 10,
            ],
        ]);
    }

    $response = (new QueriesTool())->handle(new Request(['request_id' => 'req-integration', 'repeated' => true]), app(EntriesRepository::class));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Likely N+1 patterns')
        ->toContain('6 runs, 6.00 ms total')
        ->toContain('select * from users where id = 1');
});
