<?php
/**
 * @copyright 2009-2026 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Http;

use Garden\Http\Scheduler\CurlMultiScheduler;
use Garden\SafeCurl\CurlHandler as SafeCurlHandle;
use Garden\SafeCurl\Exception\InvalidURLException;
use Garden\SafeCurl\SafeCurl;
use Garden\SafeCurl\UrlValidator;

/**
 * HTTP handler utilizing SafeCurl to protect against SSRF while supporting concurrent execution.
 */
final class SafeCurlHttpHandler extends CurlHandler
{
    /** @var bool Should location headers be followed? */
    private bool $followLocation = true;

    /** @var UrlValidator|null Optional custom URL validator. */
    private ?UrlValidator $urlValidator;

    /** @var bool Whether to include stack traces in error responses. */
    private bool $debug;

    /**
     * @param UrlValidator|null $urlValidator Optional custom URL validator for SafeCurl.
     * @param bool $debug Whether to include stack traces in error responses.
     */
    public function __construct(?UrlValidator $urlValidator = null, bool $debug = false)
    {
        $this->urlValidator = $urlValidator;
        $this->debug = $debug;
    }

    /**
     * Execute a curl handle using the SafeCurl wrapper.
     *
     * When running inside {@link HttpClient::concurrent()}, delegates cURL execution
     * to {@link CurlMultiScheduler::exec()} so requests run concurrently via `curl_multi`.
     *
     * @param \CurlHandle $ch The curl handle to execute.
     * @return string|false|HttpResponse Raw response string, false on transport failure, or an error {@link HttpResponse}.
     */
    #[\Override]
    protected function execCurl(\CurlHandle $ch): string|false|HttpResponse
    {
        $url = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $safeCurlHandle = new class($ch) extends SafeCurlHandle {
            private \CurlHandle $ch;

            public function __construct(\CurlHandle $ch)
            {
                parent::__construct($ch);
                $this->ch = $ch;
            }

            #[\Override]
            public function execute()
            {
                if (CurlMultiScheduler::isActive()) {
                    return CurlMultiScheduler::exec($this->ch);
                }

                return parent::execute();
            }
        };

        $safeCurl = new SafeCurl($safeCurlHandle, $this->urlValidator);
        $safeCurl->setFollowLocation($this->followLocation);

        try {
            $response = $safeCurl->execute($url);
        } catch (\Exception $e) {
            // SafeCurl validates URLs and redirects up front to prevent SSRF against internal services.
            // Whether an exception is thrown to the caller depends on the HttpClient configuration,
            // so handlers return an error HttpResponse rather than throwing directly.
            $responseBody = [
                "error" => array_filter([
                    // Make all URL validation exceptions return the same message to prevent leaking internal DNS records.
                    "message" =>
                        $e instanceof InvalidURLException
                            ? "Unable to resolve host."
                            : $e->getMessage(),
                    "code" => $e->getCode(),
                    "trace" => $this->debug ? $e->getTraceAsString() : null,
                ]),
            ];
            $responseJson = json_encode($responseBody);
            $response = new HttpResponse(500, ["content-type" => "application/json"], $responseJson === false ? '' : $responseJson);
        }

        if (is_string($response) || $response instanceof HttpResponse) {
            return $response;
        }
        return false;
    }

    /**
     * Decode a curl response and turn it into an {@link HttpResponse}.
     *
     * @param \CurlHandle $ch The curl handle.
     * @param string|false|HttpResponse $response Either a raw response or an already-constructed HttpResponse.
     * @return HttpResponse
     */
    #[\Override]
    protected function decodeCurlResponse(\CurlHandle $ch, string|false|HttpResponse $response): HttpResponse
    {
        if ($response instanceof HttpResponse) {
            return $response;
        }

        return parent::decodeCurlResponse($ch, $response);
    }

    /**
     * Set whether or not location headers should be followed.
     *
     * @param bool $followLocation
     */
    public function setFollowLocation(bool $followLocation): void
    {
        $this->followLocation = $followLocation;
    }

    /**
     * Get whether or not location headers should be followed.
     *
     * @return bool
     */
    public function getFollowLocation(): bool
    {
        return $this->followLocation;
    }

    /**
     * Set whether to include exception stack traces in error responses.
     *
     * @param bool $debug
     */
    public function setDebug(bool $debug): void
    {
        $this->debug = $debug;
    }

    /**
     * Get whether exception stack traces are included in error responses.
     *
     * @return bool
     */
    public function isDebug(): bool
    {
        return $this->debug;
    }
}
