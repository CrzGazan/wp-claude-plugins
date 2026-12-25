<?php

declare(strict_types=1);

namespace SiteDoctor\Tests;

use PHPUnit\Framework\TestCase;
use SiteDoctor\RateLimiter;

final class RateLimiterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sd-rl-' . uniqid('', true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function test_sixth_scan_same_host_refused(): void
    {
        $rl = new RateLimiter($this->dir, fn () => 1000);
        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($rl->allow('example.com'));
        }
        $this->assertFalse($rl->allow('Example.com'));
        $this->assertTrue($rl->allow('other.com'));
    }

    public function test_window_rolls_after_an_hour(): void
    {
        $t = 1000;
        $rl = new RateLimiter($this->dir, function () use (&$t) { return $t; });
        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($rl->allow('example.com'));
        }
        $this->assertFalse($rl->allow('example.com'));
        $t += 3601;
        $this->assertTrue($rl->allow('example.com'));
    }

    public function test_refused_calls_do_not_extend_window(): void
    {
        $t = 1000;
        $rl = new RateLimiter($this->dir, function () use (&$t) { return $t; });
        for ($i = 0; $i < 5; $i++) {
            $rl->allow('example.com');
        }
        $t += 3000;
        $this->assertFalse($rl->allow('example.com'));
        $t += 601;
        $this->assertTrue($rl->allow('example.com'));
    }

    public function test_files_contain_no_raw_host(): void
    {
        $rl = new RateLimiter($this->dir);
        $rl->allow('secret-site.example', ['203.0.113.77']);
        $files = glob($this->dir . '/*') ?: [];
        $this->assertCount(3, $files);
        foreach ($files as $file) {
            foreach (['secret-site', '203.0.113.77'] as $raw) {
                $this->assertStringNotContainsString($raw, basename($file));
                $this->assertStringNotContainsString($raw, (string) file_get_contents($file));
            }
        }
        $this->assertFileExists($this->dir . '/' . hash('sha256', 'secret-site.example') . '.json');
    }

    public function test_corrupt_file_treated_as_empty(): void
    {
        mkdir($this->dir, 0775, true);
        file_put_contents($this->dir . '/' . hash('sha256', 'a.com') . '.json', '{not json');
        $rl = new RateLimiter($this->dir);
        $this->assertTrue($rl->allow('a.com'));
    }

    public function test_sweep_removes_expired_counter_files_keeps_fresh(): void
    {
        mkdir($this->dir, 0775, true);
        $old = $this->dir . '/' . hash('sha256', 'old.com') . '.json';
        $fresh = $this->dir . '/' . hash('sha256', 'fresh.com') . '.json';
        $orphan = $this->dir . '/tmpABC123';
        file_put_contents($old, '[]');
        file_put_contents($fresh, '[]');
        file_put_contents($orphan, 'x');
        touch($old, time() - 4000);
        touch($orphan, time() - 120);
        $rl = new RateLimiter($this->dir, null, fn () => true);
        $rl->allow('new.com');
        $this->assertFileDoesNotExist($old);
        $this->assertFileDoesNotExist($orphan);
        $this->assertFileExists($fresh);
    }

    public function test_no_sweep_when_roll_is_false(): void
    {
        mkdir($this->dir, 0775, true);
        $old = $this->dir . '/' . hash('sha256', 'old.com') . '.json';
        file_put_contents($old, '[]');
        touch($old, time() - 4000);
        (new RateLimiter($this->dir, null, fn () => false))->allow('new.com');
        $this->assertFileExists($old);
    }

    public function test_eleventh_scan_on_same_ip_refused(): void
    {
        $rl = new RateLimiter($this->dir, fn () => 1000);
        for ($i = 0; $i < 10; $i++) {
            $this->assertTrue($rl->allow('w' . $i . '.wild.example', ['198.51.100.9']));
        }
        $this->assertFalse($rl->allow('w10.wild.example', ['198.51.100.9']));
        $this->assertFalse($rl->allow('other.example', ['198.51.100.7', '198.51.100.9']));
        $this->assertTrue($rl->allow('w10.wild.example', ['198.51.100.8']));
    }

    public function test_refused_scan_charges_nothing(): void
    {
        $rl = new RateLimiter($this->dir, fn () => 1000);
        for ($i = 0; $i < 10; $i++) {
            $rl->allow('h' . $i . '.example', ['198.51.100.9']);
        }
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($rl->allow('fresh.example', ['198.51.100.9']));
        }
        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($rl->allow('fresh.example', ['198.51.100.1']));
        }
    }

    public function test_global_cap_300_per_hour(): void
    {
        $rl = new RateLimiter($this->dir, fn () => 1000, fn () => false);
        for ($i = 0; $i < 300; $i++) {
            $this->assertTrue($rl->allow('g' . $i . '.example', ['10.0.' . intdiv($i, 250) . '.' . ($i % 250)]));
        }
        $this->assertFalse($rl->allow('last.example', ['192.0.2.1']));
        $this->assertSame('global', $rl->lastRefusal());
    }

    public function test_refusal_reason(): void
    {
        $rl = new RateLimiter($this->dir, fn () => 1000);
        for ($i = 0; $i < 5; $i++) {
            $rl->allow('a.example', ['192.0.2.' . $i]);
        }
        $this->assertFalse($rl->allow('a.example', ['192.0.2.200']));
        $this->assertSame('host', $rl->lastRefusal());
        $this->assertTrue($rl->allow('b.example', ['192.0.2.201']));
        $this->assertNull($rl->lastRefusal());
    }

    public function test_storage_failure_fails_open_and_logs_once(): void
    {
        file_put_contents($this->dir, 'not a dir');
        $logs = [];
        $rl = new RateLimiter($this->dir, null, null, function (string $m) use (&$logs) { $logs[] = $m; });
        $this->assertTrue($rl->allow('a.example', ['192.0.2.1']));
        $this->assertTrue($rl->allow('a.example', ['192.0.2.1']));
        unlink($this->dir);
        $this->assertCount(1, $logs);
        $this->assertStringNotContainsString('a.example', $logs[0]);
    }

    public function test_custom_limits(): void
    {
        $rl = new RateLimiter($this->dir, fn () => 1000, null, null, 2, 3, 4);
        $this->assertTrue($rl->allow('a.com', ['1.1.1.1']));
        $this->assertTrue($rl->allow('a.com', ['1.1.1.1']));
        $this->assertFalse($rl->allow('a.com', ['1.1.1.1']));
        $this->assertSame('host', $rl->lastRefusal());
        $this->assertTrue($rl->allow('b.com', ['1.1.1.1']));
        $this->assertFalse($rl->allow('c.com', ['1.1.1.1']));
        $this->assertSame('ip', $rl->lastRefusal());
        $this->assertTrue($rl->allow('d.com', ['2.2.2.2']));
        $this->assertFalse($rl->allow('e.com', ['3.3.3.3']));
        $this->assertSame('global', $rl->lastRefusal());
    }

    public function test_no_global_limit_keeps_host_and_ip_limits_and_writes_no_global_file(): void
    {
        $rl = new RateLimiter($this->dir, fn () => 1000, null, null, 2, 3, RateLimiter::NO_LIMIT);
        // Many sites on many IPs: never refused, because there is no total.
        for ($i = 0; $i < 50; $i++) {
            $this->assertTrue($rl->allow("s$i.com", ["10.0.0.$i"]));
        }
        $this->assertFileDoesNotExist($this->dir . '/global.json');
        // Per host and per IP limits still work.
        $this->assertTrue($rl->allow('a.com', ['9.9.9.9']));
        $this->assertTrue($rl->allow('a.com', ['9.9.9.9']));
        $this->assertFalse($rl->allow('a.com', ['9.9.9.9']));
        $this->assertSame('host', $rl->lastRefusal());
        $this->assertTrue($rl->allow('b.com', ['9.9.9.9']));
        $this->assertFalse($rl->allow('c.com', ['9.9.9.9']));
        $this->assertSame('ip', $rl->lastRefusal());
    }

    public function test_default_limiter_still_has_a_global_limit(): void
    {
        $rl = new RateLimiter($this->dir, fn () => 1000);
        $rl->allow('a.com', ['1.1.1.1']);
        $this->assertFileExists($this->dir . '/global.json');
    }
}
