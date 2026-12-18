<?php
/**
 * @copyright 2009-2026 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Http;

/**
 * Collection of results from a concurrent execution.
 *
 * Captures both successful return values and any exceptions thrown by individual tasks
 * so a single failure does not abort sibling tasks.
 *
 * @psalm-immutable
 * @template TKey of array-key
 * @template-covariant TValue
 */
final class ConcurrentResult implements \Countable
{
    /** @var list<TKey> */
    private readonly array $keys;

    /** @var array<TKey, TValue> */
    private readonly array $values;

    /** @var array<TKey, \Throwable> */
    private readonly array $exceptions;

    /**
     * @param list<TKey> $keys Task keys in submission order.
     * @param array<TKey, TValue> $values Successful task return values keyed by task key.
     * @param array<TKey, \Throwable> $exceptions Captured task exceptions keyed by task key.
     */
    public function __construct(array $keys, array $values, array $exceptions)
    {
        // Preserve original submission order rather than arbitrary network completion order.
        $uniqueKeys = [];
        $orderedValues = [];
        $orderedExceptions = [];
        foreach ($keys as $key) {
            $uniqueKeys[$key] = true;
            if (array_key_exists($key, $exceptions)) {
                $orderedExceptions[$key] = $exceptions[$key];
            } elseif (array_key_exists($key, $values)) {
                $orderedValues[$key] = $values[$key];
            }
        }
        $this->keys = array_keys($uniqueKeys);
        $this->values = $orderedValues;
        $this->exceptions = $orderedExceptions;
    }

    /**
     * Get the result for a given key, re-throwing its captured exception if the task failed.
     *
     * @param TKey $key
     * @return TValue
     * @throws \OutOfBoundsException If the key does not exist.
     * @throws \Throwable Re-throws the exception captured from the task.
     */
    public function get(int|string $key): mixed
    {
        if (array_key_exists($key, $this->exceptions)) {
            throw $this->exceptions[$key];
        }

        if (array_key_exists($key, $this->values)) {
            return $this->values[$key];
        }

        throw new \OutOfBoundsException("Concurrent result key '$key' does not exist.");
    }

    /**
     * Get the captured exception for a given key, or null if the task succeeded.
     *
     * @param TKey $key
     * @return \Throwable|null
     * @throws \OutOfBoundsException If the key does not exist.
     */
    public function getException(int|string $key): ?\Throwable
    {
        $this->assertKeyExists($key);
        return $this->exceptions[$key] ?? null;
    }

    /**
     * Whether a result exists for the given key.
     *
     * @param int|string $key
     * @return bool
     */
    public function has(int|string $key): bool
    {
        return array_key_exists($key, $this->values) || array_key_exists($key, $this->exceptions);
    }

    /**
     * Whether the task for the given key succeeded without throwing an exception.
     *
     * @param TKey $key
     * @return bool
     * @throws \OutOfBoundsException If the key does not exist.
     */
    public function isSuccess(int|string $key): bool
    {
        $this->assertKeyExists($key);
        return !array_key_exists($key, $this->exceptions);
    }

    /**
     * Whether the task for the given key threw an exception.
     *
     * @param TKey $key
     * @return bool
     * @throws \OutOfBoundsException If the key does not exist.
     */
    public function isFailed(int|string $key): bool
    {
        $this->assertKeyExists($key);
        return array_key_exists($key, $this->exceptions);
    }

    /**
     * Whether any task in the batch threw an exception.
     *
     * @return bool
     */
    public function hasExceptions(): bool
    {
        return !empty($this->exceptions);
    }

    /**
     * Get all captured exceptions, keyed by task key.
     *
     * @return array<TKey, \Throwable>
     */
    public function getExceptions(): array
    {
        return $this->exceptions;
    }

    /**
     * Get all successful results, keyed by task key (failed tasks are omitted).
     *
     * @return array<TKey, TValue>
     */
    public function getValues(): array
    {
        return $this->values;
    }

    /**
     * Get all task keys in original submission order.
     *
     * @return list<TKey>
     */
    public function keys(): array
    {
        return $this->keys;
    }

    /**
     * Get all results as an array keyed by task key, throwing the first captured exception if any task failed.
     *
     * @return array<TKey, TValue>
     * @throws \Throwable
     */
    public function all(): array
    {
        $results = [];
        foreach ($this->keys as $key) {
            $results[$key] = $this->get($key);
        }
        return $results;
    }

    /**
     * Total number of tasks in this result set.
     *
     * @return int
     */
    #[\Override]
    public function count(): int
    {
        return count($this->keys);
    }

    /**
     * Ensure the given key exists in this result set.
     *
     * @param int|string $key
     * @throws \OutOfBoundsException
     */
    private function assertKeyExists(int|string $key): void
    {
        if (!$this->has($key)) {
            throw new \OutOfBoundsException("Concurrent result key '$key' does not exist.");
        }
    }
}
