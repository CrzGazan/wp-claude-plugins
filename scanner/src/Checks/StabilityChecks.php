<?php
declare(strict_types=1);

namespace SiteDoctor\Checks;

use SiteDoctor\Findings\Finding;
use SiteDoctor\SiteContext;

final class StabilityChecks implements CheckInterface
{
    private string $status = 'not_checked';

    public function area(): string
    {
        return 'stability';
    }

    public function needsWordPress(): bool
    {
        return false;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function run(SiteContext $ctx): array
    {
        $this->status = 'not_checked';
        $home = $ctx->home();
        if ($home->error !== null || $home->status === 0) {
            return [];
        }
        $this->status = 'checked';
        $f = [];
        if ($home->status !== 200) {
            $f[] = new Finding('site_error', (string) $home->status);
        }

        $body = preg_replace('#(<(script|style)\b[^>]*>).*?(</\2\s*>)#is', '$1$3', $home->body) ?? $home->body;
        $body = preg_replace('#(<(pre|code)\b[^>]*>).*?(</\2\s*>)#is', '$1$3', $body) ?? $body;
        $body = preg_replace('/<!--.*?-->/s', '', $body) ?? $body;
        // PHP's own format: "<b>Warning</b>: text in <b>/path/file.php</b> on line <b>12</b>" or "file.php:12".
        $php = '/\b(Fatal error|Warning|Parse error|Notice|Deprecated)(?:<\/b>)?:\s.{0,500}?\sin\s(?:<b>)?\S+\.php(?:<\/b>)?(?:\son line\s(?:<b>)?\d+|:\d+)/is';
        if (preg_match($php, $body) === 1) {
            $f[] = new Finding('php_errors_visible');
        }

        if (str_starts_with(strtolower($ctx->baseUrl()), 'https://')) {
            $re = '/<(?:script|img|iframe)\b[^>]*?\bsrc\s*=\s*["\']?http:\/\/([^"\'\s>]+)/i';
            $re2 = '/<link\b(?=[^>]*\brel\s*=\s*["\']?stylesheet)[^>]*?\bhref\s*=\s*["\']?http:\/\/([^"\'\s>]+)/i';
            if (preg_match($re, $body, $m) === 1 || preg_match($re2, $body, $m) === 1) {
                $f[] = new Finding('mixed_content', 'http://' . $m[1]);
            }
        }

        if ($home->redirects > 2) {
            $f[] = new Finding('redirect_chain', (string) $home->redirects . ' redirects');
        }
        return $f;
    }
}
