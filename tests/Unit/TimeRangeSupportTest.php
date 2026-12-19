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

    public function read(EntriesRepository $repository, string $type, Request $request, int $limit, ?callable $filter, ?\Carbon\Carbon $since, ?\Carbon\Carbon $until, int $window = 100, ?string $tag = null): array
    {
        return $this->readEntriesInTimeRange($repository, $type, $request, $limit, $filter, $since, $until, $window, $tag);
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

test('explicit timezone offsets are converted to the application timezone', function () {
    config(['app.timezone' => 'UTC']);
    $harness = new TimeRangeSupportHarness();

    [$since, $until] = $harness->range(new Request([
        'since' => '2026-12-18T15:00:00-03:00',
        'until' => '2026-12-18T15:59:59-03:00',
    ]));

    // 15:00 in -03:00 is 18:00 UTC; the stored created_at is app timezone.
    expect($since->format('Y-m-d H:i:s'))->toBe('2026-12-18 18:00:00');
    expect($until->format('Y-m-d H:i:s'))->toBe('2026-12-18 18:59:59');
    expect($since->getTimezone()->getName())->toBe('UTC');
});

test('timezone offsets convert to a non-UTC application timezone', function () {
    config(['app.timezone' => 'America/Sao_Paulo']);
    $harness = new TimeRangeSupportHarness();

    [$since] = $harness->range(new Request(['since' => '2026-12-18T18:00:00Z']));

    expect($since->format('Y-m-d H:i:s'))->toBe('2026-12-18 15:00:00');
    expect($since->getTimezone()->getName())->toBe('America/Sao_Paulo');
});

test('naive date strings are parsed in the app timezone even when PHP default differs', function () {
    config(['app.timezone' => 'America/Sao_Paulo']);
    $harness = new TimeRangeSupportHarness();

    // PHP's default timezone is still UTC in the test process; the naive
    // string must be read as Sao Paulo wall-clock time, not shifted from UTC.
    [$since] = $harness->range(new Request(['since' => '2026-12-18 15:00:00']));

    expect($since->format('Y-m-d H:i:s'))->toBe('2026-12-18 15:00:00');
    expect($since->getTimezone()->getName())->toBe('America/Sao_Paulo');
});

test('time boundaries reject values Carbon cannot parse', function () {
    $harness = new TimeRangeSupportHarness();

    $harness->range(new Request(['since' => 'not a date']));
})->throws(InvalidArgumentException::class, "Invalid time value 'not a date'");

test('since must not be after until', function () {
    $harness = new TimeRangeSupportHarness();

    $harness->range(new Request(['since' => '-1 hour', 'until' => '-2 hours']));
})->throws(InvalidArgumentException::class, 'since must be earlier than or equal to until');

test('a bounded read keeps only entries inside the window', function () {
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
    expect($read['read'])->toBe(3);
});

test('a bounded read stops when a whole page is older than since', function () {
    $now = now();
    $entries = collect([
        timeRangeEntry('e-2', 2, $now->copy()->subMinutes(90)),
        timeRangeEntry('e-1', 1, $now->copy()->subMinutes(120)),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andReturn($entries);

    $harness = new TimeRangeSupportHarness();
    $read = $harness->read(
        $repository,
        EntryType::EXCEPTION,
        new Request(),
        50,
        null,
        $now->copy()->subHour(),
        null,
        2
    );

    expect($read['matches'])->toBe([]);
    expect($read['exhausted'])->toBeTrue();
});

test('a bounded read continues past one older entry, which sequence order does not forbid', function () {
    $now = now();
    $pageOne = collect([
        timeRangeEntry('stored-late', 3, $now->copy()->subMinutes(120)),
        timeRangeEntry('in-window', 2, $now->copy()->subMinutes(30)),
    ]);
    $pageTwo = collect([
        timeRangeEntry('in-window-2', 1, $now->copy()->subMinutes(45)),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andReturnUsing(fn(string $type, EntryQueryOptions $options) => $options->beforeSequence === null
        ? $pageOne
        : $pageTwo);

    $harness = new TimeRangeSupportHarness();
    $read = $harness->read(
        $repository,
        EntryType::EXCEPTION,
        new Request(),
        50,
        null,
        $now->copy()->subHour(),
        null,
        2
    );

    expect(array_column($read['matches'], 'id'))->toBe(['in-window', 'in-window-2']);
    expect($read['exhausted'])->toBeTrue();
});

test('a bounded read with a tag filter does not stop at an older tagged page', function () {
    $now = now();
    // Descending sequence, but the first tagged page is entirely older than
    // since (delayed storage can store an older recorded time after a newer
    // one) — a tag filter must not let that page end the scan.
    $pageOne = collect([
        timeRangeEntry('tag-old-2', 4, $now->copy()->subHours(3)),
        timeRangeEntry('tag-old-1', 3, $now->copy()->subHours(2)),
    ]);
    $pageTwo = collect([
        timeRangeEntry('tag-in-window', 2, $now->copy()->subMinutes(30)),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andReturnUsing(fn(string $type, EntryQueryOptions $options) => $options->beforeSequence === null
        ? $pageOne
        : $pageTwo);

    $harness = new TimeRangeSupportHarness();
    $read = $harness->read(
        $repository,
        EntryType::EXCEPTION,
        new Request(),
        50,
        null,
        $now->copy()->subHour(),
        null,
        2,
        'Auth:7'
    );

    expect(array_column($read['matches'], 'id'))->toBe(['tag-in-window']);
    expect($read['exhausted'])->toBeTrue();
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

test('a bounded read does not include the same entry twice across overlapping pages', function () {
    $now = now();
    $entry4 = timeRangeEntry('e-4', 4, $now->copy()->subMinutes(4));
    $entry3 = timeRangeEntry('e-3', 3, $now->copy()->subMinutes(3));
    $entry2 = timeRangeEntry('e-2', 2, $now->copy()->subMinutes(2));

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andReturnUsing(function (string $type, EntryQueryOptions $options) use ($entry4, $entry3, $entry2) {
        if ($options->beforeSequence === null) {
            return collect([$entry4, $entry3]);
        }
        if ($options->beforeSequence === 3) {
            return collect([$entry3, $entry2]);
        }

        return collect([]);
    });

    $harness = new TimeRangeSupportHarness();
    $read = $harness->read(
        $repository,
        EntryType::EXCEPTION,
        new Request(),
        50,
        null,
        $now->copy()->subHour(),
        null,
        2
    );

    expect(array_column($read['matches'], 'id'))->toBe(['e-4', 'e-3', 'e-2']);
    expect($read['exhausted'])->toBeTrue();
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

test('empty time boundaries are treated as unset by the refusal check', function () {
    $harness = new TimeRangeSupportHarness();

    expect($harness->refuse(new Request(['since' => '', 'until' => '']), 'id'))->toBeNull();
    expect($harness->refuse(new Request(['since' => '-1 hour', 'until' => '']), 'id'))->toBeInstanceOf(Response::class);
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

test('the carry-on note resumes after the last shown match when more matched than the limit', function () {
    $harness = new TimeRangeSupportHarness();
    $note = $harness->note([
        'matches' => [
            timeRangeEntry('e-3', 9, now()->subMinutes(3)),
            timeRangeEntry('e-2', 8, now()->subMinutes(4)),
            timeRangeEntry('e-1', 7, now()->subMinutes(5)),
        ],
        'read' => 100,
        'pages' => 1,
        'last' => timeRangeEntry('e-1', 7, now()->subMinutes(5)),
        'exhausted' => false,
    ], 1, 'exceptions');

    expect($note)->toContain('Showing the first 1 of 3 matching exceptions');
    expect($note)->toContain('Pass before: 9 to search further back');
});

test('the carry-on note gives no cursor once the search reached since', function () {
    $harness = new TimeRangeSupportHarness();
    $note = $harness->note([
        'matches' => [],
        'read' => 100,
        'pages' => 1,
        'last' => timeRangeEntry('e-1', 7, now()->subMinutes(5)),
        'exhausted' => true,
    ], 50, 'exceptions');

    expect($note)->toContain('Searched 100 exceptions across 1 page(s)');
    expect($note)->not->toContain('Pass before');
});

test('a search capped at its page limit still offers the cursor with no matches', function () {
    $now = now();
    $page = collect([
        timeRangeEntry('e-2', 4, $now->copy()->addMinute()),
        timeRangeEntry('e-1', 3, $now->copy()->addMinutes(2)),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andReturn($page);

    $harness = new TimeRangeSupportHarness();
    $read = $harness->read(
        $repository,
        EntryType::EXCEPTION,
        new Request(),
        50,
        null,
        $now->copy()->subHours(2),
        $now->copy()->subHour(),
        2
    );

    expect($read['matches'])->toBe([]);
    expect($read['pages'])->toBe(50);
    expect($read['exhausted'])->toBeFalse();
    expect($harness->note($read, 50, 'exceptions'))->toContain('Pass before: 3 to search further back');
});
