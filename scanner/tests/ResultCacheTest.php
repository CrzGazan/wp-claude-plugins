<?php

declare(strict_types=1);

namespace SiteDoctor\Tests;

use PHPUnit\Framework\TestCase;
use SiteDoctor\ResultCache;

final class ResultCacheTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sd-rc-' . uniqid('', true);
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

    public function test_cache_hit_within_hour_marked_cached(): void
    {
        $t = 5000;
        $c = new ResultCache($this->dir, function () use (&$t) { return $t; });
        $this->assertNull($c->get('https://a.com/'));
        $c->put('https://a.com/', ['error' => null, 'score' => 80]);
        $t += 3599;
        $r = $c->get('https://a.com/');
        $this->assertSame(80, $r['score']);
        $this->assertTrue($r['cached']);
        $stored = (string) file_get_contents($this->dir . '/' . hash('sha256', 'https://a.com/') . '.json');
        $this->assertStringNotContainsString('cached', $stored);
    }

    public function test_cache_expires_after_hour(): void
    {
        $t = 5000;
        $c = new ResultCache($this->dir, function () use (&$t) { return $t; });
        $c->put('https://a.com/', ['error' => null]);
        $t += 3601;
        $this->assertNull($c->get('https://a.com/'));
    }

    public function test_error_results_not_cached(): void
    {
        $c = new ResultCache($this->dir);
        $c->put('https://a.com/', ['error' => 'unreachable']);
        $this->assertNull($c->get('https://a.com/'));
    }

    public function test_corrupt_file_is_a_miss(): void
    {
        mkdir($this->dir, 0775, true);
        file_put_contents($this->dir . '/' . hash('sha256', 'https://a.com/') . '.json', 'garbage');
        $c = new ResultCache($this->dir);
        $this->assertNull($c->get('https://a.com/'));
    }

    public function test_sweep_removes_expired_and_orphans_keeps_fresh(): void
    {
        mkdir($this->dir, 0775, true);
        $old = $this->dir . '/' . hash('sha256', 'u1') . '.json';
        $fresh = $this->dir . '/' . hash('sha256', 'u2') . '.json';
        $orphan = $this->dir . '/tmpXYZ789';
        $freshTmp = $this->dir . '/tmpFRESH1';
        foreach ([$old, $fresh, $orphan, $freshTmp] as $f) {
            file_put_contents($f, 'x');
        }
        touch($old, time() - 4000);
        touch($orphan, time() - 120);
        $c = new ResultCache($this->dir, null, fn () => true);
        $c->put('https://a.com/', ['error' => null]);
        $this->assertFileDoesNotExist($old);
        $this->assertFileDoesNotExist($orphan);
        $this->assertFileExists($fresh);
        $this->assertFileExists($freshTmp);
        $this->assertNotNull($c->get('https://a.com/'));
    }
}
