<?php

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryResult;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Mcp\Tools\Traits\TimeRangeSupport;

class TimeRangeSupportHarness
{
    use TimeRangeSupport;

    public function range(Request $request): array
    {
        return $this->timeRange($request);
    }

    public function read(EntriesRepository $repository, string $type, Request $request, int $limit, ?callable $filter, ?\Carbon\Carbon $since, ?\Carbon\Carbon $until, int $window = 100): array
    {
        return $this->readEntriesInTimeRange($repository, $type, $request, $limit, $filter, $since, $until, $window);
    }

    public function note(array $read, int $limit, string $noun): string
    {
        return $this->timeRangeNote($read, $limit, $noun);
    }

    public function refuse(Request $request, string $parameter): ?Response
    {
        return $this->refuseTimeRangeWith($request, $parameter);
    }
}

function timeRangeEntry(string $id, int $sequence, \Carbon\Carbon $createdAt): EntryResult
{
    return new EntryResult($id, $sequence, 'batch-1', 'exception', null, ['class' => 'RuntimeException'], $createdAt, []);
}

test('time boundaries accept absolute and relative dates', function () {
    $harness = new TimeRangeSupportHarness();

    [$since, $until] = $harness->range(new Request([
        'since' => '2026-02-24 15:00:00',
        'until' => '-24 hours',
    ]));

    expect($since->toDateTimeString())->toBe('2026-02-24 15:00:00');
    expect($until->lessThanOrEqualTo(now()))->toBeTrue();
});

test('time boundaries reject values Carbon cannot parse', function () {
    $harness = new TimeRangeSupportHarness();

    $harness->range(new Request(['since' => 'not a date']));
})->throws(InvalidArgumentException::class, "Invalid time value 'not a date'");

test('since must not be after until', function () {
    $harness = new TimeRangeSupportHarness();

    $harness->range(new Request(['since' => '-1 hour', 'until' => '-2 hours']));
})->throws(InvalidArgumentException::class, 'since must be earlier than or equal to until');

test('a bounded read keeps only entries inside the window and stops at since', function () {
    $now = now();
    $entries = collect([
        timeRangeEntry('e-3', 3, $now->copy()->subMinutes(5)),
        timeRangeEntry('e-2', 2, $now->copy()->subMinutes(90)),
        timeRangeEntry('e-1', 1, $now->copy()->subMinutes(120)),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::EXCEPTION, Mockery::type(EntryQueryOptions::class))
        ->once()
        ->andReturnUsing(fn(string $type, EntryQueryOptions $options) => $entries->take($options->limit));

    $harness = new TimeRangeSupportHarness();
    $read = $harness->read(
        $repository,
        EntryType::EXCEPTION,
        new Request(['since' => '-60 minutes']),
        50,
        null,
        $now->copy()->subHour(),
        null
    );

    expect(array_column($read['matches'], 'id'))->toBe(['e-3']);
    expect($read['exhausted'])->toBeTrue();
    expect($read['pages'])->toBe(1);
});

test('a bounded read walks further pages when the newest entries are past until', function () {
    $now = now();
    $pageOne = collect([
        timeRangeEntry('new-2', 4, $now->copy()->subMinute()),
        timeRangeEntry('new-1', 3, $now->copy()->subMinutes(2)),
    ]);
    $pageTwo = collect([
        timeRangeEntry('wanted', 2, $now->copy()->subMinutes(90)),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::EXCEPTION, Mockery::on(fn(EntryQueryOptions $options) => $options->limit === 2))
        ->andReturnUsing(fn(string $type, EntryQueryOptions $options) => $options->beforeSequence === null
            ? $pageOne
            : $pageTwo);

    $harness = new TimeRangeSupportHarness();
    $read = $harness->read(
        $repository,
        EntryType::EXCEPTION,
        new Request(),
        50,
        null,
        $now->copy()->subHours(2),
        $now->copy()->subHours(),
        2
    );

    expect(array_column($read['matches'], 'id'))->toBe(['wanted']);
    expect($read['pages'])->toBe(2);
    expect($read['read'])->toBe(3);
});

test('a bounded read applies the tool filter as well as the dates', function () {
    $now = now();
    $entries = collect([
        timeRangeEntry('e-2', 2, $now->copy()->subMinutes(5)),
        timeRangeEntry('e-1', 1, $now->copy()->subMinutes(10)),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andReturn($entries);

    $harness = new TimeRangeSupportHarness();
    $read = $harness->read(
        $repository,
        EntryType::EXCEPTION,
        new Request(),
        50,
        fn($entry) => $entry->id === 'e-1',
        $now->copy()->subHour(),
        null
    );

    expect(array_column($read['matches'], 'id'))->toBe(['e-1']);
});

test('time ranges are refused on single entry lookups', function () {
    $harness = new TimeRangeSupportHarness();

    $refused = $harness->refuse(new Request(['since' => '-1 hour']), 'id');

    expect($refused)->toBeInstanceOf(Response::class);
    expect($refused->isError())->toBeTrue();
    expect($harness->refuse(new Request(), 'id'))->toBeNull();
});

test('the carry-on note reports the cursor when the window was not exhausted', function () {
    $harness = new TimeRangeSupportHarness();
    $note = $harness->note([
        'matches' => [timeRangeEntry('e-1', 7, now())],
        'read' => 100,
        'pages' => 1,
        'last' => timeRangeEntry('e-1', 7, now()),
        'exhausted' => false,
    ], 50, 'exceptions');

    expect($note)->toContain('Searched 100 exceptions across 1 page(s)');
    expect($note)->toContain('Pass before: 7 to search further back');
});
