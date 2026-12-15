<?php

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryResult;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Mcp\Tools\ModelsTool;

test('models tool lists no model operations when repository returns empty', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::MODEL, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn([]);

    $tool = new ModelsTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response)->toBeInstanceOf(Response::class);
    expect($response->content()->toArray()['text'] ?? '')->toContain('No model operations found');
});

test('models tool lists model operations when repository returns entries', function () {
    $entry = new EntryResult(
        'model-1',
        null,
        'batch-1',
        'model',
        null,
        [
            'action' => 'created',
            'model' => 'App\Models\User',
            'model_id' => '1',
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::MODEL, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new ModelsTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Model Operations');
    expect($response->content()->toArray()['text'] ?? '')->toContain('App\Models\User');
});

test('models tool returns details when id is provided', function () {
    $entry = new EntryResult(
        'model-123',
        null,
        'batch-123',
        'model',
        null,
        [
            'action' => 'updated',
            'model' => 'App\Models\Post',
            'model_id' => '42',
            'attributes' => ['title' => 'New Title'],
            'changes' => ['title' => ['old' => 'Old Title', 'new' => 'New Title']],
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('model-123')->once()->andReturn($entry);

    // Mock do DB para getBatchSummary
    \Illuminate\Support\Facades\DB::shouldReceive('connection')
        ->andReturnSelf();
    \Illuminate\Support\Facades\DB::shouldReceive('table')
        ->with('telescope_entries')
        ->andReturnSelf();
    \Illuminate\Support\Facades\DB::shouldReceive('where')
        ->andReturnSelf();
    \Illuminate\Support\Facades\DB::shouldReceive('select')
        ->andReturnSelf();
    \Illuminate\Support\Facades\DB::shouldReceive('groupBy')
        ->andReturnSelf();
    \Illuminate\Support\Facades\DB::shouldReceive('get')
        ->andReturn(collect([]));
    \Illuminate\Support\Facades\DB::shouldReceive('raw')
        ->andReturn('count(*) as count');

    $tool = new ModelsTool();
    $response = $tool->handle(new Request(['id' => 'model-123', 'include_related' => false]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Model Operation Details');
    expect($response->content()->toArray()['text'] ?? '')->toContain('App\Models\Post');
});

test('models tool returns error when id not found', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')
        ->with('non-existent')
        ->once()
        ->andThrow(new \Exception('Not found'));

    $tool = new ModelsTool();
    $response = $tool->handle(new Request(['id' => 'non-existent']), $repository);

    expect($response->isError())->toBeTrue();
});

test('models tool filters by action', function () {
    $entry = new EntryResult(
        'model-1',
        null,
        'batch-1',
        'model',
        null,
        [
            'action' => 'deleted',
            'model' => 'App\Models\Comment',
            'model_id' => '5',
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::MODEL, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new ModelsTool();
    $response = $tool->handle(new Request(['action' => 'deleted']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('deleted');
});

test('models tool lists models for request when request_id is provided', function () {
    $repository = Mockery::mock(EntriesRepository::class);

    // Mock DB for getBatchIdForEntry
    \Illuminate\Support\Facades\DB::shouldReceive('connection')
        ->andReturnSelf();
    \Illuminate\Support\Facades\DB::shouldReceive('table')
        ->with('telescope_entries')
        ->andReturnSelf();

    // First call: getBatchIdForEntry
    \Illuminate\Support\Facades\DB::shouldReceive('where')
        ->with('uuid', 'req-123')
        ->once()
        ->andReturnSelf();
    \Illuminate\Support\Facades\DB::shouldReceive('first')
        ->once()
        ->andReturn((object) ['batch_id' => 'batch-123']);

    // Second call: getEntriesByBatchId
    \Illuminate\Support\Facades\DB::shouldReceive('where')
        ->with('batch_id', 'batch-123')
        ->once()
        ->andReturnSelf();
    \Illuminate\Support\Facades\DB::shouldReceive('where')
        ->with('type', 'model')
        ->once()
        ->andReturnSelf();
    \Illuminate\Support\Facades\DB::shouldReceive('orderBy')
        ->with('sequence', 'asc')
        ->once()
        ->andReturnSelf();
    \Illuminate\Support\Facades\DB::shouldReceive('limit')
        ->with(50)
        ->once()
        ->andReturnSelf();
    \Illuminate\Support\Facades\DB::shouldReceive('get')
        ->once()
        ->andReturn(collect([]));

    $tool = new ModelsTool();
    $response = $tool->handle(new Request(['request_id' => 'req-123']), $repository);

    expect($response)->toBeInstanceOf(Response::class);
    expect($response->content()->toArray()['text'] ?? '')->toContain('No model operations found for request');
});

test('models tool reads operations recorded before the given sequence', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::MODEL, Mockery::on(fn(EntryQueryOptions $options) => $options->beforeSequence === 50))
        ->once()
        ->andReturn(collect([
            new EntryResult('model-49', 49, 'batch-49', 'model', null, ['action' => 'created', 'model' => 'App\Models\Old'], now(), []),
        ]));

    $tool = new ModelsTool();
    $response = $tool->handle(new Request(['before' => 50]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('App\Models\Old');
});

test('models tool gives the sequence to carry on from when a filter reads 100 operations', function () {
    $entries = collect(range(100, 1))->map(fn(int $i) => new EntryResult("model-{$i}", $i, "batch-{$i}", 'model', null, ['action' => 'created', 'model' => 'App\Models\User'], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::MODEL, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new ModelsTool();
    $response = $tool->handle(new Request(['action' => 'deleted']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Searched 100 model operations')->toContain('Pass before: 1 to search further back');
});

test('models tool model filter matches the full class, short name, or the class:key string Telescope records', function () {
    $comment = new EntryResult('model-1', 1, 'batch-1', 'model', null, ['action' => 'created', 'model' => 'App\Models\Comment:5'], now(), []);
    $user = new EntryResult('model-2', 2, 'batch-2', 'model', null, ['action' => 'created', 'model' => 'App\Models\User:9'], now(), []);
    $pivot = new EntryResult('model-3', 3, 'batch-3', 'model', null, ['action' => 'created', 'model' => 'App\Models\RoleUser:1_2'], now(), []);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::MODEL, Mockery::type(EntryQueryOptions::class))
        ->times(4)
        ->andReturn(collect([$comment, $user, $pivot]));

    $tool = new ModelsTool();

    $byShortName = $tool->handle(new Request(['model' => 'Comment']), $repository)->content()->toArray()['text'] ?? '';
    expect($byShortName)->toContain('model-1')->not->toContain('model-2');

    $byFullName = $tool->handle(new Request(['model' => 'app\models\comment']), $repository)->content()->toArray()['text'] ?? '';
    expect($byFullName)->toContain('model-1');

    $byClassWithKey = $tool->handle(new Request(['model' => 'App\Models\User:9']), $repository)->content()->toArray()['text'] ?? '';
    expect($byClassWithKey)->toContain('model-2');

    $byShortPivot = $tool->handle(new Request(['model' => 'RoleUser']), $repository)->content()->toArray()['text'] ?? '';
    expect($byShortPivot)->toContain('model-3');
});

test('models tool refuses before with request_id rather than ignoring it', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldNotReceive('get');

    $tool = new ModelsTool();
    $response = $tool->handle(new Request(['request_id' => 'batch-1', 'before' => 50]), $repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain("before can't be combined with request_id");
});
