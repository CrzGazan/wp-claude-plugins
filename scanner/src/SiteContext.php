<?php
declare(strict_types=1);

namespace SiteDoctor;

use SiteDoctor\Http\FetcherInterface;
use SiteDoctor\Http\Response;

final class SiteContext
{
    /** @var array<string, Response> */
    private array $gets = [];
    /** @var array<string, Response> */
    private array $heads = [];
    private ?bool $isWp = null;
    private string $base;
    /** @var list<string> the scanned host and its www twin */
    private array $hosts;

    public function __construct(string $baseUrl, private FetcherInterface $fetcher)
    {
        $this->base = rtrim($baseUrl, '/');
        $host = strtolower((string) parse_url($this->base, PHP_URL_HOST));
        $twin = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.' . $host;
        $this->hosts = [$host, $twin];
    }

    public function baseUrl(): string
    {
        return $this->base;
    }

    /** The home page may redirect anywhere, like a browser. */
    public function home(): Response
    {
        return $this->gets['/'] ??= $this->fetcher->get($this->base . '/');
    }

    /** Probes stay on the scanned host and its www twin. */
    public function fetch(string $path): Response
    {
        if ($path === '/') {
            return $this->home();
        }
        return $this->gets[$path] ??= $this->fetcher->get($this->base . $path, $this->hosts);
    }

    public function head(string $path): Response
    {
        return $this->heads[$path] ??= $this->fetcher->head($this->base . $path, $this->hosts);
    }

    public function post(string $path, string $body, string $contentType): Response
    {
        return $this->fetcher->post($this->base . $path, $body, $contentType);
    }

    public function html(): string
    {
        return $this->home()->body;
    }

    public function isWordPress(): bool
    {
        if ($this->isWp !== null) {
            return $this->isWp;
        }
        $html = $this->html();
        if (str_contains($html, '/wp-content/') || str_contains($html, '/wp-includes/')) {
            return $this->isWp = true;
        }
        $r = $this->fetch('/wp-json/');
        if ($r->status !== 200 || $r->error !== null) {
            return $this->isWp = false;
        }
        $json = json_decode($r->body, true);
        if (is_array($json)) {
            return $this->isWp = isset($json['namespaces']);
        }
        // The REST index is often larger than the probe cap, so the JSON may be cut off.
        $body = ltrim($r->body);
        return $this->isWp = str_starts_with($body, '{') && str_contains($body, '"namespaces"')
            && (str_contains($body, '"wp\\/v2"') || str_contains($body, '"wp/v2"'));
    }
}
