<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Deep;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Deep\PhpSupport;

final class PhpSupportTest extends TestCase
{
    private function at(string $date): int
    {
        return (int) strtotime($date . ' 12:00:00 UTC');
    }

    public function test_php_table_today(): void
    {
        $now = $this->at('2026-12-16');
        $this->assertSame('security', PhpSupport::status('8.2', $now));
        $this->assertSame('active', PhpSupport::status('8.4', $now));
        $this->assertSame('eol', PhpSupport::status('8.1', $now));
        $this->assertSame('eol', PhpSupport::status('7.3', $now));
    }

    public function test_full_versions_map_to_branch(): void
    {
        $now = $this->at('2026-12-16');
        $this->assertSame('security', PhpSupport::status('8.2.10', $now));
        $this->assertSame('security', PhpSupport::status('8.2.10-1ubuntu', $now));
    }

    public function test_newer_than_table_is_active(): void
    {
        $this->assertSame('active', PhpSupport::status('9.0.1', $this->at('2026-12-16')));
        $this->assertSame('active', PhpSupport::status('8.6', $this->at('2026-12-16')));
    }

    public function test_garbage_is_unknown(): void
    {
        $this->assertSame('unknown', PhpSupport::status('', 0));
        $this->assertSame('unknown', PhpSupport::status('banana', 0));
    }

    public function test_dates_move_with_now(): void
    {
        $this->assertSame('active', PhpSupport::status('8.2', $this->at('2024-12-30')));
        $this->assertSame('security', PhpSupport::status('8.2', $this->at('2025-06-01')));
        $this->assertSame('eol', PhpSupport::status('8.2', $this->at('2027-01-01')));
        $this->assertSame('security', PhpSupport::status('8.4', $this->at('2027-06-01')));
    }

    public function test_day_boundaries(): void
    {
        $this->assertSame('security', PhpSupport::status('8.2', (int) strtotime('2026-12-31 23:59:59 UTC')));
        $this->assertSame('eol', PhpSupport::status('8.2', (int) strtotime('2027-01-01 00:00:00 UTC')));
        $this->assertSame('active', PhpSupport::status('8.2', (int) strtotime('2024-12-31 23:59:59 UTC')));
        $this->assertSame('security', PhpSupport::status('8.2', (int) strtotime('2025-01-01 00:00:00 UTC')));
    }

    public function test_security_until_is_a_plain_date(): void
    {
        $this->assertSame('31 December 2027', PhpSupport::securityUntil('8.3.14'));
        $this->assertSame('31 December 2026', PhpSupport::securityUntil('8.2.10-1ubuntu'));
        $this->assertNull(PhpSupport::securityUntil('9.9'));
        $this->assertNull(PhpSupport::securityUntil('banana'));
    }

    public function test_updated_constant(): void
    {
        $this->assertSame('2026-12-16', PhpSupport::UPDATED);
    }
}
