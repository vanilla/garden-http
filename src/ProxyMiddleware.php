<?php
namespace Garden\Http;

use Slim\Psr7\Uri;

/**
 * Middleware to proxy requests through a proxy.
 */
final class ProxyMiddleware implements MiddlewareInterface {


    /**
     * @param string $proxyHostname The hostname of the proxy to use.
     * @param bool $downgradeScheme Whether to downgrade the scheme of the request from https to http.
     */
    public function __construct(protected string $proxyHostname, protected bool $downgradeScheme = true) { }

    /**
     * @inheritdoc
     */
    #[\Override]
    public function __invoke(HttpRequest $request, callable $next): HttpResponse
    {
        $this->alterRequest($request);
        return $next($request);
    }

    /**
     * Given a url, try to replace it's base url so it routes with the cluster router.
     *
     * @param string $url
     *
     * @return void
     */
    protected function alterRequest(HttpRequest $request): void
    {
        /** @var Uri $uri */
        $originalUri = $request->getUri();

        $uri = $originalUri;
        if ($this->downgradeScheme && $uri->getScheme() === "https") {
            $uri = $uri->withScheme("http");
        }

        $parsedProxy = parse_url("http://{$this->proxyHostname}");
        $proxyHost = $parsedProxy["host"] ?? $this->proxyHostname;
        $requestUri = $uri->withHost($proxyHost);
        if (isset($parsedProxy["port"])) {
            $requestUri = $requestUri->withPort($parsedProxy["port"]);
        }

        $request->setUrl((string)$requestUri);
        $request->setHeader("Host", $originalUri->getHost());
        $request->setProxiedToUri($originalUri);
    }
}
