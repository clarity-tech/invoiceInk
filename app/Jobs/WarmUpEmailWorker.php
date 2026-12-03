<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Does nothing, on purpose: delivering it is the point.
 *
 * In production the queue pushes each job to a worker service that scales to
 * zero, and the first job after a quiet spell waits for an instance (and its
 * Gotenberg sidecar) to start. The email dialog dispatches this as it opens,
 * so the worker is starting while the person writes and the send itself finds
 * it running. The queue dispatches one task at a time, so a send queued behind
 * this waits only for it to finish, never for a retry.
 */
class WarmUpEmailWorker implements ShouldQueue
{
    use Queueable;

    /** Nothing is lost if it fails, so it is never retried. */
    public int $tries = 1;

    public function handle(): void {}
}
