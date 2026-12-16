<?php

declare(strict_types=1);

namespace SiteDoctor;

/**
 * Opportunistic cleanup of old files in a storage directory.
 * Never throws.
 */
trait Sweeps
{
    /** @var callable */
    private $sweepRoll;

    private function sweepMaybe(string $dir, int $now): void
    {
        try {
            if (!($this->sweepRoll)()) {
                return;
            }
            foreach (glob($dir . '/*') ?: [] as $file) {
                $base = basename($file);
                $isTmp = strncmp($base, 'tmp', 3) === 0;
                if (!$isTmp && substr($base, -5) !== '.json') {
                    continue;
                }
                $mtime = @filemtime($file);
                if ($mtime === false) {
                    continue;
                }
                if ($now - $mtime > ($isTmp ? 60 : 3600)) {
                    @unlink($file);
                }
            }
        } catch (\Throwable $e) {
            // ignore: cleanup must never break a scan
        }
    }
}
