<?php
/**
 * @author Richard Flynn <richard.flynn@vanillaforums.com>
 * @copyright 2009-2026 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Http\Tests;

use Garden\Http\ConcurrentHttpHandlerInterface;
use Garden\Http\HttpClient;
use Garden\Http\HttpRequest;
use Garden\Http\HttpResponse;
use Garden\Http\SafeCurlHttpHandler;
use Garden\SafeCurl\UrlPartsList;
use Garden\SafeCurl\UrlValidator;
use PHPUnit\Framework\TestCase;

/**
 * Tests for {@link SafeCurlHttpHandler}.
 */
class SafeCurlHttpHandlerTest extends TestCase
{
    /**
     * Create a UrlValidator that allows requests to the local test server on 127.0.0.1:8091.
     */
    private function createLocalServerValidator(): UrlValidator
    {
        $blacklist = new UrlPartsList();
        $whitelist = new UrlPartsList();
        $whitelist->setSchemes(["http"]);
        $whitelist->setPorts([8091]);
        $whitelist->setIPs(["127.0.0.1"]);

        return new UrlValidator($blacklist, $whitelist);
    }

    /**
     * Provide test data for testNoExceptionThrown.
     *
     * @return string[][]
     */
    public static function provideTestNoExceptionThrownData(): array
    {
        return [
            "notUrl" => ["not-a-url"],
            "badIP" => ["http://0.0.0.0:123"],
            "someRandomUrl" => ["https://www.someurl.invalid.com"],
        ];
    }

    /**
     * Test that SafeCurlHttpHandler catches all SafeCurl exceptions and returns a 500 JSON response.
     *
     * @param string $url Url to direct the request to.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideTestNoExceptionThrownData')]
    public function testNoExceptionThrown(string $url): void
    {
        $request = new HttpRequest(HttpRequest::METHOD_POST, $url, "don't throw an error.");
        $safeCurl = new SafeCurlHttpHandler();

        $response = $safeCurl->send($request);
        $this->assertSame(500, $response->getStatusCode());
        $rawBody = json_decode($response->getRawBody(), true);
        $this->assertArrayHasKey("error", $rawBody);
        $this->assertSame("Unable to resolve host.", $rawBody["error"]["message"]);
        $this->assertArrayNotHasKey("trace", $rawBody["error"]);
    }

    /**
     * Verify SafeCurlHttpHandler implements ConcurrentHttpHandlerInterface.
     */
    public function testImplementsConcurrentHttpHandlerInterface(): void
    {
        $this->assertInstanceOf(ConcurrentHttpHandlerInterface::class, new SafeCurlHttpHandler());
    }

    /**
     * Verify SafeCurlHttpHandler executes multiple requests concurrently inside HttpClient::concurrent().
     */
    public function testConcurrentRequestsWithSafeCurlHandler(): void
    {
        $handler = new SafeCurlHttpHandler($this->createLocalServerValidator());
        $client = new HttpClient("http://127.0.0.1:8091", $handler);
        $client->setThrowExceptions(true);

        $start = microtime(true);
        $results = HttpClient::concurrent([
            "a" => fn() => $client->get("/delay/200", ["id" => "a"]),
            "b" => fn() => $client->get("/delay/200", ["id" => "b"]),
            "c" => fn() => $client->get("/delay/200", ["id" => "c"]),
            "d" => fn() => $client->get("/delay/200", ["id" => "d"]),
        ]);
        $elapsedMs = (microtime(true) - $start) * 1000;

        $this->assertFalse($results->hasExceptions());
        $this->assertLessThan(650, $elapsedMs, "Expected 4x 200ms SafeCurl requests to overlap concurrently (took {$elapsedMs}ms).");

        foreach (["a", "b", "c", "d"] as $key) {
            $response = $results->get($key);
            $this->assertInstanceOf(HttpResponse::class, $response);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame($key, $response->getBody()["query"]["id"]);
        }
    }

    /**
     * Verify SafeCurlHttpHandler follows redirects concurrently when followLocation is enabled,
     * and does not follow them when disabled.
     */
    public function testFollowLocationConcurrently(): void
    {
        $handler = new SafeCurlHttpHandler($this->createLocalServerValidator());
        $this->assertTrue($handler->getFollowLocation());

        $client = new HttpClient("http://127.0.0.1:8091", $handler);
        $client->setThrowExceptions(false);

        $results = HttpClient::concurrent([
            "followed" => fn() => $client->get("/redirect", ["to" => "http://127.0.0.1:8091/echo?ok=1"]),
        ]);
        $this->assertSame(200, $results->get("followed")->getStatusCode());
        $this->assertSame("1", $results->get("followed")->getBody()["query"]["ok"]);

        $handler->setFollowLocation(false);
        $this->assertFalse($handler->getFollowLocation());

        $noFollow = HttpClient::concurrent([
            "notFollowed" => fn() => $client->get("/redirect", ["to" => "http://127.0.0.1:8091/echo?ok=1"]),
        ]);
        $this->assertSame(302, $noFollow->get("notFollowed")->getStatusCode());
    }

    /**
     * Blocked URLs in concurrent mode return 500 JSON responses without aborting sibling tasks.
     */
    public function testBlockedUrlDoesNotAbortSiblingsConcurrently(): void
    {
        $defaultHandler = new SafeCurlHttpHandler();
        $blockedClient = new HttpClient("http://0.0.0.0:123", $defaultHandler);
        $blockedClient->setThrowExceptions(false);

        $localHandler = new SafeCurlHttpHandler($this->createLocalServerValidator());
        $localClient = new HttpClient("http://127.0.0.1:8091", $localHandler);

        $results = HttpClient::concurrent([
            "blocked" => fn() => $blockedClient->get("/secret"),
            "allowed" => fn() => $localClient->get("/echo", ["ok" => "yes"]),
        ]);

        $this->assertFalse($results->hasExceptions());
        $this->assertSame(500, $results->get("blocked")->getStatusCode());
        $this->assertSame("Unable to resolve host.", $results->get("blocked")->getBody()["error"]["message"]);
        $this->assertSame(200, $results->get("allowed")->getStatusCode());
        $this->assertSame("yes", $results->get("allowed")->getBody()["query"]["ok"]);
    }
}
