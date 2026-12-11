<?php
/**
 * @copyright 2009-2026 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Http\Tests;

use Garden\Http\ConcurrentHttpHandlerInterface;
use Garden\Http\ConcurrentResult;
use Garden\Http\Scheduler\CurlMultiScheduler;
use Garden\Http\HttpClient;
use Garden\Http\HttpHandlerInterface;
use Garden\Http\HttpRequest;
use Garden\Http\HttpResponse;
use Garden\Http\HttpResponseException;
use Garden\Http\Mocks\MockHttpClient;
use Garden\Http\Mocks\MockHttpHandler;
use Garden\Http\Mocks\MockResponse;
use PHPUnit\Framework\TestCase;

/**
 * Tests for Fiber-powered concurrent HTTP execution via {@link HttpClient::concurrent()}.
 *
 * Requires the test server running with multiple workers:
 * PHP_CLI_SERVER_WORKERS=8 php -S 0.0.0.0:8091 ./tests/test-server.php
 */
class ConcurrentTest extends TestCase
{
    protected function tearDown(): void
    {
        MockHttpHandler::clearMock();
    }

    private function createClient(bool $throwExceptions = true): HttpClient
    {
        $client = new HttpClient("http://0.0.0.0:8091");
        $client
            ->setDefaultHeader("Content-Type", "application/json")
            ->setDefaultHeader("Accept", "application/json")
            ->setThrowExceptions($throwExceptions);
        return $client;
    }

    /**
     * Verify that multiple delayed requests execute in parallel rather than sequentially.
     */
    public function testRequestsRunConcurrently(): void
    {
        $client = $this->createClient();

        $start = microtime(true);
        $results = HttpClient::concurrent([
            "a" => fn() => $client->get("/delay/200", ["id" => "a"]),
            "b" => fn() => $client->get("/delay/200", ["id" => "b"]),
            "c" => fn() => $client->get("/delay/200", ["id" => "c"]),
            "d" => fn() => $client->get("/delay/200", ["id" => "d"]),
        ]);
        $elapsedMs = (microtime(true) - $start) * 1000;

        $this->assertInstanceOf(ConcurrentResult::class, $results);
        $this->assertCount(4, $results);
        $this->assertSame(["a", "b", "c", "d"], $results->keys());
        $this->assertFalse($results->hasExceptions());
        $this->assertLessThan(650, $elapsedMs, "Expected 4x 200ms requests to overlap concurrently (took {$elapsedMs}ms).");

        foreach (["a", "b", "c", "d"] as $key) {
            $response = $results->get($key);
            $this->assertInstanceOf(HttpResponse::class, $response);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame($key, $response->getBody()["query"]["id"]);
        }
    }

    /**
     * Verify that the concurrency parameter caps the number of in-flight requests.
     */
    public function testConcurrencyLimitIsRespected(): void
    {
        $client = $this->createClient();

        $start = microtime(true);
        $results = HttpClient::concurrent(
            [
                "r1" => fn() => $client->get("/delay/150", ["id" => 1]),
                "r2" => fn() => $client->get("/delay/150", ["id" => 2]),
                "r3" => fn() => $client->get("/delay/150", ["id" => 3]),
                "r4" => fn() => $client->get("/delay/150", ["id" => 4]),
                "r5" => fn() => $client->get("/delay/150", ["id" => 5]),
                "r6" => fn() => $client->get("/delay/150", ["id" => 6]),
            ],
            concurrency: 2
        );
        $elapsedMs = (microtime(true) - $start) * 1000;

        $this->assertCount(6, $results);
        $this->assertFalse($results->hasExceptions());
        // 6 requests of 150ms with concurrency=2 require at least 3 waves (~450ms).
        $this->assertGreaterThanOrEqual(400, $elapsedMs);
        $this->assertLessThan(850, $elapsedMs);
    }

    /**
     * Verify invalid concurrency values are rejected.
     */
    public function testInvalidConcurrencyThrows(): void
    {
        foreach ([0, -1] as $invalid) {
            try {
                HttpClient::concurrent([], concurrency: $invalid);
                $this->fail("Expected InvalidArgumentException for concurrency={$invalid}.");
            } catch (\InvalidArgumentException $ex) {
                $this->assertStringContainsString("Concurrency", $ex->getMessage());
            }
        }
    }

    /**
     * Empty task arrays return an empty ConcurrentResult.
     */
    public function testEmptyTasksReturnsEmptyResult(): void
    {
        $results = HttpClient::concurrent([]);

        $this->assertCount(0, $results);
        $this->assertSame([], $results->keys());
        $this->assertSame([], $results->getValues());
        $this->assertSame([], $results->getExceptions());
        $this->assertSame([], $results->all());
        $this->assertFalse($results->hasExceptions());
    }

    /**
     * Unlimited concurrency (concurrency: null) runs all tasks concurrently.
     */
    public function testUnlimitedConcurrency(): void
    {
        $client = $this->createClient();

        $results = HttpClient::concurrent(
            [
                "a" => fn() => $client->get("/echo", ["id" => "a"])->getBody()["query"]["id"],
                "b" => fn() => $client->get("/echo", ["id" => "b"])->getBody()["query"]["id"],
                "c" => fn() => $client->get("/echo", ["id" => "c"])->getBody()["query"]["id"],
            ],
            concurrency: null
        );

        $this->assertSame(["a" => "a", "b" => "b", "c" => "c"], $results->all());
    }

    /**
     * Results preserve submission order even when tasks complete out of order.
     */
    public function testPreservesSubmissionOrderWhenFinishingOutOfOrder(): void
    {
        $client = $this->createClient(throwExceptions: true);

        $results = HttpClient::concurrent([
            "slow" => fn() => $client->get("/delay/200", ["id" => "slow"])->getBody()["query"]["id"],
            "slowFail" => function () use ($client) {
                $client->get("/delay/150");
                return $client->get("/status/500");
            },
            "fastFail" => fn() => $client->get("/status/404"),
            "fast" => fn() => $client->get("/delay/20", ["id" => "fast"])->getBody()["query"]["id"],
        ]);

        $this->assertSame(["slow", "slowFail", "fastFail", "fast"], $results->keys());
        $this->assertSame(["slow" => "slow", "fast" => "fast"], $results->getValues());
        $this->assertSame(["slowFail", "fastFail"], array_keys($results->getExceptions()));
    }

    /**
     * When throwExceptions is enabled, failures are captured per key and re-thrown by get().
     */
    public function testCapturesExceptionsWhenThrowExceptionsEnabled(): void
    {
        $client = $this->createClient(throwExceptions: true);

        $results = HttpClient::concurrent([
            "ok" => fn() => $client->get("/echo"),
            "notFound" => fn() => $client->get("/status/404"),
            "serverError" => fn() => $client->get("/status/500"),
        ]);

        $this->assertCount(3, $results);
        $this->assertTrue($results->hasExceptions());
        $this->assertTrue($results->isSuccess("ok"));
        $this->assertFalse($results->isFailed("ok"));
        $this->assertNull($results->getException("ok"));

        $this->assertTrue($results->isFailed("notFound"));
        $this->assertFalse($results->isSuccess("notFound"));
        $this->assertInstanceOf(HttpResponseException::class, $results->getException("notFound"));
        $this->assertSame(404, $results->getException("notFound")->getCode());

        $this->assertTrue($results->isFailed("serverError"));
        $this->assertSame(500, $results->getException("serverError")->getCode());

        $this->assertSame(["ok"], array_keys($results->getValues()));
        $this->assertSame(["notFound", "serverError"], array_keys($results->getExceptions()));
        $this->assertSame(200, $results->get("ok")->getStatusCode());

        try {
            $results->get("notFound");
            $this->fail("Expected HttpResponseException to be thrown from get().");
        } catch (HttpResponseException $ex) {
            $this->assertSame(404, $ex->getCode());
        }

        try {
            $results->all();
            $this->fail("Expected all() to throw the first captured exception.");
        } catch (HttpResponseException $ex) {
            $this->assertSame(404, $ex->getCode());
        }
    }

    /**
     * When throwExceptions is disabled, non-2xx responses are returned normally without throwing.
     */
    public function testReturnsErrorResponsesWhenThrowExceptionsDisabled(): void
    {
        $client = $this->createClient(throwExceptions: false);

        $results = HttpClient::concurrent([
            "ok" => fn() => $client->get("/echo"),
            "fail" => fn() => $client->get("/status/500"),
        ]);

        $this->assertFalse($results->hasExceptions());
        $this->assertTrue($results->isSuccess("fail"));
        $this->assertSame(500, $results->get("fail")->getStatusCode());
        $this->assertCount(2, $results->all());
    }

    /**
     * Arbitrary non-HTTP exceptions thrown inside a task are captured without aborting siblings.
     */
    public function testCapturesArbitraryExceptions(): void
    {
        $client = $this->createClient();

        $results = HttpClient::concurrent([
            "boom" => function () {
                throw new \RuntimeException("Task failed");
            },
            "ok" => fn() => $client->get("/echo"),
        ]);

        $this->assertTrue($results->isFailed("boom"));
        $this->assertInstanceOf(\RuntimeException::class, $results->getException("boom"));
        $this->assertSame(200, $results->get("ok")->getStatusCode());
    }

    /**
     * A task returning null is treated as a valid successful result.
     */
    public function testNullReturnValueIsSupported(): void
    {
        $results = HttpClient::concurrent([
            "nothing" => fn() => null,
        ]);

        $this->assertTrue($results->has("nothing"));
        $this->assertTrue($results->isSuccess("nothing"));
        $this->assertFalse($results->isFailed("nothing"));
        $this->assertNull($results->get("nothing"));
        $this->assertNull($results->getException("nothing"));
        $this->assertSame(["nothing" => null], $results->all());
    }

    /**
     * Accessing a non-existent key throws OutOfBoundsException on all key-lookup methods.
     */
    public function testMissingKeyThrowsOutOfBoundsException(): void
    {
        $results = HttpClient::concurrent(["a" => fn() => 1]);

        $this->assertFalse($results->has("missing"));

        $calls = [
            fn() => $results->get("missing"),
            fn() => $results->getException("missing"),
            fn() => $results->isSuccess("missing"),
            fn() => $results->isFailed("missing"),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                $this->fail("Expected OutOfBoundsException for missing key.");
            } catch (\OutOfBoundsException $ex) {
                $this->assertStringContainsString("missing", $ex->getMessage());
            }
        }
    }

    /**
     * Existing middleware (request mutation, response mutation, cache short-circuit, and retries) works concurrently.
     */
    public function testMiddlewareWorksConcurrently(): void
    {
        $client = $this->createClient(throwExceptions: false);
        $attempts = 0;

        $client->addMiddleware(function (HttpRequest $request, callable $next) use (&$attempts): HttpResponse {
            if ($request->getUri()->getPath() === "/cached") {
                return new HttpResponse(200, ["Content-Type" => "application/json"], '{"cached":true}');
            }

            $request->setHeader("X-Before", "added");
            $response = $next($request);

            // Retry once on 503.
            if ($response->getStatusCode() === 503 && $attempts === 0) {
                $attempts++;
                $request->setUrl("http://0.0.0.0:8091/echo");
                $response = $next($request);
            }

            $response->setHeader("X-After", "added");
            return $response;
        });

        $results = HttpClient::concurrent([
            "cached" => fn() => $client->get("/cached"),
            "echo" => fn() => $client->get("/echo"),
            "retried" => fn() => $client->get("/status/503"),
        ]);

        $this->assertSame(["cached" => true], $results->get("cached")->getBody());
        $this->assertSame("added", $results->get("echo")->getHeader("X-After"));
        $this->assertSame(["added"], $results->get("echo")->getBody()["headers"]["X-Before"]);
        $this->assertSame(200, $results->get("retried")->getStatusCode());
        $this->assertSame("added", $results->get("retried")->getHeader("X-After"));
        $this->assertSame(1, $attempts);
    }

    /**
     * Dependent multi-step request chains run concurrently alongside other tasks.
     */
    public function testChainedDependentRequests(): void
    {
        $client = $this->createClient();

        $results = HttpClient::concurrent([
            "chain" => function () use ($client) {
                $first = $client->get("/echo", ["step" => "1"])->getBody();
                $second = $client->get("/echo", ["prev" => $first["query"]["step"]])->getBody();
                return $second["query"]["prev"] . "->2";
            },
            "other" => fn() => $client->get("/echo", ["step" => "independent"])->getBody()["query"]["step"],
        ]);

        $this->assertSame("1->2", $results->get("chain"));
        $this->assertSame("independent", $results->get("other"));
    }

    /**
     * Multiple distinct HttpClient instances and subclasses work together in one concurrent call.
     */
    public function testMultipleClientsAndSubclasses(): void
    {
        $clientA = $this->createClient();
        $clientB = new class("http://0.0.0.0:8091") extends HttpClient {
            public function fetchEcho(string $tag): array
            {
                return $this->get("/echo", ["tag" => $tag])->getBody();
            }
        };

        $results = HttpClient::concurrent([
            "a" => fn() => $clientA->get("/echo", ["tag" => "fromA"])->getBody()["query"]["tag"],
            "b" => fn() => $clientB->fetchEcho("fromB")["query"]["tag"],
        ]);

        $this->assertSame("fromA", $results->get("a"));
        $this->assertSame("fromB", $results->get("b"));
    }

    /**
     * Transport/cURL errors (e.g. connection refused) produce a status-0 response or HttpResponseException.
     */
    public function testCurlTransportError(): void
    {
        $client = new HttpClient("http://127.0.0.1:1");
        $client->setDefaultOption(HttpRequest::OPT_CONNECT_TIMEOUT, 1);
        $client->setThrowExceptions(false);

        $results = HttpClient::concurrent([
            "unreachable" => fn() => $client->get("/nope"),
        ]);

        $response = $results->get("unreachable");
        $this->assertSame(0, $response->getStatusCode());
        $this->assertNotEmpty($response->getRawBody());

        $client->setThrowExceptions(true);
        $throwingResults = HttpClient::concurrent([
            "unreachable" => fn() => $client->get("/nope"),
        ]);

        $this->assertTrue($throwingResults->isFailed("unreachable"));
        $this->assertInstanceOf(HttpResponseException::class, $throwingResults->getException("unreachable"));
        $this->assertSame(0, $throwingResults->getException("unreachable")->getCode());
    }

    /**
     * Nested HttpClient::concurrent() calls restore the outer scheduler cleanly.
     */
    public function testNestedConcurrentCalls(): void
    {
        $client = $this->createClient();

        $outer = HttpClient::concurrent([
            "nested" => function () use ($client) {
                $inner = HttpClient::concurrent([
                    "x" => fn() => $client->get("/echo", ["v" => "x"])->getBody()["query"]["v"],
                    "y" => fn() => $client->get("/echo", ["v" => "y"])->getBody()["query"]["v"],
                ]);
                // Make another request after inner concurrent() finishes to verify outer scheduler is still intact.
                $after = $client->get("/echo", ["v" => "after"])->getBody()["query"]["v"];
                return [$inner->get("x"), $inner->get("y"), $after];
            },
            "sibling" => fn() => $client->get("/echo", ["v" => "sibling"])->getBody()["query"]["v"],
        ]);

        $this->assertSame(["x", "y", "after"], $outer->get("nested"));
        $this->assertSame("sibling", $outer->get("sibling"));
    }

    /**
     * An inner chain can depend on an outer sibling that itself needs a cURL completion.
     */
    public function testNestedBatchMakesProgressAlongsideOuterSibling(): void
    {
        $transfer = static function (): void {
            $ch = curl_init('file://' . __FILE__);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            self::assertNotFalse(CurlMultiScheduler::exec($ch));
        };
        $state = (object) ['ready' => false];
        $results = HttpClient::concurrent([
            'nested' => fn() => HttpClient::concurrent([
                fn() => HttpClient::concurrent([
                    function () use ($transfer, $state): bool {
                        $transfer();
                        $transfer();
                        return $state->ready;
                    },
                ])->get(0),
            ])->get(0),
            'sibling' => function () use ($transfer, $state): void {
                $transfer();
                $state->ready = true;
            },
        ]);
        self::assertTrue($results->get('nested'));
    }

    /**
     * Reject a duplicate handle once without retrying it or dropping queued siblings.
     */
    public function testRejectedHandleFailsOnlyItsTask(): void
    {
        $ch = curl_init('file://' . __FILE__);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $results = HttpClient::concurrent([
            'owner' => fn() => CurlMultiScheduler::exec($ch),
            'duplicate' => function () use ($ch): void {
                if (CurlMultiScheduler::exec($ch) === false) {
                    self::fail('A registration failure must not trigger a transport retry.');
                }
            },
            'queued' => fn() => 42,
        ], concurrency: 2);
        self::assertInstanceOf(\RuntimeException::class, $results->getException('duplicate'));
        self::assertSame(CURLM_ADDED_ALREADY, $results->getException('duplicate')->getCode());
        self::assertSame(file_get_contents(__FILE__), $results->get('owner'));
        self::assertSame(42, $results->get('queued'));
    }

    /**
     * Simulate libcurl losing a registered transfer; never report an incomplete batch as successful.
     */
    public function testStoppedMultiAbortsBatchAndSchedulerCanBeReused(): void
    {
        $scheduler = new CurlMultiScheduler();
        $nested = new CurlMultiScheduler();
        $ch = curl_init('file://' . __FILE__);
        try {
            $scheduler->run([
                fn() => $nested->run([
                    fn() => CurlMultiScheduler::exec($ch),
                    fn() => self::fail('Queued task should not start after a scheduler failure.'),
                ], concurrency: 1),
                function () use ($scheduler, $ch): void {
                    $multi = (new \ReflectionProperty($scheduler, 'multiHandle'))->getValue($scheduler);
                    curl_multi_remove_handle($multi, $ch);
                },
            ]);
            self::fail('Expected a batch failure.');
        } catch (\RuntimeException $ex) {
            self::assertSame('libcurl stopped with unfinished transfers.', $ex->getMessage());
        }
        self::assertSame([42], $scheduler->run([fn() => 42])->all());
        self::assertSame([43], $nested->run([fn() => 43])->all());
    }

    /**
     * Direct callers cannot yield a handle unless the scheduler owns the current Fiber.
     */
    public function testExecRequiresSchedulerOwnedFiber(): void
    {
        $exec = fn() => CurlMultiScheduler::exec(curl_init());
        $results = HttpClient::concurrent([fn() => (new \Fiber($exec))->start()]);
        self::assertInstanceOf(\LogicException::class, $results->getException(0));

        $this->expectException(\LogicException::class);
        $exec();
    }

    /**
     * Losing a recorded outcome must not produce a result that advertises a missing key.
     */
    public function testIncompleteBatchCannotReturnAResult(): void
    {
        $scheduler = new CurlMultiScheduler();
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('without an outcome for every task');
        $scheduler->run([
            fn() => null,
            function () use ($scheduler): void {
                (new \ReflectionProperty($scheduler, 'values'))->setValue($scheduler, []);
            },
        ]);
    }

    /**
     * Aborting releases the scheduler's Fibers; an external owner delays finally until release.
     */
    public function testAbortCleanupFollowsFiberLifetime(): void
    {
        $state = (object) ['cleaned' => [], 'retained' => null];
        $wait = static function (string $key) use ($state): void {
            if ($key === 'retained') {
                $state->retained = \Fiber::getCurrent();
            }
            try {
                CurlMultiScheduler::exec(curl_init('file://' . __FILE__));
            } finally {
                $state->cleaned[] = $key;
            }
        };
        $unsupported = $this->createMock(HttpHandlerInterface::class);
        try {
            HttpClient::concurrent([
                fn() => $wait('ordinary'),
                fn() => $wait('retained'),
                fn() => CurlMultiScheduler::assertConcurrentHandler($unsupported),
            ]);
            self::fail('Expected the unsupported handler to abort the batch.');
        } catch (\LogicException $ex) {
            self::assertStringContainsString(ConcurrentHttpHandlerInterface::class, $ex->getMessage());
        }

        self::assertSame(['ordinary'], $state->cleaned);
        self::assertTrue($state->retained->isSuspended());
        $state->retained = null;
        self::assertSame(['ordinary', 'retained'], $state->cleaned);
    }

    /**
     * MockHttpHandler and MockHttpClient work seamlessly inside HttpClient::concurrent().
     */
    public function testWorksWithMockHttpHandler(): void
    {
        $mock = MockHttpHandler::mock();
        $mock->mockMulti([
            "GET https://example.com/a" => MockResponse::json(["v" => "a"]),
            "GET https://example.com/b" => MockResponse::json(["v" => "b"]),
        ]);

        $client = new HttpClient("https://example.com");
        $results = HttpClient::concurrent([
            "a" => fn() => $client->get("/a")->getBody(),
            "b" => fn() => $client->get("/b")->getBody(),
        ]);

        $this->assertSame(["v" => "a"], $results->get("a"));
        $this->assertSame(["v" => "b"], $results->get("b"));

        MockHttpHandler::clearMock();

        $mockClient = new MockHttpClient("https://mock.test");
        $mockClient->addMockResponse("/c", MockResponse::json(["v" => "c"]));
        $mockResults = HttpClient::concurrent([
            "c" => fn() => $mockClient->get("/c")->getBody(),
        ]);
        $this->assertSame(["v" => "c"], $mockResults->get("c"));
    }

    /**
     * Direct Fiber::suspend() inside a task is captured as a LogicException without aborting siblings.
     */
    public function testUnexpectedFiberSuspendIsCaptured(): void
    {
        $client = $this->createClient();

        $results = HttpClient::concurrent([
            "bad" => function () {
                \Fiber::suspend("not-a-curl-handle");
            },
            "ok" => fn() => $client->get("/echo", ["id" => "ok"])->getBody()["query"]["id"],
        ]);

        $this->assertTrue($results->isFailed("bad"));
        $this->assertInstanceOf(\LogicException::class, $results->getException("bad"));
        $this->assertSame("ok", $results->get("ok"));
    }

    /**
     * User-created Fibers inside a task are not suspended by CurlMultiScheduler.
     */
    public function testUserCreatedFiberInsideTaskIsNotSuspended(): void
    {
        $client = $this->createClient();

        $results = HttpClient::concurrent([
            "userFiber" => function () use ($client) {
                $fiber = new \Fiber(fn() => $client->get("/echo", ["from" => "inner"])->getBody()["query"]["from"]);
                $fiber->start();
                $this->assertTrue($fiber->isTerminated());
                return $fiber->getReturn();
            },
            "normal" => fn() => $client->get("/echo", ["from" => "outer"])->getBody()["query"]["from"],
        ]);

        $this->assertSame("inner", $results->get("userFiber"));
        $this->assertSame("outer", $results->get("normal"));
    }

    /**
     * POST/PUT requests with bodies and keep-alive sequential requests before/after concurrent() work cleanly.
     */
    public function testKeepAliveAndRequestBodies(): void
    {
        $client = $this->createClient();
        $client->setDefaultHeader("Connection", "keep-alive");

        $before = $client->get("/echo", ["phase" => "before"]);
        $this->assertSame("before", $before->getBody()["query"]["phase"]);

        $results = HttpClient::concurrent([
            "post" => fn() => $client->post("/echo", ["name" => "alice"])->getBody(),
            "put" => fn() => $client->put("/echo", ["name" => "bob"])->getBody(),
        ]);

        $this->assertSame("POST", $results->get("post")["method"]);
        $this->assertSame(["name" => "alice"], $results->get("post")["body"]);
        $this->assertSame("PUT", $results->get("put")["method"]);
        $this->assertSame(["name" => "bob"], $results->get("put")["body"]);

        $after = $client->get("/echo", ["phase" => "after"]);
        $this->assertSame("after", $after->getBody()["query"]["phase"]);
    }

    /**
     * Reusing a CurlMultiScheduler instance across multiple run() calls does not leak state.
     */
    public function testSchedulerInstanceCanBeReused(): void
    {
        $scheduler = new CurlMultiScheduler();

        $first = $scheduler->run([
            "a" => fn() => 1,
            "fail" => fn() => throw new \RuntimeException("boom"),
        ]);
        $second = $scheduler->run([
            "b" => fn() => 2,
        ]);

        $this->assertCount(2, $first);
        $this->assertTrue($first->isFailed("fail"));

        $this->assertCount(1, $second);
        $this->assertFalse($second->has("a"));
        $this->assertFalse($second->has("fail"));
        $this->assertFalse($second->hasExceptions());
        $this->assertSame(["b" => 2], $second->all());
    }

    /**
     * Handlers that do not implement ConcurrentHttpHandlerInterface cause HttpClient::concurrent() to throw.
     */
    public function testNonConcurrentHandlerThrows(): void
    {
        $called = false;
        $handler = new class($called) implements HttpHandlerInterface {
            private bool $called;

            public function __construct(bool &$called)
            {
                $this->called = &$called;
            }

            public function send(HttpRequest $request): HttpResponse
            {
                $this->called = true;
                return new HttpResponse(200, [], "ok");
            }
        };

        $client = new HttpClient("http://0.0.0.0:8091", $handler);

        try {
            HttpClient::concurrent([
                "bad" => fn() => $client->get("/echo"),
            ]);
            $this->fail("Expected LogicException when using a non-concurrent HttpHandler.");
        } catch (\LogicException $ex) {
            $this->assertStringContainsString(ConcurrentHttpHandlerInterface::class, $ex->getMessage());
            $this->assertFalse($called, "Unsupported handler's send() should not have been invoked.");
        }
    }

    /**
     * Even if a task catches Throwable around the request, HttpClient::concurrent() still throws for unsupported handlers.
     */
    public function testNonConcurrentHandlerThrowsEvenWhenTaskCatchesThrowable(): void
    {
        $handler = new class implements HttpHandlerInterface {
            public function send(HttpRequest $request): HttpResponse
            {
                return new HttpResponse(200, [], "ok");
            }
        };

        $client = new HttpClient("http://0.0.0.0:8091", $handler);

        $this->expectException(\LogicException::class);
        HttpClient::concurrent([
            "swallowed" => function () use ($client) {
                try {
                    return $client->get("/echo");
                } catch (\Throwable $e) {
                    return "swallowed";
                }
            },
        ]);
    }

    /**
     * Custom handlers implementing ConcurrentHttpHandlerInterface are allowed in HttpClient::concurrent().
     */
    public function testCustomConcurrentHandlerIsAllowed(): void
    {
        $handler = new class implements ConcurrentHttpHandlerInterface {
            public function send(HttpRequest $request): HttpResponse
            {
                return new HttpResponse(200, ["Content-Type" => "application/json"], json_encode(["path" => $request->getUri()->getPath()]));
            }
        };

        $client = new HttpClient("https://example.test", $handler);
        $results = HttpClient::concurrent([
            "a" => fn() => $client->get("/one")->getBody(),
            "b" => fn() => $client->get("/two")->getBody(),
        ]);

        $this->assertSame(["path" => "/one"], $results->get("a"));
        $this->assertSame(["path" => "/two"], $results->get("b"));
    }
}
