<?php
/**
 * @copyright 2009-2026 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Http;

use Garden\Http\Scheduler\CurlMultiScheduler;

/**
 * Marker interface indicating that an {@link HttpHandlerInterface} implementation
 * is safe to use inside {@link HttpClient::concurrent()}.
 *
 * Implementers MUST uphold the following contracts:
 *
 * 1. **Fiber re-entrancy**: A single handler instance may have multiple overlapping
 *    {@link HttpHandlerInterface::send()} calls in flight across different PHP Fibers.
 *    Implementations must not share mutable per-request state (such as a single reused
 *    `\CurlHandle`) across concurrent calls.
 * 2. **Non-blocking cURL execution**: When {@link CurlMultiScheduler::isActive()} returns
 *    `true`, cURL-based handlers must allocate a fresh `\CurlHandle` per request (closing
 *    it in a `finally` block) and execute it via {@link CurlMultiScheduler::exec()} instead
 *    of calling `curl_exec()` directly.
 * 3. **Synchronous handlers**: In-memory or mock handlers (e.g. {@link Mocks\MockHttpHandler})
 *    may return synchronously without suspending as long as they remain safe to call from
 *    multiple Fibers.
 */
interface ConcurrentHttpHandlerInterface extends HttpHandlerInterface
{
}
