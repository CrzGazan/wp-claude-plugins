<?php

declare(strict_types=1);

namespace SiteDoctor\Tests;

use PHPUnit\Framework\TestCase;
use SiteDoctor\ScanSlots;

final class ScanSlotsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sd-ss-' . uniqid('', true);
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

    public function test_sixth_slot_is_null_until_one_released(): void
    {
        $slots = new ScanSlots($this->dir);
        $held = [];
        for ($i = 0; $i < 5; $i++) {
            $h = $slots->acquire();
            $this->assertNotNull($h);
            $held[] = $h;
        }
        $this->assertNull($slots->acquire());
        $slots->release(array_pop($held));
        $again = $slots->acquire();
        $this->assertNotNull($again);
        $this->assertNull($slots->acquire());
        $slots->release($again);
        foreach ($held as $h) {
            $slots->release($h);
        }
    }

    public function test_second_instance_sees_same_slots(): void
    {
        $a = new ScanSlots($this->dir, 1);
        $b = new ScanSlots($this->dir, 1);
        $h = $a->acquire();
        $this->assertNotNull($h);
        $this->assertNull($b->acquire());
        $a->release($h);
        $this->assertNotNull($h2 = $b->acquire());
        $b->release($h2);
    }

    public function test_unusable_dir_logs_once_and_returns_null(): void
    {
        $file = sys_get_temp_dir() . '/sd-ss-file-' . uniqid('', true);
        file_put_contents($file, 'x');
        $log = sys_get_temp_dir() . '/sd-ss-log-' . uniqid('', true);
        $prev = ini_set('error_log', $log);
        try {
            $slots = new ScanSlots($file . '/sub');
            $this->assertNull($slots->acquire());
            $this->assertNull($slots->acquire());
        } finally {
            ini_set('error_log', $prev === false ? '' : $prev);
        }
        $this->assertSame(1, substr_count((string) file_get_contents($log), 'SiteDoctor ScanSlots'));
        unlink($file);
        unlink($log);
    }
}
