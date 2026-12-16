<?php
declare(strict_types=1);

namespace SiteDoctor\Http;

final readonly class Response
{
    /**
     * @param array<string, string> $headers lowercase keys
     * @param array{valid_to:int}|null $cert
     * @param int|null $errno curl error number, null when the request did not fail in curl
     */
    public function __construct(
        public int $status,
        public array $headers = [],
        public string $body = '',
        public float $ttfb = 0.0,
        public int $bytes = 0,
        public string $finalUrl = '',
        public int $redirects = 0,
        public ?string $error = null,
        public ?array $cert = null,
        public ?int $errno = null,
    ) {
    }

    /**
     * Test helper. $extra keys: ttfb, bytes, finalUrl, redirects, error, cert, errno.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $extra
     */
    public static function make(int $status = 200, string $body = '', array $headers = [], array $extra = []): self
    {
        return new self(
            $status,
            array_change_key_case($headers, CASE_LOWER),
            $body,
            (float) ($extra['ttfb'] ?? 0.0),
            (int) ($extra['bytes'] ?? strlen($body)),
            (string) ($extra['finalUrl'] ?? ''),
            (int) ($extra['redirects'] ?? 0),
            $extra['error'] ?? null,
            $extra['cert'] ?? null,
            isset($extra['errno']) ? (int) $extra['errno'] : null,
        );
    }
}
