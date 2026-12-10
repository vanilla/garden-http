# How concurrent requests run

`HttpClient::concurrent()` creates a `CurlMultiScheduler` for one batch of callables. Each callable runs in its own PHP Fiber. The Fiber can make several requests in sequence: it suspends while cURL has work to do, then continues from the same call site with the transfer result.

```mermaid
sequenceDiagram
    participant B as Batch scheduler
    participant T as Task Fiber
    participant R as Root cURL loop
    B->>T: Start task in a free slot
    loop For each HTTP transfer in the task
        T-->>B: Suspend with the prepared cURL handle
        B->>R: Register handle and task
        Note over B,R: Other tasks can run while this Fiber waits
        R->>R: Drive transfers and read completions
        R-->>B: Route completion to the owning batch
        B->>T: Resume with response bytes or false
    end
    T-->>B: Return a value or throw
    B->>B: Record outcome by task key and refill the slot
```

The batch and root loop in the diagram are two roles, not two threads. The outermost scheduler plays both. A nested `concurrent()` call has its own queue and concurrency limit, but shares the root's cURL multi handle. When a nested transfer completes, the root wakes the waiting parent chain so the owning batch can resume its task. Outer siblings can therefore progress while a nested batch waits.

Both lookups point to the same `CurlMultiTask`:

- `activeTasks` belongs to each batch and is keyed by Fiber ID. A task occupies a slot until it finishes, including while it waits on a nested batch.
- `transfers` belongs to the root and is keyed by cURL handle ID. A task appears here only while its current handle is registered; completion removes that entry before the Fiber resumes.

An ordinary task exception becomes a keyed failure in `ConcurrentResult`. A failure of the shared cURL loop aborts the batch instead of returning partial results.
