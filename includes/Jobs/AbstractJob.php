<?php

namespace Pixeldev\SquareWooSync\Jobs;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Minimal base class for background jobs executed via Action Scheduler.
 *
 * Action Scheduler runs each enqueued action exactly once, so the queue
 * bookkeeping methods are no-ops kept for compatibility with the job classes.
 */
abstract class AbstractJob {

    /**
     * Attempt counter shim. Always reports the final attempt so jobs treat
     * every run as their last (Action Scheduler performs no automatic retries).
     *
     * @return int
     */
    public function attempts(): int {
        return 2;
    }

    /**
     * Release the job back onto the queue (no-op).
     *
     * @return void
     */
    public function release(): void {}

    /**
     * Delete the job from the queue (no-op).
     *
     * @return void
     */
    public function delete(): void {}

    /**
     * Mark the job as failed (no-op).
     *
     * @return void
     */
    public function fail(): void {}

    /**
     * Execute the job.
     *
     * @return void
     */
    abstract public function handle();
}
