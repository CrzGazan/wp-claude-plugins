<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Vulns;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Vulns\VulnIndex;

final class VulnIndexTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sd-vi-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*/*') ?: [] as $f) {
            unlink($f);
        }
        foreach (glob($this->dir . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            rmdir($d);
        }
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    private function writeDir(int $builtAt, array $plugins): string
    {
        $d = $this->dir . '/current';
        @mkdir($d);
        file_put_contents($d . '/meta.json', json_encode(['built_at' => $builtAt, 'records' => 1, 'format' => 2, 'notices' => ['N']]));
        $by = [];
        foreach ($plugins as $slug => $entries) {
            $by[VulnIndex::shardName('plugin', $slug)][$slug] = $entries;
        }
        foreach ($by as $name => $shard) {
            file_put_contents($d . '/' . $name . '.json', json_encode($shard));
        }
        return $d;
    }

    public function test_dir_lookup_reads_only_its_own_shard(): void
    {
        $plugins = ['alpha' => [$this->entry('*', true, '*', true)], 'beta' => [$this->entry('*', true, '*', true)]];
        $this->assertNotSame(VulnIndex::shardName('plugin', 'alpha'), VulnIndex::shardName('plugin', 'beta'));
        $d = $this->writeDir(time(), $plugins);
        $idx = VulnIndex::load($d);
        unlink($d . '/' . VulnIndex::shardName('plugin', 'beta') . '.json');
        $hit = $idx->lookup('plugin', 'alpha', '1.0');
        $this->assertCount(1, $hit);
        $this->assertSame('N', $hit[0]['notice']);
        $this->assertSame([], $idx->lookup('plugin', 'beta', '1.0'));
        $this->assertTrue($idx->isFresh());
    }

    public function test_dir_broken_shard_is_empty_and_broken_meta_not_fresh(): void
    {
        $d = $this->writeDir(time(), ['alpha' => [$this->entry('*', true, '*', true)]]);
        file_put_contents($d . '/' . VulnIndex::shardName('plugin', 'alpha') . '.json', '{broken');
        $idx = VulnIndex::load($d);
        $this->assertSame([], $idx->lookup('plugin', 'alpha', '1.0'));
        $this->assertTrue($idx->isFresh());
        file_put_contents($d . '/meta.json', '{broken');
        $bad = VulnIndex::load($d);
        $this->assertFalse($bad->isFresh());
        $this->assertSame([], $bad->lookup('plugin', 'alpha', '1.0'));
        unlink($d . '/meta.json');
        $this->assertFalse(VulnIndex::load($d)->isFresh());
    }

    private function entry(string $from, bool $fi, string $to, bool $ti): array
    {
        return ['title' => 'T', 'from' => $from, 'from_inclusive' => $fi, 'to' => $to, 'to_inclusive' => $ti,
            'patched' => null, 'cvss' => null, 'link' => 'l', 'notice_id' => 0];
    }

    private function write(int $builtAt, array $plugins): string
    {
        $p = $this->dir . '/index.json';
        file_put_contents($p, json_encode(['built_at' => $builtAt, 'records' => 1, 'notices' => ['N'], 'core' => [], 'plugin' => $plugins, 'theme' => []]));
        return $p;
    }

    public function test_lookup_inclusive_exclusive_bounds(): void
    {
        $idx = VulnIndex::load($this->write(time(), ['p' => [$this->entry('1.0', true, '2.0', false)]]));
        $this->assertCount(1, $idx->lookup('plugin', 'p', '1.0'));
        $this->assertCount(1, $idx->lookup('plugin', 'p', '1.5'));
        $this->assertCount(0, $idx->lookup('plugin', 'p', '2.0'));
        $this->assertCount(0, $idx->lookup('plugin', 'p', '0.9'));
        $idx2 = VulnIndex::load($this->write(time(), ['p' => [$this->entry('1.0', false, '2.0', true)]]));
        $this->assertCount(0, $idx2->lookup('plugin', 'p', '1.0'));
        $this->assertCount(1, $idx2->lookup('plugin', 'p', '2.0'));
        $this->assertSame([], $idx2->lookup('plugin', 'other', '1.5'));
        $this->assertSame([], $idx2->lookup('theme', 'p', '1.5'));
    }

    public function test_lookup_star_from(): void
    {
        $idx = VulnIndex::load($this->write(time(), ['p' => [$this->entry('*', true, '1.2.3', true)], 'q' => [$this->entry('*', true, '*', true)]]));
        $this->assertCount(1, $idx->lookup('plugin', 'p', '0.0.1'));
        $this->assertCount(1, $idx->lookup('plugin', 'p', '1.2.3'));
        $this->assertCount(0, $idx->lookup('plugin', 'p', '1.2.4'));
        $this->assertCount(1, $idx->lookup('plugin', 'q', '99.9'));
    }

    public function test_stale_index_not_fresh(): void
    {
        $path = $this->write(1000000, []);
        $this->assertTrue(VulnIndex::load($path, fn () => 1000000 + 6 * 86400)->isFresh());
        $this->assertFalse(VulnIndex::load($path, fn () => 1000000 + 8 * 86400)->isFresh());
    }

    public function test_missing_file_empty_not_fresh(): void
    {
        $idx = VulnIndex::load($this->dir . '/nope.json');
        $this->assertFalse($idx->isFresh());
        $this->assertSame([], $idx->lookup('plugin', 'p', '1.0'));
        file_put_contents($this->dir . '/bad.json', '{broken');
        $this->assertFalse(VulnIndex::load($this->dir . '/bad.json')->isFresh());
    }

    public function test_version_forms_are_normalized(): void
    {
        $e = fn (string $f, bool $fi, string $t, bool $ti) => $this->entry($f, $fi, $t, $ti);
        $idx = VulnIndex::load($this->write(time(), ['a' => [$e('*', true, '1.2.0', false)], 'b' => [$e('*', true, '1.2', true)], 'c' => [$e('2', true, '*', true)]]));
        $this->assertCount(0, $idx->lookup('plugin', 'a', '1.2'));
        $this->assertCount(1, $idx->lookup('plugin', 'b', '1.2.0'));
        $this->assertCount(1, $idx->lookup('plugin', 'c', '2.0'));
        $this->assertCount(1, $idx->lookup('plugin', 'c', 'v2.0.0'));
        $this->assertSame('0', VulnIndex::normalize('0.0'));
    }

    public function test_lookup_fills_notice(): void
    {
        $idx = VulnIndex::load($this->write(time(), ['a' => [$this->entry('*', true, '*', true)]]));
        $hit = $idx->lookup('plugin', 'a', '1.0')[0];
        $this->assertSame('N', $hit['notice']);
        $this->assertArrayNotHasKey('notice_id', $hit);
    }

    public function test_future_built_at_not_fresh(): void
    {
        $path = $this->write(2000000, []);
        $this->assertFalse(VulnIndex::load($path, fn () => 2000000 - 3600)->isFresh());
    }
}
