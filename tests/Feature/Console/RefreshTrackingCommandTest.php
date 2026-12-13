<?php

use App\Enums\TrackingStatus;
use App\Jobs\RefreshPackageTrackingJob;
use App\Models\Package;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-13 12:00:00');
    Queue::fake();
});

it('dispatches each eligible package once across all polling tiers on the low queue', function (): void {
    $recentUnchecked = Package::factory()->shipped()->create([
        'shipped_at' => now()->subDay(),
        'tracking_checked_at' => null,
        'tracking_status' => TrackingStatus::InTransit,
    ]);

    $recentOverdue = Package::factory()->shipped()->create([
        'shipped_at' => now()->subDays(2),
        'tracking_checked_at' => now()->subHours(75),
        'tracking_status' => TrackingStatus::InTransit,
    ]);

    $midTierDue = Package::factory()->shipped()->create([
        'shipped_at' => now()->subDays(10),
        'tracking_checked_at' => now()->subHours(25),
        'tracking_status' => TrackingStatus::InTransit,
    ]);

    $oldestTierDue = Package::factory()->shipped()->create([
        'shipped_at' => now()->subDays(30),
        'tracking_checked_at' => now()->subHours(73),
        'tracking_status' => TrackingStatus::InTransit,
    ]);

    $this->artisan('packages:refresh-tracking', ['--limit' => 100])
        ->expectsOutput('Queued 4 tracking refresh jobs.')
        ->assertSuccessful();

    Queue::assertPushedOn('low', RefreshPackageTrackingJob::class);
    Queue::assertPushed(RefreshPackageTrackingJob::class, 4);

    foreach ([$recentUnchecked, $recentOverdue, $midTierDue, $oldestTierDue] as $package) {
        Queue::assertPushed(
            RefreshPackageTrackingJob::class,
            fn (RefreshPackageTrackingJob $job): bool => $job->packageId === $package->id && $job->queue === 'low',
        );
    }
});

it('does not re-queue a recently shipped package in older tiers when its tier interval has not elapsed', function (): void {
    Package::factory()->shipped()->create([
        'shipped_at' => now()->subDay(),
        'tracking_checked_at' => now()->subHours(2),
        'tracking_status' => TrackingStatus::InTransit,
    ]);

    Package::factory()->shipped()->create([
        'shipped_at' => now()->subDays(10),
        'tracking_checked_at' => now()->subHours(12),
        'tracking_status' => TrackingStatus::InTransit,
    ]);

    Package::factory()->shipped()->create([
        'shipped_at' => now()->subDays(30),
        'tracking_checked_at' => now()->subHours(48),
        'tracking_status' => TrackingStatus::InTransit,
    ]);

    $this->artisan('packages:refresh-tracking')
        ->expectsOutput('Queued 0 tracking refresh jobs.')
        ->assertSuccessful();

    Queue::assertNothingPushed();
});

it('respects the overall limit without letting one package consume multiple slots', function (): void {
    $first = Package::factory()->shipped()->create([
        'shipped_at' => now()->subDay(),
        'tracking_checked_at' => null,
    ]);
    $second = Package::factory()->shipped()->create([
        'shipped_at' => now()->subDays(10),
        'tracking_checked_at' => null,
    ]);
    $third = Package::factory()->shipped()->create([
        'shipped_at' => now()->subDays(30),
        'tracking_checked_at' => null,
    ]);

    $this->artisan('packages:refresh-tracking', ['--limit' => 2])
        ->expectsOutput('Queued 2 tracking refresh jobs.')
        ->assertSuccessful();

    Queue::assertPushed(RefreshPackageTrackingJob::class, 2);
    Queue::assertPushed(RefreshPackageTrackingJob::class, fn (RefreshPackageTrackingJob $job): bool => $job->packageId === $first->id);
    Queue::assertPushed(RefreshPackageTrackingJob::class, fn (RefreshPackageTrackingJob $job): bool => $job->packageId === $second->id);
    Queue::assertNotPushed(RefreshPackageTrackingJob::class, fn (RefreshPackageTrackingJob $job): bool => $job->packageId === $third->id);
});

it('marks packages older than 45 days as exceptions and skips terminal tracking statuses', function (): void {
    $stale = Package::factory()->shipped()->create([
        'shipped_at' => now()->subDays(46),
        'tracking_status' => TrackingStatus::InTransit,
    ]);
    Package::factory()->shipped()->create([
        'shipped_at' => now()->subDay(),
        'tracking_status' => TrackingStatus::Delivered,
    ]);
    Package::factory()->shipped()->create([
        'shipped_at' => now()->subDay(),
        'tracking_status' => TrackingStatus::Returned,
    ]);

    $this->artisan('packages:refresh-tracking')
        ->expectsOutput('Queued 0 tracking refresh jobs.')
        ->assertSuccessful();

    expect($stale->fresh()->tracking_status)->toBe(TrackingStatus::Exception);
    Queue::assertNothingPushed();
});

it('handles exact tier boundaries without overlap or gaps', function (): void {
    // Exactly 3 days ago: belongs to tier 1 (4h interval), not tier 2.
    $atThreeDays = Package::factory()->shipped()->create([
        'shipped_at' => now()->subDays(3),
        'tracking_checked_at' => now()->subHours(5),
    ]);

    // 1 second older than 3 days: belongs to tier 2 (24h interval), not due at 5h.
    Package::factory()->shipped()->create([
        'shipped_at' => now()->subDays(3)->subSecond(),
        'tracking_checked_at' => now()->subHours(5),
    ]);

    // Exactly 45 days ago: belongs to tier 3 (72h interval), not abandoned.
    $atFortyFiveDays = Package::factory()->shipped()->create([
        'shipped_at' => now()->subDays(45),
        'tracking_checked_at' => now()->subHours(73),
        'tracking_status' => TrackingStatus::InTransit,
    ]);

    // 1 second older than 45 days: abandoned as Exception, not queued.
    $pastFortyFiveDays = Package::factory()->shipped()->create([
        'shipped_at' => now()->subDays(45)->subSecond(),
        'tracking_checked_at' => null,
        'tracking_status' => TrackingStatus::InTransit,
    ]);

    $this->artisan('packages:refresh-tracking')
        ->expectsOutput('Queued 2 tracking refresh jobs.')
        ->assertSuccessful();

    Queue::assertPushed(RefreshPackageTrackingJob::class, 2);
    Queue::assertPushed(RefreshPackageTrackingJob::class, fn (RefreshPackageTrackingJob $job): bool => $job->packageId === $atThreeDays->id);
    Queue::assertPushed(RefreshPackageTrackingJob::class, fn (RefreshPackageTrackingJob $job): bool => $job->packageId === $atFortyFiveDays->id);
    expect($atFortyFiveDays->fresh()->tracking_status)->toBe(TrackingStatus::InTransit)
        ->and($pastFortyFiveDays->fresh()->tracking_status)->toBe(TrackingStatus::Exception);
});

it('queues nothing when limit is zero or negative', function (int $limit): void {
    Package::factory()->shipped()->create([
        'shipped_at' => now()->subDay(),
        'tracking_checked_at' => null,
    ]);

    $this->artisan('packages:refresh-tracking', ['--limit' => $limit])
        ->expectsOutput('Queued 0 tracking refresh jobs.')
        ->assertSuccessful();

    Queue::assertNothingPushed();
})->with([0, -5]);
