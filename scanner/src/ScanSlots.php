<?php

declare(strict_types=1);

namespace SiteDoctor;

/**
 * Limits how many scans run at once, using non-blocking flock on slot files.
 * The OS drops the lock if the PHP process ends.
 */
final class ScanSlots
{
    private string $dir;
    private int $max;
    private bool $logged = false;

    public function __construct(string $dir, int $max = 5)
    {
        $this->dir = rtrim($dir, '/');
        $this->max = $max;
    }

    /** Returns a handle object, or null when all slots are busy. */
    public function acquire(): ?object
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            $this->logOnce('cannot create slot dir ' . $this->dir);
            return null;
        }
        $opened = 0;
        for ($i = 0; $i < $this->max; $i++) {
            $fp = @fopen($this->dir . '/slot-' . $i . '.lock', 'c');
            if ($fp === false) {
                continue;
            }
            $opened++;
            if (flock($fp, LOCK_EX | LOCK_NB)) {
                $handle = new \stdClass();
                $handle->fp = $fp;
                return $handle;
            }
            fclose($fp);
        }
        if ($opened === 0) {
            $this->logOnce('cannot open slot files in ' . $this->dir);
        }
        return null;
    }

    private function logOnce(string $msg): void
    {
        if (!$this->logged) {
            $this->logged = true;
            error_log('SiteDoctor ScanSlots: ' . $msg);
        }
    }

    public function release(object $handle): void
    {
        if (isset($handle->fp) && is_resource($handle->fp)) {
            flock($handle->fp, LOCK_UN);
            fclose($handle->fp);
        }
        $handle->fp = null;
    }
}
