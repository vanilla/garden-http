<?php
/**
 * @copyright 2009-2026 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Http\Scheduler;

use Garden\Http\ConcurrentHttpHandlerInterface;
use Garden\Http\ConcurrentResult;
use Garden\Http\HttpClient;
use Garden\Http\HttpHandlerInterface;

/**
 * Runs callables concurrently in PHP Fibers, multiplexing cURL handles through a shared curl_multi handle.
 */
final class CurlMultiScheduler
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
     * Tasks occupying a slot in this batch, keyed by Fiber object ID.
     *
     * @var array<int, CurlMultiTask>
     */
    private array $activeTasks = [];

    /** Only the root batch drives libcurl; nested batches yield to it. */
    private ?self $parent = null;
    private ?int $parentFiberId = null;
    private ?\CurlMultiHandle $multiHandle = null;

    /**
     * Root-only index of tasks waiting on cURL, keyed by handle object ID.
     *
     * @var array<int, CurlMultiTask>
     */
    private array $transfers = [];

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
        $top = self::currentScheduler();
        if ($top === null) {
            return false;
        }

        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            return false;
        }

        return isset($top->activeTasks[spl_object_id($fiber)]);
    }

    /**
     * Get the scheduler at the top of the stack.
     *
     * @return self|null Returns the innermost active scheduler, or null if none is active.
     */
    private static function currentScheduler(): ?self
    {
        if (self::$stack === []) {
            return null;
        }
        return self::$stack[count(self::$stack) - 1];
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

        $top = self::currentScheduler();
        assert($top !== null);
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
     * @throws \LogicException If the current Fiber does not belong to the active scheduler.
     */
    public static function exec(\CurlHandle $ch): string|false
    {
        if (!self::isActive()) {
            throw new \LogicException('CurlMultiScheduler::exec() requires a scheduler-owned Fiber.');
        }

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
     * @param int|null $concurrency Maximum number of concurrent tasks, or null for unlimited.
     * @return ConcurrentResult<TKey, TValue>
     */
    public function run(array $tasks, ?int $concurrency = 10): ConcurrentResult
    {
        if ($concurrency !== null && $concurrency < 1) {
            throw new \InvalidArgumentException("Concurrency must be at least 1 or null for unlimited.");
        }

        if ($this->multiHandle !== null) {
            // A reentrant call needs its own task keys, slots and results.
            return (new self())->run($tasks, $concurrency);
        }

        $this->values = [];
        $this->exceptions = [];
        $this->pendingKeys = array_keys($tasks);
        $this->nextIndex = 0;
        $this->fatalError = null;

        if (self::isActive()) {
            $this->parent = self::currentScheduler();
            $currentFiber = \Fiber::getCurrent();
            $this->parentFiberId = $currentFiber !== null ? spl_object_id($currentFiber) : null;
        }
        $this->multiHandle = $this->parent?->multiHandle ?? curl_multi_init();

        try {
            // Prime the pool by starting up to $concurrency tasks.
            $this->startNextTasks($tasks, $concurrency);

            if ($this->parent !== null) {
                while ($this->activeTasks !== []) {
                    [$task, $response] = \Fiber::suspend($this);
                    $this->stepFiber($task, $response);
                    $this->startNextTasks($tasks, $concurrency);
                }
            } else {
                $this->drive($tasks, $concurrency);
            }
        } finally {
            $root = $this->root();
            $multiHandle = $this->multiHandle;
            // An exception can interrupt a batch while siblings still have transfers.
            if ($this->activeTasks !== []) {
                foreach ($root->transfers as $id => $task) {
                    for ($batch = $task->batch; $batch !== null; $batch = $batch->parent) {
                        if ($batch === $this) {
                            if ($task->handle !== null) {
                                curl_multi_remove_handle($multiHandle, $task->handle);
                                $task->handle = null;
                            }
                            unset($root->transfers[$id]);
                            break;
                        }
                    }
                }
            }
            if ($this->parent === null) {
                curl_multi_close($multiHandle);
            }
            $this->multiHandle = null;
            $this->activeTasks = [];
            $this->fatalError = null;
            $this->parent = null;
            $this->parentFiberId = null;
        }

        if (count($this->values) + count($this->exceptions) !== count($this->pendingKeys)) {
            throw new \LogicException('Concurrent batch finished without an outcome for every task.');
        }
        return new ConcurrentResult($this->pendingKeys, $this->values, $this->exceptions);
    }

    /** Find the batch that owns the shared handle registry. */
    private function root(): self
    {
        return $this->parent?->root() ?? $this;
    }

    /** Drive transfers for the entire tree of batches from one event loop. */
    private function drive(array $tasks, ?int $concurrency): void
    {
        assert($this->multiHandle !== null);
        while ($this->transfers !== []) {
            $status = curl_multi_exec($this->multiHandle, $stillRunning);
            if ($status !== CURLM_OK) {
                throw new \RuntimeException('curl_multi_exec failed: ' . curl_multi_strerror($status), $status);
            }

            $progressed = false;
            while ($info = curl_multi_info_read($this->multiHandle)) {
                if ($info['msg'] !== CURLMSG_DONE) {
                    continue;
                }
                $ch = $info['handle'];
                $id = spl_object_id($ch);
                $task = $this->transfers[$id];
                unset($this->transfers[$id]);
                curl_multi_remove_handle($this->multiHandle, $ch);
                $task->handle = null;
                $progressed = true;

                $response = $info['result'] === CURLE_OK ? (curl_multi_getcontent($ch) ?? false) : false;
                // Wake the waiting parent chain so each batch resumes its own task
                // and refills its own concurrency slots in its normal call context.
                for ($batch = $task->batch; $batch->parent !== null; $batch = $batch->parent) {
                    $response = [$task, $response];
                    $parentFiberId = $batch->parentFiberId;
                    assert($parentFiberId !== null);
                    $task = $batch->parent->activeTasks[$parentFiberId];
                }
                $this->stepFiber($task, $response);
                $this->startNextTasks($tasks, $concurrency);
            }

            // A resumed task may have added handles not counted by the last multi_exec.
            if ($progressed || $this->transfers === []) {
                continue;
            }
            if ($stillRunning === 0) {
                throw new \RuntimeException('libcurl stopped with unfinished transfers.');
            }
            if (curl_multi_select($this->multiHandle, 0.1) === -1) {
                $status = curl_multi_errno($this->multiHandle);
                if ($status !== CURLM_OK) {
                    throw new \RuntimeException('curl_multi_select failed: ' . curl_multi_strerror($status), $status);
                }
                // Avoid a busy-spin when libcurl is waiting on internal timers/DNS.
                usleep(1000);
            }
        }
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
        // slot inside stepFiber(), so this loop immediately pulls the next task.
        while ($this->nextIndex < $total && ($concurrency === null || count($this->activeTasks) < $concurrency)) {
            $key = $this->pendingKeys[$this->nextIndex++];
            $task = new CurlMultiTask($this, $key, new \Fiber($tasks[$key]));
            $this->activeTasks[spl_object_id($task->fiber)] = $task;
            $this->stepFiber($task);
        }
    }

    /**
     * Advance a Fiber (start or resume) and either register its yielded CurlHandle or record completion.
     */
    private function stepFiber(CurlMultiTask $task, string|false|array $resumeValue = false): void
    {
        $fiber = $task->fiber;
        $id = spl_object_id($fiber);
        self::$stack[] = $this;
        try {
            $yielded = $fiber->isStarted() ? $fiber->resume($resumeValue) : $fiber->start();
        } catch (\Throwable $ex) {
            if ($ex === $this->fatalError) {
                throw $ex;
            }
            // Capture the exception per key so sibling tasks keep running.
            unset($this->activeTasks[$id]);
            $this->exceptions[$task->key] = $ex;
            return;
        } finally {
            array_pop(self::$stack);
        }

        if ($this->fatalError !== null) {
            throw $this->fatalError;
        }

        if ($fiber->isTerminated()) {
            // Task returned normally; free its concurrency slot and record its return value.
            unset($this->activeTasks[$id]);
            $this->values[$task->key] = $fiber->getReturn();
            return;
        }

        if ($yielded instanceof self && $yielded->parent === $this && $yielded->parentFiberId === $id) {
            return;
        }

        if (!$yielded instanceof \CurlHandle) {
            // Guard against user code calling Fiber::suspend() directly inside a task.
            unset($this->activeTasks[$id]);
            $this->exceptions[$task->key] = new \LogicException(
                'Unexpected Fiber suspension inside HttpClient::concurrent(): expected a CurlHandle.'
            );
            return;
        }

        assert($this->multiHandle !== null);
        $addResult = curl_multi_add_handle($this->multiHandle, $yielded);
        if ($addResult !== CURLM_OK) {
            unset($this->activeTasks[$id]);
            $this->exceptions[$task->key] = new \RuntimeException(
                'curl_multi_add_handle failed: ' . curl_multi_strerror($addResult),
                $addResult
            );
            return;
        }

        $task->handle = $yielded;
        $this->root()->transfers[spl_object_id($yielded)] = $task;
    }
}
