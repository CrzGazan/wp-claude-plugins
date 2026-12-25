<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Deep;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Deep\InsideChecks;
use SiteDoctor\Deep\InsideReport;
use SiteDoctor\Findings\Catalog;
use SiteDoctor\Http\Response;
use SiteDoctor\Tests\Fakes\FakeFetcher;
use SiteDoctor\WpLatest;

final class InsideChecksTest extends TestCase
{
    private string $cache;
    private const NOW = 1797422400; // 2026-12-16 12:00 UTC

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir() . '/sd-inside-' . bin2hex(random_bytes(4)) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->cache);
    }

    private function checks(?string $latest = '6.7.1'): InsideChecks
    {
        $routes = [];
        if ($latest !== null) {
            $routes['GET https://api.wordpress.org/core/version-check/1.7/']
                = Response::make(200, json_encode(['offers' => [['current' => $latest]]]));
        }
        return new InsideChecks(new WpLatest(new FakeFetcher($routes), $this->cache), fn () => self::NOW);
    }

    /** Base report: a clean, healthy site on PHP 8.4. */
    private function base(): array
    {
        $d = InsideReportTest::sample();
        $d['php']['version'] = '8.4.1';
        $d['wp']['core_auto_updates'] = 'minor';
        $d['plugins'] = [['slug' => 'akismet', 'name' => 'Akismet', 'version' => '5.3', 'active' => true, 'update' => null]];
        $d['themes']['inactive'] = [];
        $d['flags']['file_edit_disabled'] = true;
        $d['db']['autoload_kb'] = 500;
        $d['db']['size_mb'] = 100;
        $d['errors'] = ['fatal' => 0, 'warning' => 0, 'notice' => 0, 'deprecated' => 0];
        $d['site_health'] = [['test' => 'php_version', 'status' => 'good']];
        $d['disk_free_mb'] = 20480;
        return $d;
    }

    /** @param callable(array):array|null $mut */
    private function ids(?callable $mut = null, ?string $latest = '6.7.1'): array
    {
        $d = $this->base();
        if ($mut !== null) {
            $d = $mut($d);
        }
        $out = $this->checks($latest)->run(InsideReport::fromArray($d));
        return array_map(fn ($f) => $f->id, $out['findings']);
    }

    private function findings(callable $mut): array
    {
        $out = $this->checks()->run(InsideReport::fromArray($mut($this->base())));
        $by = [];
        foreach ($out['findings'] as $f) {
            $by[$f->id] = $f;
        }
        return $by;
    }

    private function plugins(int $total, int $updates, int $inactive = 0): array
    {
        $p = [];
        for ($i = 0; $i < $total; $i++) {
            $p[] = ['slug' => "p$i", 'name' => "P$i", 'version' => '1', 'active' => $i >= $inactive,
                'update' => $i < $updates ? '2' : null];
        }
        return $p;
    }

    public function test_clean_site_has_no_findings(): void
    {
        $this->assertSame([], $this->ids());
    }

    public function test_plugin_updates_waiting(): void
    {
        $f = $this->findings(function ($d) { $d['plugins'] = $this->plugins(6, 2); return $d; });
        $this->assertSame(['plugin_updates_waiting'], array_keys($f));
        $this->assertSame('p0, p1', $f['plugin_updates_waiting']->evidence);
        $this->assertSame([], $this->ids(function ($d) { $d['plugins'] = $this->plugins(3, 0); return $d; }));
    }

    public function test_many_plugin_updates_waiting(): void
    {
        $f = $this->findings(function ($d) { $d['plugins'] = $this->plugins(8, 6); return $d; });
        $this->assertSame(['many_plugin_updates_waiting'], array_keys($f));
        $this->assertSame('6 plugin updates waiting: p0, p1, p2, p3, p4', $f['many_plugin_updates_waiting']->evidence);
        $this->assertContains('plugin_updates_waiting', $this->ids(function ($d) { $d['plugins'] = $this->plugins(5, 4); return $d; }));
        $this->assertContains('many_plugin_updates_waiting', $this->ids(function ($d) { $d['plugins'] = $this->plugins(5, 5); return $d; }));
    }

    public function test_theme_update_waiting(): void
    {
        $this->assertSame(['theme_update_waiting'], $this->ids(function ($d) { $d['themes']['active']['update'] = '5.0'; return $d; }));
        $this->assertSame([], $this->ids(function ($d) { $d['themes']['active']['update'] = null; return $d; }));
    }

    public function test_php_security_only(): void
    {
        $f = $this->findings(function ($d) { $d['php']['version'] = '8.2.10'; return $d; });
        $this->assertSame(['php_security_only'], array_keys($f));
        $this->assertSame('8.2.10', $f['php_security_only']->evidence);
        $this->assertSame('31 December 2026', $f['php_security_only']->meta['date']);
        $this->assertNotContains('php_security_only', $this->ids());
    }

    public function test_php_end_of_life(): void
    {
        $this->assertSame(['php_end_of_life'], $this->ids(function ($d) { $d['php']['version'] = '8.1.2'; return $d; }));
        $this->assertSame(['php_end_of_life'], $this->ids(function ($d) { $d['php']['version'] = '7.3.0'; return $d; }));
    }

    public function test_core_auto_updates_off(): void
    {
        $this->assertSame(['core_auto_updates_off'], $this->ids(function ($d) { $d['wp']['core_auto_updates'] = 'off'; return $d; }));
        $this->assertSame([], $this->ids(function ($d) { $d['wp']['core_auto_updates'] = 'all'; return $d; }));
    }

    public function test_wp_outdated_minor(): void
    {
        $f = $this->findings(function ($d) { $d['wp']['version'] = '6.7.0'; return $d; });
        $this->assertSame(['wp_outdated_minor'], array_keys($f));
        $this->assertSame('6.7.0 (latest 6.7.1)', $f['wp_outdated_minor']->evidence);
        $this->assertSame([], $this->ids(function ($d) { $d['wp']['version'] = '6.7.1'; return $d; }));
    }

    public function test_wp_outdated_major(): void
    {
        $this->assertSame(['wp_outdated_major'], $this->ids(function ($d) { $d['wp']['version'] = '6.4.3'; return $d; }));
    }

    public function test_wp_version_with_suffix_is_skipped(): void
    {
        $this->assertSame([], $this->ids(function ($d) { $d['wp']['version'] = '6.4.3-beta'; return $d; }));
    }

    public function test_php_version_with_distro_suffix(): void
    {
        $this->assertSame(['php_security_only'], $this->ids(function ($d) { $d['php']['version'] = '8.2.10-1ubuntu'; return $d; }));
    }

    public function test_wp_version_unknown_latest_gives_nothing(): void
    {
        $this->assertSame([], $this->ids(function ($d) { $d['wp']['version'] = '5.0'; return $d; }, null));
    }

    public function test_admin_username_exists(): void
    {
        $this->assertSame(['admin_username_exists'], $this->ids(function ($d) { $d['users']['admin_login_exists'] = true; return $d; }));
    }

    public function test_too_many_admins(): void
    {
        $f = $this->findings(function ($d) { $d['users']['admin_count'] = 4; return $d; });
        $this->assertSame(['too_many_admins'], array_keys($f));
        $this->assertSame('4 administrator accounts', $f['too_many_admins']->evidence);
        $this->assertSame([], $this->ids(function ($d) { $d['users']['admin_count'] = 3; return $d; }));
    }

    public function test_file_editing_on(): void
    {
        $this->assertSame(['file_editing_on'], $this->ids(function ($d) { $d['flags']['file_edit_disabled'] = false; return $d; }));
    }

    public function test_debug_display_on(): void
    {
        $on = function ($d) { $d['flags']['wp_debug'] = true; $d['flags']['debug_display'] = true; return $d; };
        $this->assertSame(['debug_display_on'], $this->ids($on));
        $this->assertSame([], $this->ids(function ($d) { $d['flags']['wp_debug'] = true; return $d; }));
        $this->assertSame([], $this->ids(function ($d) { $d['flags']['debug_display'] = true; return $d; }));
    }

    public function test_inactive_plugins(): void
    {
        $f = $this->findings(function ($d) { $d['plugins'] = $this->plugins(5, 0, 3); return $d; });
        $this->assertSame(['inactive_plugins'], array_keys($f));
        $this->assertSame('3 inactive plugins', $f['inactive_plugins']->evidence);
        $this->assertSame([], $this->ids(function ($d) { $d['plugins'] = $this->plugins(5, 0, 2); return $d; }));
    }

    public function test_inactive_themes_two_non_default(): void
    {
        $two = function ($d) { $d['themes']['inactive'] = [['slug' => 'a'], ['slug' => 'b']]; return $d; };
        $this->assertSame(['inactive_themes'], $this->ids($two));
        $one = function ($d) { $d['themes']['inactive'] = [['slug' => 'a'], ['slug' => 'twentytwentyfour']]; return $d; };
        $this->assertSame([], $this->ids($one));
    }

    public function test_parent_theme_is_never_unused(): void
    {
        $parent = ['slug' => 'astra', 'name' => 'Astra', 'version' => '4', 'update' => null];
        $f = function ($d) use ($parent) {
            $d['themes']['parent'] = $parent;
            $d['themes']['inactive'] = [['slug' => 'a'], ['slug' => 'astra']];
            return $d;
        };
        $this->assertSame([], $this->ids($f), 'parent in inactive list is ignored');
        $g = function ($d) use ($parent) {
            $d['themes']['parent'] = $parent;
            $d['themes']['inactive'] = [['slug' => 'a'], ['slug' => 'b']];
            return $d;
        };
        $f2 = $this->findings($g);
        $this->assertSame('2 unused themes', $f2['inactive_themes']->evidence);
    }

    public function test_inactive_themes_three_total(): void
    {
        $three = function ($d) {
            $d['themes']['inactive'] = [['slug' => 'twentytwentytwo'], ['slug' => 'twentytwentythree'], ['slug' => 'twentytwentyfour']];
            return $d;
        };
        $f = $this->findings($three);
        $this->assertSame(['inactive_themes'], array_keys($f));
        $this->assertSame('3 unused themes', $f['inactive_themes']->evidence);
        $two = function ($d) { $d['themes']['inactive'] = [['slug' => 'twentytwentythree'], ['slug' => 'twentytwentyfour']]; return $d; };
        $this->assertSame([], $this->ids($two));
    }

    public function test_autoload_large(): void
    {
        $f = $this->findings(function ($d) { $d['db']['autoload_kb'] = 2000; return $d; });
        $this->assertSame(['autoload_large'], array_keys($f));
        $this->assertSame('2000 KB of autoloaded data', $f['autoload_large']->evidence);
        $this->assertSame([], $this->ids(function ($d) { $d['db']['autoload_kb'] = 1024; return $d; }));
    }

    public function test_only_higher_autoload(): void
    {
        $this->assertSame(['autoload_very_large'], $this->ids(function ($d) { $d['db']['autoload_kb'] = 4000; return $d; }));
        $this->assertSame(['autoload_large'], $this->ids(function ($d) { $d['db']['autoload_kb'] = 3072; return $d; }));
    }

    public function test_database_large(): void
    {
        $f = $this->findings(function ($d) { $d['db']['size_mb'] = 1500; return $d; });
        $this->assertSame(['database_large'], array_keys($f));
        $this->assertSame('1500 MB database', $f['database_large']->evidence);
        $this->assertSame([], $this->ids(function ($d) { $d['db']['size_mb'] = 1024; return $d; }));
    }

    public function test_no_object_cache(): void
    {
        $this->assertSame(['no_object_cache'], $this->ids(function ($d) { $d['plugins'] = $this->plugins(20, 0); return $d; }));
        $this->assertSame(['no_object_cache'], $this->ids(function ($d) { $d['woocommerce'] = true; return $d; }));
        $this->assertSame([], $this->ids(function ($d) { $d['plugins'] = $this->plugins(19, 0); return $d; }));
        $this->assertSame([], $this->ids(function ($d) { $d['woocommerce'] = true; $d['object_cache'] = true; return $d; }));
    }

    public function test_cron_overdue(): void
    {
        $f = $this->findings(function ($d) { $d['db']['cron_overdue'] = 7; return $d; });
        $this->assertSame(['cron_overdue'], array_keys($f));
        $this->assertSame('7 scheduled tasks are late', $f['cron_overdue']->evidence);
        $this->assertSame([], $this->ids(function ($d) { $d['db']['cron_overdue'] = 0; return $d; }));
    }

    public function test_php_fatal_errors(): void
    {
        $f = $this->findings(function ($d) { $d['errors']['fatal'] = 2; $d['errors']['warning'] = 9; return $d; });
        $this->assertSame(['php_fatal_errors'], array_keys($f));
        $this->assertSame('2 fatal PHP errors in the log', $f['php_fatal_errors']->evidence);
    }

    public function test_php_errors_logged(): void
    {
        $f = $this->findings(function ($d) { $d['errors'] = ['fatal' => 0, 'warning' => 3, 'notice' => 4, 'deprecated' => 1]; return $d; });
        $this->assertSame(['php_errors_logged'], array_keys($f));
        $this->assertSame('8 PHP warnings or notices in the log', $f['php_errors_logged']->evidence);
    }

    public function test_errors_null_no_finding(): void
    {
        $this->assertSame([], $this->ids(function ($d) { $d['errors'] = null; return $d; }));
    }

    public function test_site_health_critical(): void
    {
        $f = $this->findings(function ($d) {
            $d['site_health'] = [['test' => 'a', 'status' => 'critical'], ['test' => 'b', 'status' => 'good'], ['test' => 'c', 'status' => 'critical']];
            return $d;
        });
        $this->assertSame(['site_health_critical'], array_keys($f));
        $this->assertSame('a, c', $f['site_health_critical']->evidence);
        $this->assertSame([], $this->ids(function ($d) { $d['site_health'] = [['test' => 'a', 'status' => 'recommended']]; return $d; }));
    }

    public function test_site_health_critical_max_five(): void
    {
        $f = $this->findings(function ($d) {
            $d['site_health'] = [];
            foreach (range(1, 8) as $i) {
                $d['site_health'][] = ['test' => "t$i", 'status' => 'critical'];
            }
            return $d;
        });
        $this->assertSame('t1, t2, t3, t4, t5', $f['site_health_critical']->evidence);
    }

    public function test_no_backup_plugin(): void
    {
        $this->assertSame(['no_backup_plugin'], $this->ids(function ($d) { $d['backup_plugin'] = false; return $d; }));
    }

    public function test_low_memory_limit(): void
    {
        $f = $this->findings(function ($d) { $d['php']['memory_limit_mb'] = 64; return $d; });
        $this->assertSame(['low_memory_limit'], array_keys($f));
        $this->assertSame('64 MB PHP memory limit', $f['low_memory_limit']->evidence);
        $this->assertSame([], $this->ids(function ($d) { $d['php']['memory_limit_mb'] = 128; return $d; }));
        $this->assertSame([], $this->ids(function ($d) { $d['php']['memory_limit_mb'] = null; return $d; }));
        $this->assertSame([], $this->ids(function ($d) { $d['php']['memory_limit_mb'] = -1; return $d; }));
        $this->assertSame([], $this->ids(function ($d) { $d['php']['memory_limit_mb'] = 0; return $d; }));
    }

    public function test_low_disk_space(): void
    {
        $f = $this->findings(function ($d) { $d['disk_free_mb'] = 500; return $d; });
        $this->assertSame(['low_disk_space'], array_keys($f));
        $this->assertSame('500 MB free on the disk', $f['low_disk_space']->evidence);
        $this->assertSame([], $this->ids(function ($d) { $d['disk_free_mb'] = 1024; return $d; }));
        $this->assertSame([], $this->ids(function ($d) { $d['disk_free_mb'] = null; return $d; }));
        $this->assertSame([], $this->ids(function ($d) { $d['disk_free_mb'] = -1; return $d; }));
    }

    public function test_search_engines_discouraged(): void
    {
        $this->assertSame(['search_engines_discouraged'], $this->ids(function ($d) { $d['flags']['search_discouraged'] = true; return $d; }));
    }

    public function test_plain_permalinks(): void
    {
        $this->assertSame(['plain_permalinks'], $this->ids(function ($d) { $d['flags']['plain_permalinks'] = true; return $d; }));
    }

    public function test_status_all_checked(): void
    {
        $out = $this->checks()->run(InsideReport::fromArray($this->base()));
        $this->assertSame(
            ['updates' => 'checked', 'security' => 'checked', 'speed' => 'checked', 'stability' => 'checked', 'seo' => 'checked'],
            $out['status']
        );
    }

    public function test_odd_values_do_not_crash(): void
    {
        $d = $this->base();
        $d['wp'] = [];
        $d['php'] = ['version' => 5, 'memory_limit_mb' => 'x'];
        $d['users'] = ['admin_count' => 'many'];
        $d['db'] = ['autoload_kb' => 'big', 'size_mb' => [], 'cron_overdue' => null];
        $d['errors'] = ['fatal' => 'x'];
        $d['site_health'] = ['oops', ['test' => 5, 'status' => 'critical']];
        $out = $this->checks()->run(InsideReport::fromArray($d));
        $this->assertIsArray($out['findings']);
    }

    public function test_every_emitted_id_is_in_the_catalog(): void
    {
        $catalog = Catalog::load(__DIR__ . '/../../../shared/findings.json');
        $d = $this->base();
        $d['plugins'] = $this->plugins(25, 6, 4);
        $d['themes']['active']['update'] = '9';
        $d['themes']['inactive'] = [['slug' => 'a'], ['slug' => 'b']];
        $d['php']['version'] = '8.1';
        $d['php']['memory_limit_mb'] = 32;
        $d['wp']['version'] = '6.0';
        $d['wp']['core_auto_updates'] = 'off';
        $d['users'] = ['admin_count' => 9, 'admin_login_exists' => true];
        $d['flags'] = ['file_edit_disabled' => false, 'wp_debug' => true, 'debug_display' => true,
            'search_discouraged' => true, 'plain_permalinks' => true];
        $d['db'] = ['autoload_kb' => 5000, 'size_mb' => 5000, 'cron_overdue' => 3];
        $d['errors'] = ['fatal' => 1, 'warning' => 1, 'notice' => 0, 'deprecated' => 0];
        $d['site_health'] = [['test' => 'x', 'status' => 'critical']];
        $d['backup_plugin'] = false;
        $d['disk_free_mb'] = 10;
        $ids = array_map(fn ($f) => $f->id, $this->checks()->run(InsideReport::fromArray($d))['findings']);
        $this->assertGreaterThan(20, count($ids));
        foreach ($ids as $id) {
            $this->assertSame($id, $catalog->get($id)['id']);
        }
    }

    public function test_evidence_has_no_em_dash_and_is_capped(): void
    {
        $f = $this->findings(function ($d) {
            $d['php']['version'] = str_repeat('é', 120) . '8.2';
            $d['site_health'] = [];
            foreach (range(1, 5) as $i) {
                $d['site_health'][] = ['test' => str_repeat('x', 60), 'status' => 'critical'];
            }
            return $d;
        });
        foreach ($f as $x) {
            $this->assertLessThanOrEqual(200, mb_strlen($x->evidence));
            $this->assertStringNotContainsString("\u{2014}", $x->evidence);
        }
        $this->assertSame(200, mb_strlen($f['site_health_critical']->evidence));
    }

    public function test_parent_theme_update_is_reported(): void
    {
        $f = $this->findings(function ($d) {
            $d['themes']['active'] = ['slug' => 'astra-child', 'name' => 'Astra Child', 'version' => '1.0', 'update' => null];
            $d['themes']['parent'] = ['slug' => 'astra', 'name' => 'Astra', 'version' => '4.6', 'update' => '4.7'];
            return $d;
        });
        $this->assertSame(['theme_update_waiting'], array_keys($f));
        $this->assertSame('Astra (parent theme)', $f['theme_update_waiting']->evidence);

        $f = $this->findings(function ($d) {
            $d['themes']['active'] = ['slug' => 'astra-child', 'name' => 'Astra Child', 'version' => '1.0', 'update' => '1.1'];
            $d['themes']['parent'] = ['slug' => 'astra', 'name' => 'Astra', 'version' => '4.6', 'update' => '4.7'];
            return $d;
        });
        $this->assertSame('Astra Child, Astra (parent theme)', $f['theme_update_waiting']->evidence);
    }

    public function test_counts_of_one_use_singular_words(): void
    {
        $f = $this->findings(function ($d) { $d['db']['cron_overdue'] = 1; return $d; });
        $this->assertSame('1 scheduled task is late', $f['cron_overdue']->evidence);
        $f = $this->findings(function ($d) { $d['errors']['fatal'] = 1; return $d; });
        $this->assertSame('1 fatal PHP error in the log', $f['php_fatal_errors']->evidence);
        $f = $this->findings(function ($d) { $d['errors']['notice'] = 1; return $d; });
        $this->assertSame('1 PHP warning or notice in the log', $f['php_errors_logged']->evidence);
    }
}
