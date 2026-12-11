<?php
/**
 * @copyright 2009-2026 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Http\Scheduler;

/**
 * A scheduler-owned task and the cURL transfer it is currently waiting for, if any.
 *
 * @internal
 */
final class CurlMultiTask
{
    public ?\CurlHandle $handle = null;

    public function __construct(
        public readonly CurlMultiScheduler $batch,
        public readonly int|string $key,
        public readonly \Fiber $fiber
    ) {
    }
}
