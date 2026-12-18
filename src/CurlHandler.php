<?php
/**
 * @author Todd Burry <todd@vanillaforums.com>
 * @copyright 2009-2019 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Http;

use Garden\Http\Scheduler\CurlMultiScheduler;

/**
 * A handler that uses cURL to send the request.
 */
class CurlHandler implements ConcurrentHttpHandlerInterface {
    /** cURL handle to be (re)used. */
    protected ?\CurlHandle $curl = null;

    /**
     * Gets a cURL handle for this request.
     *
     * @param HttpRequest $request
     * @return \CurlHandle Returns a cURL handle ready to be configured.
     */
    protected function getCurlHandle(HttpRequest $request): \CurlHandle {
        if (CurlMultiScheduler::isActive()) {
            return $this->initCurlHandle();
        }

        if ($this->curl === null || !$request->hasHeader('connection') || strcasecmp($request->getHeader('connection'), 'close') === 0) {
            // We have a reusable curl instance, but this request doesn't want to be shared. Discard it and make a new one.
            $this->curl = $this->initCurlHandle();
        }

        return $this->curl;
    }

    /**
     * Initialize a new cURL handle.
     *
     * @return \CurlHandle Returns the new handle.
     * @throws \RuntimeException If cURL initialization fails.
     */
    private function initCurlHandle(): \CurlHandle {
        $handle = curl_init();
        if ($handle === false) {
            throw new \RuntimeException('Failed to initialize cURL handle.');
        }
        return $handle;
    }

    /**
     * Create the cURL handle that represents this request.
     *
     * @param HttpRequest $request The request to create the cURL handle for.
     * @return \CurlHandle Returns the cURL handle.
     * @see curl_init(), curl_setopt(), curl_exec()
     */
    protected function createCurl(HttpRequest $request): \CurlHandle {
        $ch = $this->getCurlHandle($request);

        // Add the body first so we can calculate a content length.
        $body = '';
        if ($request->getMethod() === HttpRequest::METHOD_HEAD) {
            curl_setopt($ch, CURLOPT_NOBODY, true);
        } elseif ($request->getMethod() !== HttpRequest::METHOD_GET) {
            /**
             * @psalm-suppress TaintedHeader
             * HTTP client sends the caller-supplied request method by design.
             */
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $request->getMethod());

            $body = $this->makeCurlBody($request);
            if ($body !== false && $body !== '' && $body !== []) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
        }

        // Encode the headers.
        $headers = [];
        foreach ($request->getHeaders() as $key => $values) {
            foreach ($values as $line) {
                $headers[] = "$key: $line";
            }
        }

        if (is_string($body) && !$request->hasHeader('Content-Length')) {
            $headers[] = 'Content-Length: '.strlen($body);
        }

        if (!$request->hasHeader('Expect')) {
            $headers[] = 'Expect:';
        }

        curl_setopt(
            $ch,
            CURLOPT_HTTP_VERSION,
            $request->getProtocolVersion() == '1.0' ? CURL_HTTP_VERSION_1_0 : CURL_HTTP_VERSION_1_1
        );

        /**
         * @psalm-suppress TaintedSSRF
         * @psalm-suppress TaintedFile
         * HTTP client fetches caller-supplied URLs by design.
         */
        curl_setopt($ch, CURLOPT_URL, $request->getUrl());
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $request->getTimeout());
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $request->getConnectTimeout());
        curl_setopt($ch, CURLOPT_MAXREDIRS, 10);
        /**
         * @psalm-suppress TaintedHeader
         * HTTP client sends caller-supplied headers by design.
         */
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $request->getVerifyPeer());
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $request->getVerifyPeer() ? 2 : 0);
        curl_setopt($ch, CURLOPT_ENCODING, ''); //"utf-8");
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);

        if (!empty($request->getAuth())) {
            curl_setopt($ch, CURLOPT_USERPWD, $request->getAuth()[0].":".((empty($request->getAuth()[1])) ? "" : $request->getAuth()[1]));
        }

        return $ch;
    }

    /**
     * Convert the request body into a format suitable to be passed to curl.
     *
     * @param HttpRequest $request The request to turn into the cURL body.
     * @return array|false|string Returns the curl body.
     */
    protected function makeCurlBody(HttpRequest $request) {
        $body = $request->getBody();

        if (is_string($body)) {
            return $body;
        }

        $contentType = $request->getHeader('Content-Type');
        if (stripos($contentType, 'application/json') === 0) {
            $body = json_encode($body);
        }

        return $body;
    }

    /**
     * Execute a curl handle.
     *
     * This method just calls `curl_exec()` and returns the result. It is meant to stay this way for easier subclassing.
     *
     * @param \CurlHandle $ch The curl handle to execute.
     * @return string|false|HttpResponse Returns the raw response string, false on transport failure,
     * or an error {@link HttpResponse} constructed by a subclass handler.
     */
    protected function execCurl(\CurlHandle $ch): string|false|HttpResponse {
        if (CurlMultiScheduler::isActive()) {
            return CurlMultiScheduler::exec($ch);
        }

        $result = curl_exec($ch);
        return is_string($result) ? $result : false;
    }

    /**
     * Closes the cURL handle.
     */
    public function closeConnection(): void {
        $this->curl = null;
    }

    /**
     * Decode a curl response and turn it into an {@link HttpResponse}.
     *
     * @param \CurlHandle $ch The curl handle.
     * @param string|false|HttpResponse $response Either a raw response or an already-constructed HttpResponse.
     * @return HttpResponse
     */
    protected function decodeCurlResponse(\CurlHandle $ch, string|false|HttpResponse $response): HttpResponse {
        if ($response instanceof HttpResponse) {
            return $response;
        }

        // Split the full response into its headers and body
        $info = curl_getinfo($ch);
        $code = $info["http_code"];
        if (is_string($response) && $response !== '') {
            $header_size = $info["header_size"];
            $rawHeaders = substr($response, 0, $header_size);
            $status = null;
            $rawBody = substr($response, $header_size);
        } else {
            $status = $code;
            $rawHeaders = [];
            $rawBody = curl_error($ch);
        }

        $result = new HttpResponse($status, $rawHeaders, $rawBody);

        return $result;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function send(HttpRequest $request): HttpResponse {
        $ch = $this->createCurl($request);
        $curlResponse = $this->execCurl($ch);
        $response = $this->decodeCurlResponse($ch, $curlResponse);
        $response->setRequest($request);
        $request->setResponse($response);

        if ($ch === $this->curl && (
            !$request->hasHeader('connection')
            || strcasecmp($request->getHeader('connection'), 'close') === 0
            || strcasecmp($response->getHeader('connection'), 'close') === 0
        )) {
            $this->closeConnection();
        }

        return $response;
    }
}
