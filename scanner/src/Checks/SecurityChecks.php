<?php
declare(strict_types=1);

namespace SiteDoctor\Checks;

use SiteDoctor\Findings\Finding;
use SiteDoctor\SiteContext;

final class SecurityChecks implements CheckInterface
{
    private const XMLRPC_BODY = '<?xml version="1.0"?><methodCall><methodName>system.listMethods</methodName><params></params></methodCall>';
    private const CONFIG_BACKUPS = ['/wp-config.php.bak', '/wp-config.php~', '/wp-config.bak', '/wp-config.old', '/.wp-config.php.swp'];

    /** @var callable */
    private $now;

    public function __construct(?callable $now = null)
    {
        $this->now = $now ?? 'time';
    }

    public function area(): string
    {
        return 'security';
    }

    public function needsWordPress(): bool
    {
        return false;
    }

    public function status(): string
    {
        return 'partial';
    }

    public function run(SiteContext $ctx): array
    {
        $f = [];
        $home = $ctx->home();
        $https = str_starts_with($ctx->baseUrl(), 'https://');

        $tlsError = $home->error !== null && preg_match('/ssl|tls|certificate/i', $home->error) === 1;
        if (!$https || $tlsError) {
            $f[] = new Finding('ssl_missing');
        } elseif ($home->error === null && $home->cert !== null) {
            $now = (int) ($this->now)();
            $to = $home->cert['valid_to'];
            if ($to < $now) {
                $f[] = new Finding('ssl_expired', gmdate('Y-m-d', $to));
            } elseif ($to < $now + 30 * 86400) {
                $f[] = new Finding('ssl_expiring_soon', gmdate('Y-m-d', $to));
            }
        }

        $headersUsable = $home->error === null && $home->status < 400;
        if ($headersUsable && $https && !isset($home->headers['strict-transport-security'])) {
            $f[] = new Finding('hsts_missing');
        }
        $missing = [];
        if (!isset($home->headers['x-content-type-options'])) {
            $missing[] = 'x-content-type-options';
        }
        if (!isset($home->headers['referrer-policy'])) {
            $missing[] = 'referrer-policy';
        }
        $csp = $home->headers['content-security-policy'] ?? '';
        if (!isset($home->headers['x-frame-options']) && !str_contains(strtolower($csp), 'frame-ancestors')) {
            $missing[] = 'x-frame-options';
        }
        if ($headersUsable && $missing) {
            $f[] = new Finding('security_headers_missing', implode(', ', $missing));
        }

        $git = $ctx->fetch('/.git/HEAD');
        if ($git->status === 200 && str_starts_with($git->body, 'ref:')) {
            $f[] = new Finding('exposed_git', '/.git/HEAD');
        }

        if (!$ctx->isWordPress()) {
            return $f;
        }

        $r = $ctx->fetch('/readme.html');
        if ($r->status === 200 && str_contains($r->body, 'WordPress')
            && (str_contains($r->body, 'Version') || str_contains($r->body, 'wp-readme'))) {
            $f[] = new Finding('exposed_readme', '/readme.html');
        }
        $r = $ctx->fetch('/wp-content/debug.log');
        if ($r->status === 200 && str_contains($r->body, 'PHP ')) {
            $f[] = new Finding('exposed_debug_log', '/wp-content/debug.log');
        }
        foreach (self::CONFIG_BACKUPS as $p) {
            $r = $ctx->fetch($p);
            if ($r->status === 200 && str_contains($r->body, 'DB_')) {
                $f[] = new Finding('exposed_config_backup', $p);
                break;
            }
        }
        $r = $ctx->fetch('/wp-content/uploads/');
        if ($r->status === 200 && str_contains($r->body, 'Index of')) {
            $f[] = new Finding('uploads_listing', '/wp-content/uploads/');
        }

        $r = $ctx->fetch('/wp-json/wp/v2/users');
        $users = $r->status === 200 ? json_decode($r->body, true) : null;
        if (is_array($users) && $users !== [] && array_is_list($users) && is_array($users[0])
            && (isset($users[0]['id']) || isset($users[0]['slug']))) {
            $f[] = new Finding('users_exposed_rest', '/wp-json/wp/v2/users');
        }
        $r = $ctx->fetch('/?author=1');
        $fh = strtolower((string) parse_url($r->finalUrl, PHP_URL_HOST));
        $bh = strtolower((string) parse_url($ctx->baseUrl(), PHP_URL_HOST));
        $fp = (string) parse_url($r->finalUrl, PHP_URL_PATH);
        if ($r->redirects > 0 && $fh !== '' && $fh === $bh && str_contains($fp, '/author/')) {
            $f[] = new Finding('users_exposed_author', $r->finalUrl);
        }

        $x = $this->xmlrpc($ctx);
        if ($x) {
            $f[] = new Finding('xmlrpc_open', '/xmlrpc.php');
        }

        $v = \SiteDoctor\WpVersion::fromHtml($ctx->html());
        if ($v !== null) {
            $f[] = new Finding('wp_version_visible', $v);
        }
        return $f;
    }

    private function xmlrpc(SiteContext $ctx): bool
    {
        $r = $ctx->post('/xmlrpc.php', self::XMLRPC_BODY, 'text/xml');
        return $r->status === 200 && str_contains($r->body, '<methodResponse>') && !str_contains($r->body, '<fault>');
    }
}
