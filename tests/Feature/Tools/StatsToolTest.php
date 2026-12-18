<?php

use Laravel\Mcp\Request;
use LucianoTonet\TelescopeMcp\Mcp\Tools\StatsTool;
use Tests\Helpers\TelescopeTestHelpers;

beforeEach(function () {
    // The other tool tests mock the repository; this one counts real rows, so
    // the Telescope tables must exist on the testbench database.
    $this->artisan('migrate', [
        '--path' => 'vendor/laravel/telescope/database/migrations',
        '--realpath' => true,
        '--force' => true,
    ]);
});

test('stats tool counts entries per hourly bucket with exact SQL', function () {
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => now()->subMinutes(30)->format('Y-m-d H:i:s'),
    ]);
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => now()->subMinutes(20)->format('Y-m-d H:i:s'),
    ]);
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'request',
        'created_at' => now()->subMinutes(10)->format('Y-m-d H:i:s'),
    ]);
    // Outside the default 24h window
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => now()->subDays(3)->format('Y-m-d H:i:s'),
    ]);

    $response = (new StatsTool())->handle(new Request(['since' => '-24 hours']));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('Telescope Entry Counts (hourly, all types):')
        ->toContain('Exact SQL aggregation over the entries table.')
        ->toContain('exception 2')
        ->toContain('request 1');

    $jsonText = trim(substr($text, (int) strpos($text, '--- JSON Data ---') + strlen('--- JSON Data ---')));
    $json = json_decode($jsonText, true);
    $bucket = $json['buckets'][0];
    expect($json['group_by'])->toBe('hour');
    expect($bucket['total'])->toBe(3);
    expect((array) $bucket['types'])->toBe(['exception' => 2, 'request' => 1]);
    expect(strlen($bucket['bucket']))->toBe(13);
});

test('stats tool honours the type filter', function () {
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'exception']);
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'request']);

    $response = (new StatsTool())->handle(new Request(['type' => 'exception']));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('(hourly, type: exception)')
        ->toContain('exception 1')
        ->not->toContain('request 1');
});

test('stats tool supports daily buckets', function () {
    TelescopeTestHelpers::createTelescopeEntry([
        'type' => 'exception',
        'created_at' => now()->subDay()->subHour()->format('Y-m-d H:i:s'),
    ]);
    TelescopeTestHelpers::createTelescopeEntry(['type' => 'exception']);

    $response = (new StatsTool())->handle(new Request(['group_by' => 'day', 'since' => '-30 hours']));
    $text = $response->content()->toArray()['text'] ?? '';

    expect($text)->toContain('(daily, all types)');

    $jsonText = trim(substr($text, (int) strpos($text, '--- JSON Data ---') + strlen('--- JSON Data ---')));
    $json = json_decode($jsonText, true);
    expect(count($json['buckets']))->toBe(2);
    expect($json['group_by'])->toBe('day');
    expect(strlen($json['buckets'][0]['bucket']))->toBe(10);
});

test('stats tool reports an empty window honestly', function () {
    $response = (new StatsTool())->handle(new Request(['since' => '2030-01-01', 'until' => '2030-01-02']));

    expect($response->content()->toArray()['text'] ?? '')->toContain('No entries found in the window.')
        ->toContain('"buckets": []');
});

test('an invalid group_by fails clearly', function () {
    $response = (new StatsTool())->handle(new Request(['group_by' => 'week']));

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain("group_by must be 'hour' or 'day'");
});

test('stats tool refuses a reversed window', function () {
    $response = (new StatsTool())->handle(new Request(['since' => '-1 hour', 'until' => '-2 hours']));

    expect($response->isError())->toBeTrue();
    expect($response->content()->toArray()['text'] ?? '')->toContain('since must be earlier than or equal to until');
});
