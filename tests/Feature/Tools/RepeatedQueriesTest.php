<?php

use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Telescope\Contracts\EntriesRepository;
use LucianoTonet\TelescopeMcp\Mcp\Tools\QueriesTool;

function n1DbRow(string $uuid, string $sql, float $duration, string $file, int $line): object
{
    return (object) [
        'uuid' => $uuid,
        'batch_id' => 'batch-42',
        'type' => 'query',
        'content' => json_encode(['sql' => $sql, 'duration' => $duration, 'file' => $file, 'line' => $line]),
        'created_at' => '2026-12-18 11:00:00',
    ];
}

function mockN1Database(): void
{
    DB::shouldReceive('connection')->andReturnSelf();
    DB::shouldReceive('table')->with('telescope_entries')->andReturnSelf();
    DB::shouldReceive('where')->with('uuid', 'req-n1')->once()->andReturnSelf();
    DB::shouldReceive('first')->once()->andReturn((object) ['batch_id' => 'batch-42']);
    DB::shouldReceive('where')->with('batch_id', 'batch-42')->once()->andReturnSelf();
    DB::shouldReceive('where')->with('type', 'query')->once()->andReturnSelf();
    DB::shouldReceive('orderBy')->with('sequence', 'asc')->once()->andReturnSelf();
    DB::shouldReceive('limit')->with(50)->once()->andReturnSelf();
}

test('a shape running 5+ times inside one request is flagged as a likely N+1', function () {
    mockN1Database();

    $rows = collect();
    foreach (range(1, 41) as $i) {
        $rows->push(n1DbRow("q-{$i}", 'select * from users where id = ?', 1.0, '/app/User.php', 10));
    }
    $rows->push(n1DbRow('q-42', "select * from posts where user_id = '77'", 2.0, '/app/Post.php', 20));

    DB::shouldReceive('get')->once()->andReturn($rows);

    $response = (new QueriesTool())->handle(new Request(['request_id' => 'req-n1', 'repeated' => true]), Mockery::mock(EntriesRepository::class));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Likely N+1 patterns (same SQL shape 5+ times in this request):')
        ->toContain('SELECT * FROM USERS WHERE ID = ?')
        ->toContain('41 runs, 41.00 ms total')
        ->toContain('first at /app/User.php:10')
        ->toContain('"repeated"');
});

test('shapes below the threshold are not reported', function () {
    mockN1Database();

    $rows = collect([
        n1DbRow('q-1', 'select * from users where id = ?', 1.0, '/app/User.php', 10),
        n1DbRow('q-2', 'select * from users where id = ?', 1.0, '/app/User.php', 10),
    ]);

    DB::shouldReceive('get')->once()->andReturn($rows);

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
    expect($response->content()->toArray()['text'] ?? '')->toContain('repeated requires request_id or path');
});

test('queries for a request without repeated stays unchanged', function () {
    mockN1Database();

    $rows = collect([
        n1DbRow('q-1', 'select * from users where id = ?', 1.0, '/app/User.php', 10),
    ]);

    DB::shouldReceive('get')->once()->andReturn($rows);

    $response = (new QueriesTool())->handle(new Request(['request_id' => 'req-n1']), Mockery::mock(EntriesRepository::class));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Queries for Request: req-n1')
        ->not->toContain('Likely N+1 patterns');
});
