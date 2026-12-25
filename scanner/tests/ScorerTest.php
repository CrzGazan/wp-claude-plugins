<?php

declare(strict_types=1);

namespace SiteDoctor\Tests;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Findings\Catalog;
use SiteDoctor\Findings\Finding;
use SiteDoctor\Scorer;

final class ScorerTest extends TestCase
{
    private const ALL_CHECKED = [
        'security' => 'checked', 'updates' => 'checked', 'speed' => 'checked',
        'seo' => 'checked', 'stability' => 'checked',
    ];

    private function scorer(): Scorer
    {
        return new Scorer(Catalog::load(__DIR__ . '/../../shared/findings.json'));
    }

    public function test_no_findings_gives_100_healthy(): void
    {
        $r = $this->scorer()->score([], self::ALL_CHECKED);
        $this->assertSame(100, $r['score']);
        $this->assertSame('Healthy', $r['verdict']);
        $this->assertSame(['score' => 100, 'status' => 'checked'], $r['areas']['security']);
    }

    public function test_one_red_security(): void
    {
        $r = $this->scorer()->score([new Finding('ssl_missing')], self::ALL_CHECKED);
        $this->assertSame(75, $r['areas']['security']['score']);
        $this->assertSame(93, $r['score']);
    }

    public function test_floor_zero(): void
    {
        $f = array_map(fn ($id) => new Finding($id), [
            'ssl_missing', 'ssl_expired', 'exposed_git', 'exposed_debug_log', 'exposed_config_backup',
        ]);
        $r = $this->scorer()->score($f, self::ALL_CHECKED);
        $this->assertSame(0, $r['areas']['security']['score']);
    }

    public function test_not_checked_area_excluded(): void
    {
        $status = self::ALL_CHECKED;
        $status['updates'] = 'not_checked';
        $r = $this->scorer()->score([new Finding('sitemap_missing')], $status);
        $this->assertNull($r['areas']['updates']['score']);
        $this->assertSame('not_checked', $r['areas']['updates']['status']);
        $this->assertSame(90, $r['areas']['seo']['score']);
        $this->assertSame(99, $r['score']);
    }

    public function test_verdict_boundaries(): void
    {
        $s = $this->scorer();
        $this->assertSame('Healthy', $s->verdictFor(80));
        $this->assertSame('Needs attention', $s->verdictFor(79));
        $this->assertSame('Needs attention', $s->verdictFor(50));
        $this->assertSame('At risk', $s->verdictFor(49));
    }

    public function test_a_note_with_zero_points_does_not_lower_the_score(): void
    {
        $r = $this->scorer()->score([new Finding('sitemap_not_checked')], self::ALL_CHECKED);
        $this->assertSame(100, $r['areas']['seo']['score']);
        $this->assertSame(100, $r['score']);
    }

    public function test_all_not_checked_gives_null_score(): void
    {
        $status = array_fill_keys(array_keys(self::ALL_CHECKED), 'not_checked');
        $r = $this->scorer()->score([], $status);
        $this->assertNull($r['score']);
        $this->assertNull($r['verdict']);
    }
}
