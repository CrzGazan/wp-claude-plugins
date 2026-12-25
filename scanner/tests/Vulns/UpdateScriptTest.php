<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Vulns;

use PHPUnit\Framework\TestCase;

final class UpdateScriptTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sd-up-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $this->rm($this->dir);
    }

    private function rm(string $p): void
    {
        if (is_file($p)) {
            unlink($p);
            return;
        }
        foreach (glob($p . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (!in_array(basename($f), ['.', '..'], true)) {
                $this->rm($f);
            }
        }
        @rmdir($p);
    }

    private function runScript(string $extra): array
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../../bin/update-vulns.php')
            . ' --var-dir=' . escapeshellarg($this->dir)
            . ' --from-file=' . escapeshellarg(__DIR__ . '/../fixtures/wordfence-sample.json') . ' ' . $extra . ' 2>&1';
        exec($cmd, $out, $code);
        return [$code, implode("\n", $out)];
    }

    public function test_updater_refuses_small_feed(): void
    {
        [$code, $out] = $this->runScript('');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('10000', $out);
        $this->assertFileDoesNotExist($this->dir . '/vulns/index.json');
    }

    public function test_updater_writes_index_from_file(): void
    {
        [$code, $out] = $this->runScript('--min-records=1');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Index written: 5 records', $out);
        $meta = json_decode((string) file_get_contents($this->dir . '/vulns/current/meta.json'), true);
        $this->assertSame(5, $meta['records']);
        $this->assertSame(2, $meta['format']);
        $this->assertDirectoryDoesNotExist($this->dir . '/vulns/build.tmp');
        $this->assertDirectoryDoesNotExist($this->dir . '/vulns/old.tmp');
        $shards = glob($this->dir . '/vulns/current/*-??.json') ?: [];
        $this->assertNotEmpty($shards);
        foreach ($shards as $f) {
            $this->assertMatchesRegularExpression('/^(core|plugin|theme)-[0-9a-f]{2}\.json$/', basename($f));
        }
        $this->assertFileExists(__DIR__ . '/../fixtures/wordfence-sample.json');
    }

    public function test_failed_run_leaves_existing_index(): void
    {
        mkdir($this->dir . '/vulns');
        file_put_contents($this->dir . '/vulns/index.json', 'OLD');
        [$code] = $this->runScript('');
        $this->assertSame(1, $code);
        $this->assertSame('OLD', file_get_contents($this->dir . '/vulns/index.json'));
        $this->assertDirectoryDoesNotExist($this->dir . '/vulns/build.tmp');
    }

    public function test_failed_run_leaves_current_dir(): void
    {
        mkdir($this->dir . '/vulns/current', 0775, true);
        file_put_contents($this->dir . '/vulns/current/meta.json', 'OLD');
        mkdir($this->dir . '/vulns/build.tmp');
        file_put_contents($this->dir . '/vulns/build.tmp/junk', 'x');
        [$code] = $this->runScript('');
        $this->assertSame(1, $code);
        $this->assertSame('OLD', file_get_contents($this->dir . '/vulns/current/meta.json'));
        $this->assertDirectoryDoesNotExist($this->dir . '/vulns/build.tmp');
    }

    public function test_success_replaces_current_and_removes_legacy_index(): void
    {
        mkdir($this->dir . '/vulns/current', 0775, true);
        file_put_contents($this->dir . '/vulns/current/stale-00.json', '{}');
        file_put_contents($this->dir . '/vulns/index.json', 'LEGACY');
        [$code, $out] = $this->runScript('--min-records=1');
        $this->assertSame(0, $code, $out);
        $this->assertFileDoesNotExist($this->dir . '/vulns/index.json');
        $this->assertFileDoesNotExist($this->dir . '/vulns/current/stale-00.json');
        $this->assertFileExists($this->dir . '/vulns/current/meta.json');
        $this->assertDirectoryDoesNotExist($this->dir . '/vulns/old.tmp');
    }

    public function test_sharded_lookup_matches_flat_format(): void
    {
        [$code, $out] = $this->runScript('--min-records=1');
        $this->assertSame(0, $code, $out);
        $b = new \SiteDoctor\Vulns\IndexBuilder();
        foreach (\JsonMachine\Items::fromFile(__DIR__ . '/../fixtures/wordfence-sample.json', ['decoder' => new \JsonMachine\JsonDecoder\ExtJsonDecoder(true)]) as $id => $r) {
            $b->add((string) $id, $r);
        }
        $flatPath = $this->dir . '/flat.json';
        file_put_contents($flatPath, json_encode($b->toArray()));
        $flat = \SiteDoctor\Vulns\VulnIndex::load($flatPath);
        $dir = \SiteDoctor\Vulns\VulnIndex::load($this->dir . '/vulns/current');
        $this->assertTrue($dir->isFresh());
        $n = 0;
        foreach (['core' => ['wordpress'], 'plugin' => ['plugin-a', 'plugin-b', 'plugin-e', 'nope'], 'theme' => ['theme-c']] as $type => $slugs) {
            foreach ($slugs as $slug) {
                foreach (['0.1', '1.0', '1.2.3', '1.2.4', '5.0', '6.4.1'] as $v) {
                    $this->assertSame($flat->lookup($type, $slug, $v), $dir->lookup($type, $slug, $v));
                    $n += count($dir->lookup($type, $slug, $v));
                }
            }
        }
        $this->assertGreaterThan(0, $n);
        $this->assertSame('Plugin A XSS', $dir->lookup('plugin', 'plugin-a', '1.0')[0]['title']);
        $this->assertNotSame('', $dir->lookup('plugin', 'plugin-a', '1.0')[0]['notice']);
    }
}
