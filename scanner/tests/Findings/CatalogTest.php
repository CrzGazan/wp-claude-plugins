<?php

declare(strict_types=1);

namespace SiteDoctor\Tests\Findings;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SiteDoctor\Findings\Catalog;

final class CatalogTest extends TestCase
{
    private const PATH = __DIR__ . '/../../../shared/findings.json';

    private const EXPECTED = [
        'ssl_missing', 'ssl_expired', 'ssl_invalid', 'ssl_expiring_soon', 'hsts_missing',
        'security_headers_missing', 'exposed_readme', 'exposed_debug_log',
        'exposed_config_backup', 'exposed_git', 'uploads_listing',
        'users_exposed_rest', 'users_exposed_author', 'xmlrpc_open',
        'wp_version_visible',
        'wp_outdated_major', 'wp_outdated_minor',
        'slow_response', 'very_slow_response', 'html_heavy', 'too_many_requests',
        'images_large', 'no_compression', 'no_cache_headers',
        'noindex', 'robots_blocks_all', 'title_missing', 'meta_description_missing',
        'h1_missing', 'sitemap_missing', 'sitemap_not_checked', 'viewport_missing', 'broken_links',
        'site_error', 'php_errors_visible', 'mixed_content', 'redirect_chain',
        'plugin_updates_waiting',
        'many_plugin_updates_waiting',
        'theme_update_waiting',
        'php_security_only',
        'php_end_of_life',
        'core_auto_updates_off',
        'admin_username_exists',
        'too_many_admins',
        'file_editing_on',
        'debug_display_on',
        'inactive_plugins',
        'inactive_themes',
        'vulnerable_core',
        'vulnerable_plugin',
        'vulnerable_theme',
        'autoload_large',
        'autoload_very_large',
        'database_large',
        'no_object_cache',
        'cron_overdue',
        'php_errors_logged',
        'php_fatal_errors',
        'site_health_critical',
        'no_backup_plugin',
        'low_memory_limit',
        'low_disk_space',
        'search_engines_discouraged',
        'plain_permalinks',
    ];

    public function test_all_ids_unique(): void
    {
        $raw = json_decode(file_get_contents(self::PATH), true);
        $ids = array_column($raw, 'id');
        $this->assertSame(count($ids), count(array_unique($ids)));
    }

    public function test_every_entry_has_valid_area_and_severity(): void
    {
        foreach (Catalog::load(self::PATH)->all() as $e) {
            $this->assertContains($e['area'], ['security', 'updates', 'speed', 'seo', 'stability'], $e['id']);
            $this->assertContains($e['severity'], ['red', 'yellow'], $e['id']);
        }
    }

    public function test_every_text_field_non_empty_and_title_max_60(): void
    {
        foreach (Catalog::load(self::PATH)->all() as $e) {
            foreach (['title', 'meaning', 'fix'] as $f) {
                $this->assertIsString($e[$f], $e['id'] . ' ' . $f);
                $this->assertNotSame('', trim($e[$f]), $e['id'] . ' ' . $f);
            }
            $this->assertLessThanOrEqual(60, mb_strlen($e['title']), $e['id']);
        }
    }

    public function test_no_em_dash_anywhere(): void
    {
        $this->assertStringNotContainsString("\u{2014}", file_get_contents(self::PATH));
    }

    public function test_get_unknown_id_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Catalog::load(self::PATH)->get('nope');
    }

    public function test_expected_ids_present(): void
    {
        $ids = array_column(Catalog::load(self::PATH)->all(), 'id');
        $this->assertCount(65, self::EXPECTED);
        $this->assertEqualsCanonicalizing(self::EXPECTED, $ids);
    }

    public function test_area_and_severity_match_the_brief(): void
    {
        $expected = [
            'ssl_missing' => ['security', 'red'],
            'ssl_expired' => ['security', 'red'],
            'ssl_invalid' => ['security', 'red'],
            'ssl_expiring_soon' => ['security', 'yellow'],
            'hsts_missing' => ['security', 'yellow'],
            'security_headers_missing' => ['security', 'yellow'],
            'exposed_readme' => ['security', 'yellow'],
            'exposed_debug_log' => ['security', 'red'],
            'exposed_config_backup' => ['security', 'red'],
            'exposed_git' => ['security', 'red'],
            'uploads_listing' => ['security', 'yellow'],
            'users_exposed_rest' => ['security', 'yellow'],
            'users_exposed_author' => ['security', 'yellow'],
            'xmlrpc_open' => ['security', 'yellow'],
            'wp_version_visible' => ['security', 'yellow'],
            'wp_outdated_major' => ['updates', 'red'],
            'wp_outdated_minor' => ['updates', 'yellow'],
            'slow_response' => ['speed', 'yellow'],
            'very_slow_response' => ['speed', 'red'],
            'html_heavy' => ['speed', 'yellow'],
            'too_many_requests' => ['speed', 'yellow'],
            'images_large' => ['speed', 'yellow'],
            'no_compression' => ['speed', 'yellow'],
            'no_cache_headers' => ['speed', 'yellow'],
            'noindex' => ['seo', 'red'],
            'robots_blocks_all' => ['seo', 'red'],
            'title_missing' => ['seo', 'yellow'],
            'meta_description_missing' => ['seo', 'yellow'],
            'h1_missing' => ['seo', 'yellow'],
            'sitemap_missing' => ['seo', 'yellow'],
            'sitemap_not_checked' => ['seo', 'yellow'],
            'viewport_missing' => ['seo', 'yellow'],
            'broken_links' => ['seo', 'yellow'],
            'site_error' => ['stability', 'red'],
            'php_errors_visible' => ['stability', 'red'],
            'mixed_content' => ['stability', 'yellow'],
            'redirect_chain' => ['stability', 'yellow'],
            'plugin_updates_waiting' => ['updates', 'yellow'],
            'many_plugin_updates_waiting' => ['updates', 'red'],
            'theme_update_waiting' => ['updates', 'yellow'],
            'php_security_only' => ['updates', 'yellow'],
            'php_end_of_life' => ['updates', 'red'],
            'core_auto_updates_off' => ['updates', 'yellow'],
            'admin_username_exists' => ['security', 'yellow'],
            'too_many_admins' => ['security', 'yellow'],
            'file_editing_on' => ['security', 'yellow'],
            'debug_display_on' => ['security', 'red'],
            'inactive_plugins' => ['security', 'yellow'],
            'inactive_themes' => ['security', 'yellow'],
            'vulnerable_core' => ['security', 'red'],
            'vulnerable_plugin' => ['security', 'red'],
            'vulnerable_theme' => ['security', 'red'],
            'autoload_large' => ['speed', 'yellow'],
            'autoload_very_large' => ['speed', 'red'],
            'database_large' => ['speed', 'yellow'],
            'no_object_cache' => ['speed', 'yellow'],
            'cron_overdue' => ['speed', 'yellow'],
            'php_errors_logged' => ['stability', 'yellow'],
            'php_fatal_errors' => ['stability', 'red'],
            'site_health_critical' => ['stability', 'red'],
            'no_backup_plugin' => ['stability', 'yellow'],
            'low_memory_limit' => ['stability', 'yellow'],
            'low_disk_space' => ['stability', 'yellow'],
            'search_engines_discouraged' => ['seo', 'red'],
            'plain_permalinks' => ['seo', 'yellow'],
        ];
        $actual = [];
        foreach (Catalog::load(self::PATH)->all() as $e) {
            $actual[$e['id']] = [$e['area'], $e['severity']];
        }
        $this->assertSame($expected, $actual);
    }

    public function test_finding_meta_defaults_empty(): void
    {
        $this->assertSame([], (new \SiteDoctor\Findings\Finding('x'))->meta);
        $f = new \SiteDoctor\Findings\Finding('x', 'e', ['link' => 'https://a.test']);
        $this->assertSame(['link' => 'https://a.test'], $f->meta);
    }
}
