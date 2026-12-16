<?php
declare(strict_types=1);

namespace SiteDoctor\Http;

interface FetcherInterface
{
    /**
     * $stayOn null: follow redirects anywhere (home page). A host list: a probe.
     * A probe only follows redirects to those hosts (else error offsite_redirect)
     * and its body is capped at 64 KB.
     *
     * @param list<string>|null $stayOn
     */
    public function get(string $url, ?array $stayOn = null): Response;

    /** @param list<string>|null $stayOn see get() */
    public function head(string $url, ?array $stayOn = null): Response;

    public function post(string $url, string $body, string $contentType): Response;

    /**
     * Read the TLS certificate of an https URL with certificate checks turned off.
     * Counts as one request. Null when no TLS handshake was possible.
     *
     * @return array{valid_to:?int}|null
     */
    public function certInfo(string $url): ?array;

    /** Number of requests made so far. */
    public function count(): int;
}
