<?php

use App\Console\Commands\SchedulerHeartbeat;
use App\Maps\GoogleMaps;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

test('reset-password sets a new hashed password', function () {
    $user = User::factory()->superAdmin()->create(['email' => 'admin@example.com']);

    $this->artisan('piu:reset-password', ['email' => 'Admin@Example.com'])
        ->expectsQuestion('New password', 'a-long-new-password')
        ->expectsOutputToContain('Password updated')
        ->assertSuccessful();

    expect(Hash::check('a-long-new-password', $user->fresh()->password))->toBeTrue();
});

test('reset-password fails for an unknown email', function () {
    $this->artisan('piu:reset-password', ['email' => 'nobody@example.com'])->assertFailed();
});

test('status reports a scheduler that never ran, then OK after a heartbeat', function () {
    Cache::forget(SchedulerHeartbeat::KEY);
    $this->artisan('piu:status')->expectsOutputToContain('NEVER RAN')->assertFailed();

    $this->artisan('piu:scheduler-heartbeat')->assertSuccessful();
    config(['services.google_maps.key' => 'k']);
    foreach (array_keys(GoogleMaps::MAP_TYPES) as $type) {
        Cache::forever(GoogleMaps::SESSION_CACHE.$type, ['token' => 't', 'tileSize' => 256]);
    }
    $this->artisan('piu:status')
        ->expectsOutputToContain('Scheduler      OK')
        ->expectsOutputToContain('0/21 loaded')
        ->assertSuccessful();
});

test('status flags a stale heartbeat', function () {
    Cache::forever(SchedulerHeartbeat::KEY, now()->subHours(2)->toIso8601String());

    $this->artisan('piu:status')->expectsOutputToContain('STALE')->assertFailed();
});

test('the heartbeat is scheduled every 15 minutes', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($e) => str_contains($e->command ?? '', 'piu:scheduler-heartbeat'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('*/15 * * * *');
});
