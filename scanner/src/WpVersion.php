<?php
declare(strict_types=1);

namespace SiteDoctor;

final class WpVersion
{
    /** Version from the generator meta tag, in either attribute order. */
    public static function fromHtml(string $html): ?string
    {
        if (preg_match_all('/<meta\b[^>]*>/i', $html, $tags) === 0) {
            return null;
        }
        foreach ($tags[0] as $tag) {
            if (preg_match('/\bname\s*=\s*["\']generator["\']/i', $tag)
                && preg_match('/\bcontent\s*=\s*["\']WordPress\s+(\d+(?:\.\d+)+)/i', $tag, $m)) {
                return $m[1];
            }
        }
        return null;
    }
}
