<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Deep;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SiteDoctor\Deep\InsideReport;

final class InsideReportTest extends TestCase
{
    /** @return array<string, mixed> */
    public static function sample(): array
    {
        return json_decode('{"schema_version":1,"plugin_version":"0.1.0",
 "wp":{"version":"6.7.1","core_update":"6.7.2","core_auto_updates":"minor"},
 "php":{"version":"8.2.10","memory_limit_mb":256,"max_execution_time":30,"upload_max_mb":64},
 "plugins":[{"slug":"akismet","name":"Akismet","version":"5.3","active":true,"update":"5.3.1"}],
 "themes":{"active":{"slug":"astra","name":"Astra","version":"4.6","update":null},"inactive":[{"slug":"twentytwentyfour","version":"1.2"}]},
 "users":{"admin_count":2,"admin_login_exists":false},
 "flags":{"file_edit_disabled":false,"wp_debug":false,"debug_display":false,"script_debug":false,"search_discouraged":false,"plain_permalinks":false},
 "site_health":[{"test":"php_version","status":"good"}],
 "db":{"size_mb":120.5,"autoload_kb":800,"cron_overdue":0},
 "object_cache":false,"woocommerce":false,
 "errors":{"fatal":0,"warning":3,"notice":10,"deprecated":2},
 "backup_plugin":true,"disk_free_mb":20480}', true);
    }

    public function test_report_parses_sample(): void
    {
        $r = InsideReport::fromArray(self::sample());
        $this->assertSame('6.7.1', $r->wp['version']);
        $this->assertSame('akismet', $r->plugins[0]['slug']);
        $this->assertSame(20480, $r->diskFreeMb);
    }

    public function test_report_rejects_wrong_schema(): void
    {
        $d = self::sample();
        $d['schema_version'] = 2;
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('connector_error');
        InsideReport::fromArray($d);
    }

    public function test_report_rejects_missing_key(): void
    {
        $d = self::sample();
        unset($d['flags']);
        $this->expectException(InvalidArgumentException::class);
        InsideReport::fromArray($d);
    }

    public function test_report_rejects_wrong_types(): void
    {
        $d = self::sample();
        $d['plugins'] = 'nope';
        $this->expectException(InvalidArgumentException::class);
        InsideReport::fromArray($d);
    }

    public function test_report_rejects_wp_not_object(): void
    {
        $d = self::sample();
        $d['wp'] = 5;
        $this->expectException(InvalidArgumentException::class);
        InsideReport::fromArray($d);
    }

    public function test_report_caps_400_plugins(): void
    {
        $d = self::sample();
        $d['plugins'] = [];
        for ($i = 0; $i < 450; $i++) {
            $d['plugins'][] = ['slug' => "p$i", 'name' => "P$i", 'version' => '1', 'active' => true, 'update' => null];
        }
        $this->assertCount(400, InsideReport::fromArray($d)->plugins);
    }

    public function test_odd_plugin_entries_skipped_and_strings_clamped(): void
    {
        $d = self::sample();
        $d['plugins'] = [5, ['name' => 'no slug'], ['slug' => ['x']], ['slug' => str_repeat('a', 500), 'name' => str_repeat('n', 500), 'version' => '1', 'active' => true, 'update' => null]];
        $r = InsideReport::fromArray($d);
        $this->assertCount(1, $r->plugins);
        $this->assertSame(200, strlen($r->plugins[0]['slug']));
        $this->assertSame(200, strlen($r->plugins[0]['name']));
    }

    public function test_more_wrong_types(): void
    {
        foreach (['php' => 'x', 'users' => 1, 'db' => [1, 2], 'site_health' => ['a' => 1], 'plugins' => ['a' => 1]] as $key => $bad) {
            $d = self::sample();
            $d[$key] = $bad;
            try {
                InsideReport::fromArray($d);
                $this->fail("$key accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertSame('connector_error', $e->getMessage());
            }
        }
    }

    public function test_parent_theme_is_optional_and_sanitized(): void
    {
        $this->assertNull(InsideReport::fromArray(self::sample())->themes['parent']);

        $d = self::sample();
        $d['themes']['parent'] = ['slug' => 'astra-parent', 'name' => '<b>Parent</b>' . str_repeat('a', 300), 'version' => '2.0', 'update' => '2.1', 'extra' => 'x'];
        $p = InsideReport::fromArray($d)->themes['parent'];
        $this->assertSame(['slug', 'name', 'version', 'update'], array_keys($p));
        $this->assertSame('astra-parent', $p['slug']);
        $this->assertSame(200, strlen($p['name']));
        $this->assertSame('2.1', $p['update']);

        $d['themes']['parent'] = ['slug' => '', 'version' => '1'];
        $this->assertNull(InsideReport::fromArray($d)->themes['parent']);
        $d['themes']['parent'] = 'nope';
        $this->assertNull(InsideReport::fromArray($d)->themes['parent']);
        $d['themes']['parent'] = null;
        $this->assertNull(InsideReport::fromArray($d)->themes['parent']);
    }

    public function test_upload_max_mb_may_be_null(): void
    {
        $d = self::sample();
        $d['php']['upload_max_mb'] = null;
        $this->assertNull(InsideReport::fromArray($d)->php['upload_max_mb']);
    }

    public function test_themes_active_missing_rejected(): void
    {
        $d = self::sample();
        unset($d['themes']['active']);
        $this->expectException(InvalidArgumentException::class);
        InsideReport::fromArray($d);
    }

    public function test_empty_object_is_accepted(): void
    {
        $d = self::sample();
        $d['wp'] = [];
        $d['flags'] = [];
        $this->assertSame([], InsideReport::fromArray($d)->wp);
    }

    public function test_deep_and_huge_payload_is_bounded(): void
    {
        $d = self::sample();
        $d['wp']['deep'] = ['a' => ['b' => ['c' => ['d' => 'too deep']]]];
        $d['wp']['long'] = str_repeat('x', 5000);
        $d['site_health'] = array_fill(0, 500, ['test' => 't', 'status' => 'good']);
        $d['themes']['inactive'] = array_merge([5, ['version' => '1']], array_fill(0, 300, ['slug' => 's', 'version' => '1']));
        $r = InsideReport::fromArray($d);
        $this->assertSame(['a' => []], $r->wp['deep']);
        $this->assertSame(200, strlen($r->wp['long']));
        $this->assertCount(100, $r->siteHealth);
        $this->assertCount(100, $r->themes['inactive']);
    }

    public function test_multibyte_string_cut_cleanly(): void
    {
        $d = self::sample();
        $d['wp']['version'] = str_repeat("\u{00e9}", 150);
        $v = InsideReport::fromArray($d)->wp['version'];
        $this->assertLessThanOrEqual(200, strlen($v));
        $this->assertTrue(mb_check_encoding($v, 'UTF-8'));
    }
}
