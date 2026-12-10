<?php
/**
 * @copyright 2009-2026 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Http;

/**
 * Runs callables concurrently in PHP Fibers, multiplexing cURL handles through a shared curl_multi handle.
 */
class CurlMultiScheduler
{
    /**
     * Stack of active schedulers.
     *
     * Why a static stack instead of passing the scheduler as a parameter?
     * 1. CurlHandler::execCurl() is invoked deep inside ordinary synchronous code
     *    ($client->get() -> middleware -> HttpRequest::send() -> CurlHandler::send()),
     *    so an implicit active context lets existing clients, subclasses, and middleware
     *    participate in curl_multi without changing any method signatures.
     * 2. A stack (rather than a single nullable property) ensures that nested
     *    HttpClient::concurrent() calls cleanly restore the outer scheduler when the
     *    inner batch finishes.
     *
     * @var list<self>
     */
    private static array $stack = [];

    /**
     * Fiber object IDs owned by this scheduler instance.
     *
     * Tracking ownership ensures CurlHandler only suspends Fibers created by the
     * currently active scheduler, so user-created Fibers inside a task are never
     * accidentally suspended with a CurlHandle.
     *
     * @var array<int, int|string>
     */
    private array $activeFibers = [];

    /** @var \CurlMultiHandle|null */
    private ?\CurlMultiHandle $multiHandle = null;

    /**
     * In-flight cURL handles keyed by spl_object_id($ch).
     *
     * @var array<int, array{key: int|string, fiber: \Fiber, handle: \CurlHandle}>
     */
    private array $handles = [];

    /** @var array<int|string, mixed> */
    private array $values = [];

    /** @var array<int|string, \Throwable> */
    private array $exceptions = [];

    /** @var list<int|string> */
    private array $pendingKeys = [];

    private int $nextIndex = 0;

    private ?\LogicException $fatalError = null;

    /**
     * Whether the currently executing code is inside a Fiber owned by the active scheduler.
     *
     * @return bool
     */
    public static function isActive(): bool
    {
        if (empty(self::$stack)) {
            return false;
        }

        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            return false;
        }

        $top = self::$stack[array_key_last(self::$stack)];
        return isset($top->activeFibers[spl_object_id($fiber)]);
    }

    /**
     * Ensure an HTTP handler supports concurrent execution when called inside an active scheduler.
     *
     * @param HttpHandlerInterface $handler
     * @throws \LogicException If called inside {@link HttpClient::concurrent()} with a handler that does not implement {@link ConcurrentHttpHandlerInterface}.
     */
    public static function assertConcurrentHandler(HttpHandlerInterface $handler): void
    {
        if (!self::isActive() || $handler instanceof ConcurrentHttpHandlerInterface) {
            return;
        }

        $top = self::$stack[array_key_last(self::$stack)];
        $ex = new \LogicException(
            sprintf(
                "HTTP handler %s does not implement %s and cannot be used inside HttpClient::concurrent().",
                get_class($handler),
                ConcurrentHttpHandlerInterface::class
            )
        );
        $top->fatalError = $ex;
        throw $ex;
    }

    /**
     * Suspend the current Fiber to execute a cURL handle via the active curl_multi loop.
     *
     * @param \CurlHandle $ch
     * @return string|false Raw response string (headers + body) or false on cURL transport error.
     */
    public static function exec(\CurlHandle $ch): string|false
    {
        // Yield the prepared CurlHandle back to stepFiber(), pausing this Fiber until
        // the curl_multi loop finishes the transfer and resumes us with the raw response.
        return \Fiber::suspend($ch);
    }

    /**
     * Execute tasks concurrently, capping in-flight tasks to $concurrency.
     *
     * @template TKey of array-key
     * @template TValue
     * @param array<TKey, callable(): TValue> $tasks
     * @param positive-int|null $concurrency Maximum number of concurrent tasks, or null for unlimited.
     * @return ConcurrentResult<TKey, TValue>
     */
    public function run(array $tasks, ?int $concurrency = 10): ConcurrentResult
    {
        if ($concurrency !== null && $concurrency < 1) {
            throw new \InvalidArgumentException("Concurrency must be at least 1 or null for unlimited.");
        }

        $this->values = [];
        $this->exceptions = [];
        $this->pendingKeys = array_keys($tasks);
        $this->nextIndex = 0;
        $this->fatalError = null;

        $this->multiHandle = curl_multi_init();
        // Push onto the active stack so CurlHandler::isActive() routes cURL calls from
        // our Fibers into this scheduler (and nested concurrent() calls restore us on exit).
        self::$stack[] = $this;

        try {
            // Prime the pool by starting up to $concurrency tasks.
            $this->startNextTasks($tasks, $concurrency);

            while (!empty($this->handles)) {
                // Drive libcurl's non-blocking state machine (and kick off any newly added handles).
                do {
                    $status = curl_multi_exec($this->multiHandle, $stillRunning);
                } while ($status === CURLM_CALL_MULTI_PERFORM);

                // Drain all completed transfers before blocking in curl_multi_select():
                // fast/local requests may already be done, and resuming a Fiber can immediately
                // enqueue a follow-up request or free a slot for the next queued task.
                $progressed = false;
                while ($info = curl_multi_info_read($this->multiHandle)) {
                    if ($info['msg'] !== CURLMSG_DONE) {
                        continue;
                    }

                    $ch = $info['handle'];
                    $handleId = spl_object_id($ch);
                    $entry = $this->handles[$handleId] ?? null;
                    unset($this->handles[$handleId]);
                    curl_multi_remove_handle($this->multiHandle, $ch);

                    if ($entry === null) {
                        continue;
                    }

                    $progressed = true;
                    // Return false on transport error (or null content) to match curl_exec()'s failure contract
                    // so CurlHandler::decodeCurlResponse() reads curl_error($ch) and sets status 0.
                    $rawResponse = $info['result'] === CURLE_OK ? (curl_multi_getcontent($ch) ?? false) : false;
                    $this->resumeFiber($entry['fiber'], $entry['key'], $rawResponse);
                    // If the resumed Fiber finished (or threw), refill the freed concurrency slot.
                    $this->startNextTasks($tasks, $concurrency);
                }

                if ($status !== CURLM_OK || (!empty($this->handles) && !$progressed && $stillRunning === 0)) {
                    // Fail any remaining handles rather than spinning indefinitely.
                    $remaining = $this->handles;
                    $this->handles = [];
                    foreach ($remaining as $entry) {
                        curl_multi_remove_handle($this->multiHandle, $entry['handle']);
                        $this->resumeFiber($entry['fiber'], $entry['key'], false);
                    }
                    break;
                }

                // Only wait for socket activity if nothing progressed on this tick; otherwise
                // loop straight back to curl_multi_exec() to kick off newly queued handles.
                if (!empty($this->handles) && !$progressed && $stillRunning > 0) {
                    if (curl_multi_select($this->multiHandle, 0.1) === -1) {
                        // Avoid a 100% CPU busy-spin when libcurl is waiting on internal timers/DNS.
                        usleep(1000);
                    }
                }
            }
        } finally {
            // Always restore the outer scheduler (if any) and release all cURL resources.
            array_pop(self::$stack);
            foreach ($this->handles as $entry) {
                curl_multi_remove_handle($this->multiHandle, $entry['handle']);
            }
            $this->handles = [];
            $this->activeFibers = [];
            $this->fatalError = null;
            curl_multi_close($this->multiHandle);
            $this->multiHandle = null;
        }

        return new ConcurrentResult($this->pendingKeys, $this->values, $this->exceptions);
    }

    /**
     * Pull tasks from the array and start their Fibers until the concurrency limit is reached.
     *
     * @param array<int|string, callable> $tasks
     * @param int|null $concurrency
     */
    private function startNextTasks(array $tasks, ?int $concurrency): void
    {
        $total = count($this->pendingKeys);
        // Tasks that finish synchronously (e.g. cache hits or MockHttpHandler) free their
        // activeFibers slot inside stepFiber(), so this loop immediately pulls the next task.
        while ($this->nextIndex < $total && ($concurrency === null || count($this->activeFibers) < $concurrency)) {
            $key = $this->pendingKeys[$this->nextIndex++];
            $fiber = new \Fiber($tasks[$key]);
            $this->activeFibers[spl_object_id($fiber)] = $key;

            $this->stepFiber($fiber, $key, start: true);
        }
    }

    /**
     * Resume a suspended Fiber with its cURL response.
     *
     * @param \Fiber $fiber
     * @param int|string $key
     * @param string|false $rawResponse
     */
    private function resumeFiber(\Fiber $fiber, int|string $key, string|false $rawResponse): void
    {
        $this->stepFiber($fiber, $key, start: false, resumeValue: $rawResponse);
    }

    /**
     * Advance a Fiber (start or resume) and either register its yielded CurlHandle or record completion.
     *
     * @param \Fiber $fiber
     * @param int|string $key
     * @param bool $start
     * @param string|false $resumeValue
     */
    private function stepFiber(\Fiber $fiber, int|string $key, bool $start, string|false $resumeValue = false): void
    {
        try {
            $yielded = $start ? $fiber->start() : $fiber->resume($resumeValue);
        } catch (\Throwable $ex) {
            if ($ex === $this->fatalError) {
                throw $ex;
            }
            // Capture the exception per key so sibling tasks keep running.
            unset($this->activeFibers[spl_object_id($fiber)]);
            $this->exceptions[$key] = $ex;
            return;
        }

        if ($this->fatalError !== null) {
            throw $this->fatalError;
        }

        if ($fiber->isTerminated()) {
            // Task returned normally; free its concurrency slot and record its return value.
            unset($this->activeFibers[spl_object_id($fiber)]);
            $this->values[$key] = $fiber->getReturn();
            return;
        }

        if (!$yielded instanceof \CurlHandle) {
            // Guard against user code calling Fiber::suspend() directly inside a task.
            unset($this->activeFibers[spl_object_id($fiber)]);
            $this->exceptions[$key] = new \LogicException(
                'Unexpected Fiber suspension inside HttpClient::concurrent(): expected a CurlHandle.'
            );
            return;
        }

        $addResult = curl_multi_add_handle($this->multiHandle, $yielded);
        if ($addResult !== CURLM_OK) {
            // Immediately fail this handle rather than leaving it untracked and stalling the loop.
            $this->resumeFiber($fiber, $key, false);
            return;
        }

        $this->handles[spl_object_id($yielded)] = [
            'key' => $key,
            'fiber' => $fiber,
            'handle' => $yielded,
        ];
    }
}
