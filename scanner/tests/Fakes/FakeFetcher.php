<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Fakes;

use SiteDoctor\Http\FetcherInterface;
use SiteDoctor\Http\Response;

final class FakeFetcher implements FetcherInterface
{
    /** @var list<string> */
    private array $requested = [];

    /**
     * @param array<string, Response> $routes keys like "GET https://x/path"
     * @param array<string, array{valid_to:?int}|null> $certs keyed by url
     */
    public function __construct(private array $routes = [], private array $certs = [])
    {
    }

    /** @var list<string> every GET address as it was sent */
    public array $rawUrls = [];

    /** @var array<string, list<string>|null> last stayOn list per "METHOD url" */
    private array $stayOn = [];

    /** @var array<string, array<string, string>> last headers per "GET url" */
    private array $headers = [];

    public function get(string $url, ?array $stayOn = null, array $headers = []): Response
    {
        $this->rawUrls[] = $url;
        $url = preg_replace('/[?&]sdr=[0-9a-f]+$/', '', $url); // the random part of ConnectorClient
        $this->stayOn['GET ' . $url] = $stayOn;
        $this->headers['GET ' . $url] = $headers;
        return $this->handle('GET', $url);
    }

    public function head(string $url, ?array $stayOn = null): Response
    {
        $this->stayOn['HEAD ' . $url] = $stayOn;
        return $this->handle('HEAD', $url);
    }

    /** @return array<string, string> */
    public function headersFor(string $key): array
    {
        return $this->headers[$key] ?? [];
    }

    /** @return list<string>|null */
    public function stayOnFor(string $key): ?array
    {
        return $this->stayOn[$key] ?? null;
    }

    public function post(string $url, string $body, string $contentType): Response
    {
        return $this->handle('POST', $url);
    }

    public function certInfo(string $url): ?array
    {
        $this->requested[] = 'CERT ' . $url;
        return $this->certs[$url] ?? null;
    }

    public function count(): int
    {
        return count($this->requested);
    }

    /** @return list<string> "METHOD url" strings in request order */
    public function requested(): array
    {
        return $this->requested;
    }

    private function handle(string $method, string $url): Response
    {
        $key = $method . ' ' . $url;
        $this->requested[] = $key;
        return $this->routes[$key] ?? Response::make(404);
    }
}
