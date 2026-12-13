<?php

namespace App\Jobs;

use App\Models\Package;
use App\Services\TrackingService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RefreshPackageTrackingJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /**
     * Long enough for one carrier request's full retry run (3 tries at the
     * 15-second `carrier_api_timeout`, plus backoff), so a stalled carrier ends
     * in a recorded failed check rather than a killed job; kept below the Redis
     * queue's 90-second `retry_after` so a running job is never handed out twice.
     */
    public int $timeout = 75;

    public function __construct(
        public int $packageId,
    ) {
        $this->onQueue('low');
    }

    public function uniqueId(): string
    {
        return (string) $this->packageId;
    }

    /**
     * Execute the job.
     */
    public function handle(TrackingService $trackingService): void
    {
        $package = Package::find($this->packageId);

        if (! $package) {
            return;
        }

        $trackingService->refreshPackage($package);
    }
}
