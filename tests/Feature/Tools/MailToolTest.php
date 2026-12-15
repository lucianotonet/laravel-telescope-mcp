<?php

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryResult;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Mcp\Tools\MailTool;

test('mail tool lists no emails when repository returns empty', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::MAIL, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn([]);

    $tool = new MailTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response)->toBeInstanceOf(Response::class);
    expect($response->content()->toArray()['text'] ?? '')->toContain('No emails found');
});

test('mail tool lists emails when repository returns entries', function () {
    $entry = new EntryResult(
        'mail-1',
        null,
        'batch-1',
        'mail',
        null,
        [
            'subject' => 'Test Email',
            'to' => ['user@example.com'],
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::MAIL, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new MailTool();
    $response = $tool->handle(new Request([]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Emails');
    expect($response->content()->toArray()['text'] ?? '')->toContain('Test Email');
});

test('mail tool returns details when id is provided', function () {
    $entry = new EntryResult(
        'mail-123',
        null,
        'batch-123',
        'mail',
        null,
        [
            'subject' => 'Detail Email',
            'to' => [['address' => 'user@example.com', 'name' => 'User']],
            'html' => '<p>HTML content</p>',
            'text' => 'Text content',
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('mail-123')->once()->andReturn($entry);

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

    $tool = new MailTool();
    $response = $tool->handle(new Request(['id' => 'mail-123', 'include_related' => false]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Email Details');
    expect($response->content()->toArray()['text'] ?? '')->toContain('Detail Email');
});

test('mail tool returns error when id not found', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')
        ->with('non-existent')
        ->once()
        ->andThrow(new \Exception('Not found'));

    $tool = new MailTool();
    $response = $tool->handle(new Request(['id' => 'non-existent']), $repository);

    expect($response->isError())->toBeTrue();
});

test('mail tool filters by recipient', function () {
    $entry = new EntryResult(
        'mail-1',
        null,
        'batch-1',
        'mail',
        null,
        [
            'subject' => 'Filtered Email',
            'to' => ['filter@example.com'],
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::MAIL, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new MailTool();
    $response = $tool->handle(new Request(['to' => 'filter@example.com']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Filtered Email');
});

test('mail tool handles include_related parameter', function () {
    $entry = new EntryResult(
        'mail-123',
        null,
        'batch-123',
        'mail',
        null,
        [
            'subject' => 'Related Email',
            'to' => ['user@example.com'],
            'created_at' => now()->toIso8601String(),
        ],
        now(),
        []
    );

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('find')->with('mail-123')->once()->andReturn($entry);

    $tool = new MailTool();
    $response = $tool->handle(new Request(['id' => 'mail-123', 'include_related' => false]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Email Details');
});

test('mail tool reads emails recorded before the given sequence', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::MAIL, Mockery::on(fn(EntryQueryOptions $options) => $options->beforeSequence === 50))
        ->once()
        ->andReturn(collect([
            new EntryResult('mail-49', 49, 'batch-49', 'mail', null, ['subject' => 'Older Email', 'to' => ['u@x.com']], now(), []),
        ]));

    $tool = new MailTool();
    $response = $tool->handle(new Request(['before' => 50]), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Older Email');
});

test('mail tool gives the sequence to carry on from when a filter reads 100 emails', function () {
    $entries = collect(range(100, 1))->map(fn(int $i) => new EntryResult("mail-{$i}", $i, "batch-{$i}", 'mail', null, ['subject' => "Email {$i}", 'to' => ['u@x.com']], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::MAIL, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new MailTool();
    $response = $tool->handle(new Request(['subject' => 'nothing-matches']), $repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('Searched 100 emails')->toContain('Pass before: 1 to search further back');
});

test('mail tool carries on from the 50th match when all 100 emails read match the filter', function () {
    $entries = collect(range(200, 101))->map(fn(int $i) => new EntryResult("mail-{$i}", $i, "batch-{$i}", 'mail', null, ['subject' => "Email {$i}", 'to' => ['u@x.com']], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::MAIL, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new MailTool();
    $text = $tool->handle(new Request(['subject' => 'Email']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('"total": 50')->toContain('Pass before: 151 to search further back');
});

test('mail tool filters by recipient in the address to name map shape Telescope records', function () {
    $entry = new EntryResult('mail-1', 1, 'batch-1', 'mail', null, ['subject' => 'S', 'to' => ['filter@example.com' => 'Jane Doe']], now(), []);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::MAIL, Mockery::type(EntryQueryOptions::class))
        ->twice()
        ->andReturn(collect([$entry]));

    $tool = new MailTool();

    $byAddress = $tool->handle(new Request(['to' => 'filter@example.com']), $repository)->content()->toArray()['text'] ?? '';
    expect($byAddress)->toContain('mail-1');

    $byName = $tool->handle(new Request(['to' => 'Jane']), $repository)->content()->toArray()['text'] ?? '';
    expect($byName)->toContain('mail-1');
});

test('mail tool to filter still finds recipients recorded only in cc or bcc', function () {
    $entry = new EntryResult('mail-1', 1, 'batch-1', 'mail', null, ['subject' => 'S', 'to' => ['main@example.com' => 'Main'], 'cc' => ['cc@example.com' => 'Cc'], 'bcc' => ['bcc@example.com']], now(), []);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::MAIL, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn(collect([$entry]));

    $tool = new MailTool();
    $text = $tool->handle(new Request(['to' => 'cc@example.com']), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('mail-1');
});

test('mail tool treats a non positive limit as 1 so the cursor never skips matches', function () {
    $entries = collect(range(100, 1))->map(fn(int $i) => new EntryResult("mail-{$i}", $i, "batch-{$i}", 'mail', null, ['subject' => "Email {$i}", 'to' => ['u@x.com']], now(), []));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::MAIL, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturn($entries);

    $tool = new MailTool();
    $text = $tool->handle(new Request(['subject' => 'Email', 'limit' => 0]), $repository)->content()->toArray()['text'] ?? '';

    expect($text)->toContain('mail-100')->not->toContain('mail-99')->toContain('Pass before: 100 to search further back');
});
