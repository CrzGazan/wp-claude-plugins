<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Vulns;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Vulns\VulnChecks;
use SiteDoctor\Vulns\VulnIndex;

final class VulnChecksTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sd-vc-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    private function e(string $title, string $to, ?string $patched, string $link = 'https://wf.example/v/1'): array
    {
        return ['title' => $title, 'from' => '*', 'from_inclusive' => true, 'to' => $to, 'to_inclusive' => true,
            'patched' => $patched, 'cvss' => 7.5, 'link' => $link, 'notice_id' => 0];
    }

    private function index(array $core = [], array $plugin = [], array $theme = [], ?int $builtAt = null): VulnIndex
    {
        $p = $this->dir . '/index.json';
        file_put_contents($p, json_encode(['built_at' => $builtAt ?? time(), 'records' => 1, 'notices' => ['Wordfence notice'],
            'core' => $core, 'plugin' => $plugin, 'theme' => $theme]));
        return VulnIndex::load($p);
    }

    public function test_core_vulnerable(): void
    {
        $c = new VulnChecks($this->index(['wordpress' => [$this->e('Core XSS', '6.4', '6.4.1')]]));
        $f = $c->forCore('6.3');
        $this->assertCount(1, $f);
        $this->assertSame('vulnerable_core', $f[0]->id);
        $this->assertSame('wordpress 6.3: Core XSS (fixed in 6.4.1)', $f[0]->evidence);
        $this->assertSame([], $c->forCore('6.5'));
    }

    public function test_plugin_fixed_version_in_evidence(): void
    {
        $c = new VulnChecks($this->index([], ['foo' => [$this->e('A', '2.0', '2.0.1'), $this->e('B', '2.0', '2.1.0'), $this->e('C', '2.0', '2.0.5')]]));
        $f = $c->forSoftware('plugin', [['slug' => 'foo', 'version' => '1.0']]);
        $this->assertSame('vulnerable_plugin', $f[0]->id);
        $this->assertSame('foo 1.0: A; B; C (fixed in 2.1.0)', $f[0]->evidence);
    }

    public function test_plugin_no_fix_yet(): void
    {
        $c = new VulnChecks($this->index([], ['foo' => [$this->e('A', '2.0', null)]]));
        $f = $c->forSoftware('plugin', [['slug' => 'foo', 'version' => '1.0']]);
        $this->assertSame('foo 1.0: A (no fix yet)', $f[0]->evidence);
    }

    public function test_one_finding_per_plugin_max_three_titles(): void
    {
        $c = new VulnChecks($this->index([], ['foo' => [
            $this->e('A', '2.0', '2.1'), $this->e('B', '2.0', '2.1'), $this->e('C', '2.0', '2.1'), $this->e('D', '2.0', '2.1'),
        ], 'bar' => [$this->e('X', '9', '9.1')]]));
        $f = $c->forSoftware('plugin', [['slug' => 'foo', 'version' => '1.0'], ['slug' => 'bar', 'version' => '1.0', 'name' => 'Bar'], ['slug' => 'clean', 'version' => '1.0']]);
        $this->assertCount(2, $f);
        $this->assertSame('foo 1.0: A; B; C (fixed in 2.1)', $f[0]->evidence);
        $this->assertStringNotContainsString('D', $f[0]->evidence);
    }

    public function test_theme_uses_theme_id(): void
    {
        $c = new VulnChecks($this->index([], [], ['twenty' => [$this->e('T', '2', '2.1')]]));
        $f = $c->forSoftware('theme', [['slug' => 'twenty', 'version' => '1']]);
        $this->assertSame('vulnerable_theme', $f[0]->id);
    }

    public function test_meta_link_and_notice_on_every_finding(): void
    {
        $c = new VulnChecks($this->index(
            ['wordpress' => [$this->e('Core', '9', '9.1', 'https://wf.example/core')]],
            ['foo' => [$this->e('A', '2', '2.1', 'https://wf.example/p')]],
            ['th' => [$this->e('B', '2', null, 'https://wf.example/t')]],
        ));
        $all = array_merge($c->forCore('6.0'), $c->forSoftware('plugin', [['slug' => 'foo', 'version' => '1']]),
            $c->forSoftware('theme', [['slug' => 'th', 'version' => '1']]));
        $this->assertCount(3, $all);
        $links = [];
        foreach ($all as $f) {
            $this->assertNotSame('', $f->meta['link'] ?? '');
            $this->assertNotSame('', $f->meta['notice'] ?? '');
            $links[] = $f->meta['link'];
        }
        $this->assertSame(['https://wf.example/core', 'https://wf.example/p', 'https://wf.example/t'], $links);
        $this->assertSame('Wordfence notice', $all[0]->meta['notice']);
    }

    public function test_stale_index_gives_nothing(): void
    {
        $c = new VulnChecks($this->index(['wordpress' => [$this->e('Core', '9', '9.1')]], ['foo' => [$this->e('A', '2', '2.1')]], [], time() - 8 * 86400));
        $this->assertFalse($c->checked());
        $this->assertSame([], $c->forCore('6.0'));
        $this->assertSame([], $c->forSoftware('plugin', [['slug' => 'foo', 'version' => '1']]));
    }

    public function test_missing_index_not_checked(): void
    {
        $c = new VulnChecks(VulnIndex::load($this->dir . '/nope.json'));
        $this->assertFalse($c->checked());
    }

    public function test_fresh_index_is_checked(): void
    {
        $this->assertTrue((new VulnChecks($this->index()))->checked());
    }

    public function test_null_core_version_gives_nothing(): void
    {
        $c = new VulnChecks($this->index(['wordpress' => [$this->e('Core', '9', '9.1')]]));
        $this->assertSame([], $c->forCore(null));
        $this->assertSame([], $c->forCore(''));
    }

    public function test_empty_slug_or_version_skipped(): void
    {
        $c = new VulnChecks($this->index([], ['' => [$this->e('A', '*', '2.1')], 'foo' => [$this->e('A', '*', '2.1')]]));
        $f = $c->forSoftware('plugin', [['slug' => '', 'version' => '1'], ['slug' => 'foo', 'version' => ''], ['slug' => 'foo', 'version' => '1']]);
        $this->assertCount(1, $f);
        $this->assertSame('foo 1: A (fixed in 2.1)', $f[0]->evidence);
    }

    public function test_long_evidence_capped_safely_and_keeps_suffix(): void
    {
        $t = str_repeat('Уязвимость межсайтовый скриптинг ', 5);
        $c = new VulnChecks($this->index([], ['foo' => [$this->e($t, '2', '2.1'), $this->e($t . 'b', '2', '2.1'), $this->e($t . 'c', '2', '2.1')]]));
        $f = $c->forSoftware('plugin', [['slug' => 'foo', 'version' => '1.0']]);
        $ev = $f[0]->evidence;
        $this->assertLessThanOrEqual(200, mb_strlen($ev));
        $this->assertTrue(mb_check_encoding($ev, 'UTF-8'));
        $this->assertStringEndsWith(' (fixed in 2.1)', $ev);
        $this->assertStringStartsWith('foo 1.0: Уязвимость', $ev);
    }

    public function test_long_evidence_no_fix_suffix_kept(): void
    {
        $c = new VulnChecks($this->index([], ['foo' => [$this->e(str_repeat('x', 300), '2', null)]]));
        $ev = $c->forSoftware('plugin', [['slug' => 'foo', 'version' => '1.0']])[0]->evidence;
        $this->assertSame(200, mb_strlen($ev));
        $this->assertStringEndsWith(' (no fix yet)', $ev);
    }

    private function ev(array $entries): string
    {
        $c = new VulnChecks($this->index([], ['foo' => $entries]));
        return $c->forSoftware('plugin', [['slug' => 'foo', 'version' => '1.0']])[0]->evidence;
    }

    public function test_mixed_one_unpatched(): void
    {
        $this->assertSame('foo 1.0: A; B (fixed in 2.1, one issue has no fix yet)',
            $this->ev([$this->e('A', '2', '2.1'), $this->e('B', '2', null)]));
    }

    public function test_mixed_several_unpatched(): void
    {
        $this->assertSame('foo 1.0: A; B; C (fixed in 2.1, some issues have no fix yet)',
            $this->ev([$this->e('A', '2', '2.1'), $this->e('B', '2', null), $this->e('C', '2', null)]));
    }

    public function test_highest_patch_uses_version_compare(): void
    {
        $this->assertStringEndsWith('(fixed in 2.10)', $this->ev([$this->e('A', '3', '2.9'), $this->e('B', '3', '2.10')]));
        $this->assertStringEndsWith('(fixed in 2.10)', $this->ev([$this->e('A', '3', '2.10'), $this->e('B', '3', '2.9')]));
    }

    public function test_equal_normalized_patch_is_consistent(): void
    {
        $a = $this->ev([$this->e('A', '3', '2.1'), $this->e('B', '3', '2.1.0')]);
        $b = $this->ev([$this->e('A', '3', '2.1'), $this->e('B', '3', '2.1.0')]);
        $this->assertSame($a, $b);
        $this->assertMatchesRegularExpression('/\(fixed in 2\.1(\.0)?\)$/', $a);
    }

    public function test_highest_patch_on_fourth_hit(): void
    {
        $ev = $this->ev([$this->e('A', '3', '2.1'), $this->e('B', '3', '2.2'), $this->e('C', '3', '2.3'), $this->e('D', '3', '2.4')]);
        $this->assertSame('foo 1.0: A; B; C (fixed in 2.4)', $ev);
    }

    public function test_overlapping_ranges_dedupe_titles(): void
    {
        $ev = $this->ev([$this->e('A', '3', '2.1'), $this->e('A', '5', '2.1'), $this->e('B', '3', '2.1'), $this->e('C', '3', '2.1'), $this->e('D', '3', '2.1')]);
        $this->assertSame('foo 1.0: A; B; C (fixed in 2.1)', $ev);
        $ev2 = $this->ev([$this->e('A', '3', null), $this->e('A', '5', null)]);
        $this->assertSame('foo 1.0: A (no fix yet)', $ev2);
    }

    public function test_empty_link_and_notice_fall_back(): void
    {
        $bad = $this->e('A', '3', '2.1', '');
        $bad['notice_id'] = 99;
        $good = $this->e('B', '3', '2.1', 'https://wf.example/second');
        $f = (new VulnChecks($this->index([], ['foo' => [$bad, $good]])))->forSoftware('plugin', [['slug' => 'foo', 'version' => '1']])[0];
        $this->assertSame('https://wf.example/second', $f->meta['link']);
        $this->assertSame('Wordfence notice', $f->meta['notice']);

        $f2 = (new VulnChecks($this->index([], ['foo' => [$bad]])))->forSoftware('plugin', [['slug' => 'foo', 'version' => '1']])[0];
        $this->assertSame('https://www.wordfence.com/threat-intel/vulnerabilities/', $f2->meta['link']);
        $this->assertSame('Vulnerability data provided by Wordfence Intelligence (Defiant, Inc.).', $f2->meta['notice']);
    }

    public function test_very_long_slug_keeps_suffix(): void
    {
        $slug = str_repeat('s', 400);
        $c = new VulnChecks($this->index([], [$slug => [$this->e('A', '*', '2.1'), $this->e('B', '*', null), $this->e('C', '*', null)]]));
        $ev = $c->forSoftware('plugin', [['slug' => $slug, 'version' => str_repeat('1', 300)]])[0]->evidence;
        $this->assertLessThanOrEqual(200, mb_strlen($ev));
        $this->assertStringEndsWith('(fixed in 2.1, some issues have no fix yet)', $ev);
    }

    public function test_missing_title_no_warning(): void
    {
        $e = $this->e('', '3', '2.1');
        unset($e['title']);
        $this->assertSame('foo 1.0:  (fixed in 2.1)', $this->ev([$e]));
    }

    public function test_same_slug_twice_gives_one_finding(): void
    {
        $c = new VulnChecks($this->index([], ['foo' => [$this->e('A', '3', '2.1')]]));
        $this->assertCount(1, $c->forSoftware('plugin', [['slug' => 'foo', 'version' => '1'], ['slug' => 'foo', 'version' => '1']]));
    }
}
