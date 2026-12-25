<?php
declare(strict_types=1);

namespace SiteDoctor\Http;

/**
 * Finds "checking your browser" pages that a firewall sends instead of the real page.
 * Such a page says nothing about the site, so it must never be graded.
 */
final class CheckPage
{
    /** Loose words such as "captcha" count only on a small page. */
    private const SMALL_BYTES = 20480;
    /** A check page has almost no text of its own. */
    private const SHORT_TEXT = 600;

    /** Marks that exist only on check pages. */
    private const MARKS = [
        'wsidchk',                 // Imunify360
        '/.well-known/sgcaptcha',  // SiteGround
        'incapsula incident id',   // Imperva Incapsula
    ];

    /** The whole title must match, so an article about these pages is not caught. */
    private const TITLE = '/^(?:just a moment|one moment,? please|please wait|checking your browser(?: before accessing .{1,200})?'
        . '|attention required! \| cloudflare|ddos-guard|you are being redirected)[\s.\x{2026}]*$/iu';

    /** Sentences that count only when the page has little other text. */
    private const SENTENCES = [
        'checking your browser before accessing',
        'please wait while your request is being verified',
        'checking if the site connection is secure',
    ];

    public static function is(Response $r): bool
    {
        if (strtolower($r->headers['cf-mitigated'] ?? '') === 'challenge') {
            return true;
        }
        $body = $r->body;
        if ($body === '' || str_starts_with(ltrim($body), '{')) {
            return false; // empty, or JSON: a plugin named "captcha" in a report is no check page
        }
        foreach (self::MARKS as $mark) {
            if (stripos($body, $mark) !== false) {
                return true;
            }
        }
        if (preg_match('/<title\b[^>]*>(.*?)<\/title>/is', $body, $m) === 1
            && preg_match(self::TITLE, self::plain($m[1])) === 1) {
            return true;
        }
        if (strlen($body) >= self::SMALL_BYTES) {
            return false;
        }
        if (stripos($body, 'cf-challenge') !== false || stripos($body, 'captcha') !== false) {
            return true;
        }
        $text = self::plain(preg_replace('/<(script|style|title|noscript)\b.*?<\/\1>/is', ' ', $body) ?? '');
        if (mb_strlen($text) >= self::SHORT_TEXT) {
            return false;
        }
        foreach (self::SENTENCES as $sentence) {
            if (stripos($text, $sentence) !== false) {
                return true;
            }
        }
        // Incapsula also adds its script to real pages. Alone on an empty page it is the check.
        return $text === '' && stripos($body, '_Incapsula_Resource') !== false;
    }

    private static function plain(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = mb_scrub($text, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }
}
