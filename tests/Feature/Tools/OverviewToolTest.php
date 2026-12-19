<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryResult;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use LucianoTonet\TelescopeMcp\Mcp\Tools\OverviewTool;
use Tests\Helpers\TelescopeTestHelpers;

beforeEach(function () {
    // The overview reads real repository data, so the Telescope tables and the
    // real EntriesRepository binding are required.
    $this->artisan('migrate', [
        '--path' => 'vendor/laravel/telescope/database/migrations',
        '--realpath' => true,
        '--force' => true,
    ]);

    $this->repository = app(EntriesRepository::class);
});

function overviewJson(string $text): array
{
    return json_decode(trim(substr($text, (int) strpos($text, '--- JSON Data ---') + strlen('--- JSON Data ---'))), true);
}

test('overview returns exact counts, top exceptions and the slowest request in one call', function () {
    $slowBatch = 'batch-slow';
    $slowId = TelescopeTestHelpers::createRequestEntry($slowBatch, ['uri' => '/api/reprice', 'method' => 'POST', 'response_status' => 200, 'duration' => 1500]);
    TelescopeTestHelpers::createRequestEntry('batch-fast', ['uri' => '/ok', 'method' => 'GET', 'response_status' => 200, 'duration' => 12]);
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'exception', 'batch_id' => $slowBatch, 'content' => ['class' => \RuntimeException::class, 'message' => 'boom']]);
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'exception', 'batch_id' => $slowBatch, 'content' => ['class' => \RuntimeException::class, 'message' => 'boom again']]);
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'exception', 'batch_id' => 'batch-fast', 'content' => ['class' => \TypeError::class, 'message' => 'types']]);
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'job', 'batch_id' => 'batch-jobs', 'content' => ['status' => 'failed', 'name' => 'ExportJob']]);
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'job', 'batch_id' => 'batch-jobs', 'content' => ['status' => 'processed', 'name' => 'PingJob']]);
    // Failed status is updated on the original enqueue entry: this job was
    // queued 3 days ago and stays attributed to that time, outside the window.
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'job',
        'batch_id' => 'batch-old-job',
        'content' => ['status' => 'failed', 'name' => 'OldFailedJob'],
        'created_at' => now()->subDays(3)->format('Y-m-d H:i:s'),
    ]);
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'query',
        'batch_id' => $slowBatch,
        'content' => ['sql' => 'select * from users where id = ?', 'duration' => 5],
        'created_at' => now()->subDays(3)->format('Y-m-d H:i:s'),
    ]);

    $response = (new OverviewTool())->handle(new Request(['since' => '-24 hours']), $this->repository);
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Telescope Overview:')
        ->toContain('Counts (exact SQL):')
        ->toContain('Counts are exact SQL rows; index-visible entries (should_display_on_index = true) match Telescope listings')
        ->toContain('exception: 3')
        ->toContain('request: 2')
        ->toContain('Top exception classes (3 index-visible in window):')
        ->toContain('RuntimeException: 2 (66.7%)')
        ->toContain('TypeError: 1 (33.3%)')
        ->toContain('Slowest request: POST /api/reprice — 1,500.00 ms')
        ->toContain('Failed jobs (queued in window): 1')
        ->toContain('queries --request_id');

    $json = overviewJson($text);
    expect($json['counts']['exception'])->toBe(3);
    expect($json['counts_index_visible']['exception'])->toBe(3);
    expect($json['counts']['request'])->toBe(2);
    expect($json['counts']['job'])->toBe(2);
    expect($json['counts']['query'] ?? null)->toBeNull(); // the query row is 3 days back, outside the window
    expect($json['exceptions_index_visible_total'])->toBe(3);
    expect($json['slowest_request']['id'])->toBe($slowId);
    expect($json['slowest_request']['duration'])->toBe(1500);
    expect($json['failed_jobs'])->toBe(1);
    expect($json['derived_from']['exceptions_scanned'])->toBe(3);
    expect($json['derived_from']['exceptions_complete'])->toBeTrue();
});

test('percentages stay relative to every scanned exception when the top list is cut', function () {
    // 10 classes with distinct counts; only the top 5 are shown. If the
    // percentage were relative to the shown five, A would read 33.3%.
    foreach (['A' => 10, 'B' => 8, 'C' => 6, 'D' => 4, 'E' => 2, 'F' => 1, 'G' => 1, 'H' => 1, 'I' => 1, 'J' => 1] as $class => $times) {
        foreach (range(1, $times) as $i) {
            TelescopeTestHelpers::createTelescopeEntry(['type' => 'exception', 'content' => ['class' => "App\\Exceptions\\{$class}Exception"]]);
        }
    }

    $response = (new OverviewTool())->handle(new Request(['since' => '-24 hours']), $this->repository);
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Top exception classes (35 index-visible in window):')
        ->toContain('AException: 10 (28.6%)')
        ->toContain('BException: 8 (22.9%)')
        ->not->toContain('(33.3%)')
        ->not->toContain('FException');
});

test('the derived numbers say they are partial when the scan hits the page cap', function () {
    $page = collect(range(1, 100))->map(fn(int $i) => new EntryResult(
        "req-{$i}",
        10000 - $i,
        'batch-1',
        'request',
        null,
        ['method' => 'GET', 'uri' => "/uri-{$i}", 'response_status' => 200, 'duration' => $i],
        now(),
        []
    ));

    $repository = Mockery::mock(EntriesRepository::class);
    // Exceptions scan: empty (exhausted). Jobs scan: empty (exhausted).
    // Requests scan: full pages until the safety cap stops it.
    $repository->shouldReceive('get')->with(EntryType::EXCEPTION, Mockery::type(EntryQueryOptions::class))->andReturn(collect([]));
    $repository->shouldReceive('get')->with(EntryType::JOB, Mockery::type(EntryQueryOptions::class))->andReturn(collect([]));
    $repository->shouldReceive('get')->with(EntryType::REQUEST, Mockery::type(EntryQueryOptions::class))->andReturn($page);

    $response = (new OverviewTool())->handle(new Request(['since' => '-24 hours']), $repository);
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Note: the derived numbers above are partial')
        ->toContain('requests: 5000 entries scanned')
        ->toContain('The scan reads up to 5000 newest entries per type regardless of the window')
        ->toContain('use the dedicated exceptions, requests or jobs tool')
        ->not->toContain('Narrow the window with since/until')
        ->not->toContain('0/5000/0');

    $json = overviewJson($text);
    expect($json['derived_from']['requests_scanned'])->toBe(5000);
    expect($json['derived_from']['requests_verified'])->toBeTrue();
    expect($json['derived_from']['requests_complete'])->toBeFalse();
    expect($json['derived_from']['exceptions_complete'])->toBeTrue();
});

test('overview accepts until without since', function () {
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'request',
        'content' => ['uri' => '/inside', 'method' => 'GET', 'response_status' => 200, 'duration' => 5],
        'created_at' => now()->subHours(3)->format('Y-m-d H:i:s'),
    ]);
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'request',
        'content' => ['uri' => '/outside', 'method' => 'GET', 'response_status' => 200, 'duration' => 9],
        'created_at' => now()->subMinutes(10)->format('Y-m-d H:i:s'),
    ]);

    $response = (new OverviewTool())->handle(new Request(['until' => '-1 hour']), $this->repository);
    $text = $response->content()->toArray()['text'] ?? '';

    // until alone makes the window [until - 24h, until]: the 3-hour-old
    // request is inside, the 10-minute-old one is after the window.
    expect($text)->toContain('request: 1')
        ->toContain('/inside');
});

test('overview follows the app timezone even when PHP default timezone differs', function () {
    config(['app.timezone' => 'America/Sao_Paulo']);
    date_default_timezone_set('UTC');

    // Stored in America/Sao_Paulo wall-clock time, just like Telescope does.
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'request',
        'batch_id' => 'batch-tz',
        'content' => ['uri' => '/tz', 'method' => 'GET', 'response_status' => 200, 'duration' => 3],
        'created_at' => now('America/Sao_Paulo')->subMinutes(5)->format('Y-m-d H:i:s'),
    ]);

    $response = (new OverviewTool())->handle(new Request(), $this->repository);
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('request: 1');

    config(['app.timezone' => 'UTC']);
});

test('overview rejects a future since without until', function () {
    $response = (new OverviewTool())->handle(new Request(['since' => '2030-01-01']), $this->repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain('since must be earlier than or equal to until');
});

test('overview reports an empty window honestly', function () {
    $response = (new OverviewTool())->handle(new Request(['since' => '2030-01-01', 'until' => '2030-01-02']), $this->repository);

    expect($response->content()->toArray()['text'] ?? '')->toContain('No entries in the window.');
});

test('overview rejects a before cursor', function () {
    $response = (new OverviewTool())->handle(new Request(['before' => 5]), $this->repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')
        ->toContain("before can't be combined with overview");
});

test('overview rejects a reversed window', function () {
    $response = (new OverviewTool())->handle(new Request(['since' => '-1 hour', 'until' => '-2 hours']), $this->repository);

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain('since must be earlier than or equal to until');
});

test('overview rejects bounds inside a DST fallback hour and allows spanning it', function () {
    config(['app.timezone' => 'America/New_York']);

    $inverted = (new OverviewTool())->handle(new Request([
        'since' => '2026-11-01T01:45:00-04:00',
        'until' => '2026-11-01T01:15:00-05:00',
    ]), $this->repository);

    expect($inverted->isError())->toBeTrue();
    expect($inverted->content()->toArray()['text'] ?? '')->toContain('daylight-saving fallback hour');

    $untilInFallback = (new OverviewTool())->handle(new Request([
        'since' => '2026-11-01T00:30:00-04:00',
        'until' => '2026-11-01T01:30:00-04:00',
    ]), $this->repository);

    expect($untilInFallback->isError())->toBeTrue();
    expect($untilInFallback->content()->toArray()['text'] ?? '')->toContain('daylight-saving fallback hour');

    $spanned = (new OverviewTool())->handle(new Request([
        'since' => '2026-11-01T00:30:00-04:00',
        'until' => '2026-11-01T02:30:00-05:00',
    ]), $this->repository);

    expect($spanned->isError())->toBeFalse();

    $fractionalBeforeFallback = (new OverviewTool())->handle(new Request([
        'since' => '2026-11-01T00:59:59.500000-04:00',
        'until' => '2026-11-01T02:30:00-05:00',
    ]), $this->repository);

    expect($fractionalBeforeFallback->isError())->toBeFalse();

    config(['app.timezone' => 'UTC']);
});

test('overview counts only entries kept on Telescope index', function () {
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'content' => ['class' => \RuntimeException::class, 'message' => 'visible'],
        'created_at' => '2026-12-18 11:10:00',
    ]);
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'content' => ['class' => \RuntimeException::class, 'message' => 'hidden'],
        'created_at' => '2026-12-18 11:20:00',
        'should_display_on_index' => false,
    ]);

    $response = (new OverviewTool())->handle(new Request([
        'since' => '2026-12-18 11:00:00',
        'until' => '2026-12-18 12:00:00',
    ]), $this->repository);
    $text = $response->content()->toArray()['text'] ?? '';
    $json = overviewJson($text);

    expect($text)->toContain('- exception: 2 (1 index-visible)')
        ->toContain('should_display_on_index')
        ->toContain('Top exception classes (1 index-visible in window):');
    expect($json['counts']['exception'])->toBe(2);
    expect($json['counts_index_visible']['exception'])->toBe(1);
    expect($json['exceptions_index_visible_total'])->toBe(1);
});

test('overview preserves fractional bounds in window, JSON and follow-up commands', function () {
    $response = (new OverviewTool())->handle(new Request([
        'since' => '2026-02-24 10:00:00.500000',
        'until' => '2026-02-24 12:00:00.250000',
    ]), $this->repository);
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Window: 2026-02-24 10:00:00.500000 → 2026-02-24 12:00:00.250000')
        ->toContain("exceptions --mode summary --since '2026-02-24 10:00:00.500000' --until '2026-02-24 12:00:00.250000'")
        ->toContain("logs --since '2026-02-24 10:00:00.500000' --until '2026-02-24 12:00:00.250000'");

    $json = overviewJson($text);
    expect($json['window'])->toBe([
        'since' => '2026-02-24 10:00:00.500000',
        'until' => '2026-02-24 12:00:00.250000',
    ]);
});

test('overview caps the window span', function () {
    $tooWide = (new OverviewTool())->handle(new Request([
        'since' => '2025-01-01 00:00:00',
        'until' => '2026-01-03 00:00:00', // 367 days
    ]), $this->repository);

    expect($tooWide->isError())->toBeTrue();
    expect($tooWide->content()->toArray()['text'] ?? '')
        ->toContain('window too large for overview (max 366 days)');

    $atLimit = (new OverviewTool())->handle(new Request([
        'since' => '2025-01-01 00:00:00',
        'until' => '2026-01-02 00:00:00', // 366 days
    ]), $this->repository);

    expect($atLimit->isError())->toBeFalse();
});

test('overview does not mark scans complete when the repository drops invalid rows from a full page', function () {
    $insert = function (string $content, string $at): void {
        DB::table('telescope_entries')->insert([
            'uuid' => (string) Str::uuid(),
            'batch_id' => (string) Str::uuid(),
            'family_hash' => null,
            'should_display_on_index' => true,
            'type' => 'exception',
            'content' => $content,
            'created_at' => $at,
        ]);
    };

    $insert(json_encode(['class' => \RuntimeException::class, 'message' => 'oldest']), '2026-12-18 11:00:00');
    // A full 100-row page whose oldest row has non-array content: the real
    // repository rejects it, returning 99 entries while another page exists.
    $insert('"not-an-array"', '2026-12-18 11:00:01');
    for ($i = 0; $i < 99; $i++) {
        $insert(json_encode(['class' => \RuntimeException::class, 'message' => "recent {$i}"]), '2026-12-18 11:10:00');
    }

    $response = (new OverviewTool())->handle(new Request([
        'since' => '2026-12-18 11:00:00',
        'until' => '2026-12-18 12:00:00',
    ]), $this->repository);
    $text = $response->content()->toArray()['text'] ?? '';
    $json = overviewJson($text);

    expect($json['derived_from']['exceptions_scanned'])->toBe(100)
        ->and($json['derived_from']['exceptions_in_window'])->toBe(100)
        ->and($json['derived_from']['exceptions_complete'])->toBeFalse()
        ->and($json['top_exceptions']['RuntimeException'])->toBe(100)
        ->and($json['counts']['exception'])->toBe(101)
        ->and($json['counts_index_visible']['exception'])->toBe(101);
    expect($text)->toContain('exceptions: 100 of 101 in-window entries covered');
});

test('overview counts and scans the same sequence snapshot', function () {
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'content' => ['class' => \RuntimeException::class, 'message' => 'before snapshot'],
        'created_at' => '2026-12-18 11:00:00',
    ]);
    $snapshot = (int) DB::table('telescope_entries')->max('sequence');

    // Arrives after the snapshot: must enter neither the SQL count nor the scans.
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'content' => ['class' => \LogicException::class, 'message' => 'after snapshot'],
        'created_at' => '2026-12-18 11:00:01',
    ]);

    $tool = new class ($snapshot) extends OverviewTool {
        public function __construct(private int $snapshot) {}

        protected function snapshotSequence(): ?int
        {
            return $this->snapshot;
        }
    };

    $response = $tool->handle(new Request([
        'since' => '2026-12-18 11:00:00',
        'until' => '2026-12-18 12:00:00',
    ]), $this->repository);
    $text = $response->content()->toArray()['text'] ?? '';
    $json = overviewJson($text);

    expect($json['counts']['exception'])->toBe(1)
        ->and($json['counts_index_visible']['exception'])->toBe(1)
        ->and($json['top_exceptions'])->toBe(['RuntimeException' => 1])
        ->and($json['derived_from']['exceptions_in_window'])->toBe(1)
        ->and($json['derived_from']['exceptions_complete'])->toBeTrue()
        ->and($text)->not->toContain('LogicException');
});

test('overview marks a scan unverified when the raw-page probe fails', function () {
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'content' => ['class' => \RuntimeException::class, 'message' => 'one'],
        'created_at' => '2026-12-18 11:00:00',
    ]);
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'content' => ['class' => \RuntimeException::class, 'message' => 'two'],
        'created_at' => '2026-12-18 11:01:00',
    ]);

    $entry = new EntryResult(
        'probe-1',
        999,
        'batch-probe',
        EntryType::EXCEPTION,
        null,
        ['class' => \RuntimeException::class, 'message' => 'visible'],
        \Carbon\Carbon::parse('2026-12-18 11:00:30'),
        []
    );

    $repository = Mockery::mock(\Laravel\Telescope\Storage\DatabaseEntriesRepository::class);
    $repository->shouldReceive('get')->andReturnUsing(fn(string $type) => $type === EntryType::EXCEPTION ? collect([$entry]) : collect([]));

    $tool = new class extends OverviewTool {
        protected function rawPageInfo(EntriesRepository $repository, string $type, int $window, ?int $before, ?string $tag): ?array
        {
            return null;
        }
    };

    $response = $tool->handle(new Request([
        'since' => '2026-12-18 11:00:00',
        'until' => '2026-12-18 12:00:00',
    ]), $repository);
    $text = $response->content()->toArray()['text'] ?? '';
    $json = overviewJson($text);

    expect($json['derived_from']['exceptions_verified'])->toBeFalse()
        ->and($json['derived_from']['exceptions_complete'])->toBeFalse()
        ->and($json['derived_from']['exceptions_in_window'])->toBe(1);
    expect($text)->toContain('exceptions: 1 of 2 in-window entries covered (raw-page probe unverified)');
});

test('overview hides unexpected error details', function () {
    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')->andThrow(new \RuntimeException('secret SQL select * from tokens'));

    $response = (new OverviewTool())->handle(new Request(['since' => '-24 hours']), $repository);

    expect($response->isError())->toBeTrue();
    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('failed to build overview')
        ->not->toContain('secret SQL');
});

test('overview does not report a false partial when an older exception is hidden during the scan', function () {
    $olderUuid = TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'content' => ['class' => \RuntimeException::class, 'message' => 'older'],
        'created_at' => '2026-12-18 11:00:00',
    ]);
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'content' => ['class' => \RuntimeException::class, 'message' => 'newer'],
        'created_at' => '2026-12-18 11:01:00',
    ]);

    $tool = new class ($olderUuid) extends OverviewTool {
        public function __construct(private string $hiddenUuid) {}

        protected function derive(EntriesRepository $repository, string $type, $since, $until, Request $request, ?callable $filter = null, ?int $startBefore = null): array
        {
            if ($type === EntryType::EXCEPTION && $this->hiddenUuid !== '') {
                // A new repeated-family occurrence hiding the older row while
                // the scan runs: the initial visible count was 2, the scan and
                // the post-scan count see 1.
                DB::table('telescope_entries')->where('uuid', $this->hiddenUuid)->update(['should_display_on_index' => false]);
                $this->hiddenUuid = '';
            }

            return parent::derive($repository, $type, $since, $until, $request, $filter, $startBefore);
        }
    };

    $response = $tool->handle(new Request([
        'since' => '2026-12-18 11:00:00',
        'until' => '2026-12-18 12:00:00',
    ]), $this->repository);
    $text = $response->content()->toArray()['text'] ?? '';
    $json = overviewJson($text);

    expect($json['counts']['exception'])->toBe(2)
        ->and($json['counts_index_visible']['exception'])->toBe(1)
        ->and($json['derived_from']['exceptions_in_window'])->toBe(1)
        ->and($json['derived_from']['exceptions_complete'])->toBeTrue()
        ->and($text)->not->toContain('partial');
});

test('overview rounds fractional SQL lower bound up to match instant scan', function () {
    $second = now()->startOfSecond();

    // Recorded at the exact whole second, which is before `.500000`.
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'batch_id' => 'batch-frac',
        'content' => ['class' => \RuntimeException::class, 'message' => 'before'],
        'created_at' => $second->format('Y-m-d H:i:s'),
    ]);

    $response = (new OverviewTool())->handle(new Request([
        'since' => $second->format('Y-m-d H:i:s') . '.500000',
        'until' => $second->copy()->addSeconds(5)->format('Y-m-d H:i:s'),
    ]), $this->repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain('No entries in the window.');
});

test('overview includes both since and until in follow-up commands', function () {
    $response = (new OverviewTool())->handle(new Request([
        'since' => '2026-02-24 10:00:00',
        'until' => '2026-02-24 12:00:00',
    ]), $this->repository);

    $text = $response->content()->toArray()['text'] ?? '';
    expect($text)->toContain("exceptions --mode summary --since '2026-02-24 10:00:00' --until '2026-02-24 12:00:00'")
        ->toContain("logs --since '2026-02-24 10:00:00' --until '2026-02-24 12:00:00'");
});

test('overview does not stop early on an entirely older page when entries are out of sequence order', function () {
    // Page 1 has 100 entries older than `since`, Page 2 has 1 in-window entry.
    // Because overview disables the chronological shortcut, it must still find Page 2.
    $olderPage = collect(range(1, 100))->map(fn(int $i) => new EntryResult(
        "old-{$i}",
        200 - $i,
        'batch-old',
        'exception',
        null,
        ['class' => \LogicException::class, 'message' => 'old'],
        now()->subDays(5),
        []
    ));

    $inWindowPage = collect([
        new EntryResult(
            'in-win-1',
            50,
            'batch-in',
            'exception',
            null,
            ['class' => \RuntimeException::class, 'message' => 'recent'],
            now()->subMinutes(5),
            []
        ),
    ]);

    $repository = Mockery::mock(EntriesRepository::class);
    $repository->shouldReceive('get')
        ->with(EntryType::EXCEPTION, Mockery::type(EntryQueryOptions::class))
        ->andReturn($olderPage, $inWindowPage);
    $repository->shouldReceive('get')
        ->with(EntryType::REQUEST, Mockery::type(EntryQueryOptions::class))
        ->andReturn(collect([]));
    $repository->shouldReceive('get')
        ->with(EntryType::JOB, Mockery::type(EntryQueryOptions::class))
        ->andReturn(collect([]));

    $response = (new OverviewTool())->handle(new Request(['since' => '-24 hours']), $repository);
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('RuntimeException: 1 (100.0%)');
    $json = overviewJson($text);
    expect($json['derived_from']['exceptions_scanned'])->toBe(101);
    expect($json['derived_from']['exceptions_complete'])->toBeTrue();
});

test('overview works with CarbonImmutable bounds', function () {
    \Illuminate\Support\Facades\Date::use(\Carbon\CarbonImmutable::class);
    try {
        TelescopeTestHelpers::createRequestEntry('batch-imm', ['uri' => '/imm', 'method' => 'GET', 'response_status' => 200, 'duration' => 7]);

        $response = (new OverviewTool())->handle(new Request(), $this->repository);
        $text = $response->content()->toArray()['text'] ?? '';

        expect($response->isError())->toBeFalse()
            ->and($text)->toContain('request: 1');
    } finally {
        \Illuminate\Support\Facades\Date::useDefault();
    }
});
