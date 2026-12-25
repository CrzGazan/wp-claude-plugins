<?php
declare(strict_types=1);

namespace SiteDoctor\Deep;

use SiteDoctor\Checks\UpdatesChecks;
use SiteDoctor\Findings\Finding;
use SiteDoctor\WpLatest;

/** Turns the owner's inside health report into findings. */
final class InsideChecks
{
    /** @var callable():int */
    private $now;

    public function __construct(private WpLatest $latest, ?callable $now = null)
    {
        $this->now = $now ?? static fn (): int => time();
    }

    /** @return array{findings: list<Finding>, status: array<string,string>} */
    public function run(InsideReport $r): array
    {
        $f = [];
        $add = static function (string $id, string $evidence = '', array $meta = []) use (&$f): void {
            $f[] = new Finding($id, mb_substr($evidence, 0, 200), $meta);
        };

        // Updates
        $withUpdate = [];
        $inactivePlugins = 0;
        $activePlugins = 0;
        foreach ($r->plugins as $p) {
            if (isset($p['update']) && is_string($p['update']) && $p['update'] !== '') {
                $withUpdate[] = (string) ($p['slug'] ?? '');
            }
            if (($p['active'] ?? false) === true) {
                $activePlugins++;
            } else {
                $inactivePlugins++;
            }
        }
        if (count($withUpdate) >= 5) {
            $add('many_plugin_updates_waiting', count($withUpdate) . ' plugin updates waiting: ' . implode(', ', array_slice($withUpdate, 0, 5)));
        } elseif ($withUpdate !== []) {
            $add('plugin_updates_waiting', implode(', ', $withUpdate));
        }
        $themeUpdates = [];
        $active = is_array($r->themes['active'] ?? null) ? $r->themes['active'] : [];
        if (isset($active['update']) && is_string($active['update']) && $active['update'] !== '') {
            $themeUpdates[] = (string) ($active['name'] ?? $active['slug'] ?? '');
        }
        // A child theme's parent theme runs the site too, so its update counts.
        $parent = is_array($r->themes['parent'] ?? null) ? $r->themes['parent'] : [];
        if (isset($parent['update']) && is_string($parent['update']) && $parent['update'] !== '') {
            $themeUpdates[] = (string) ($parent['name'] ?? $parent['slug'] ?? '') . ' (parent theme)';
        }
        if ($themeUpdates !== []) {
            $add('theme_update_waiting', implode(', ', $themeUpdates));
        }
        $phpVersion = $r->php['version'] ?? null;
        $phpVersion = is_string($phpVersion) ? $phpVersion : '';
        $support = PhpSupport::status($phpVersion, (int) ($this->now)());
        if ($support === 'security') {
            $add('php_security_only', $phpVersion, ['date' => (string) PhpSupport::securityUntil($phpVersion)]);
        } elseif ($support === 'eol') {
            $add('php_end_of_life', $phpVersion);
        }
        if (($r->wp['core_auto_updates'] ?? null) === 'off') {
            $add('core_auto_updates_off');
        }
        $wpVersion = $r->wp['version'] ?? null;
        if (is_string($wpVersion) && preg_match('/^\d+(\.\d+)*$/', $wpVersion) === 1) {
            $latest = $this->latest->version();
            if ($latest !== null) {
                $id = UpdatesChecks::outdatedId($wpVersion, $latest);
                if ($id !== null) {
                    $add($id, $wpVersion . ' (latest ' . $latest . ')');
                }
            }
        }

        // Security
        if (($r->users['admin_login_exists'] ?? false) === true) {
            $add('admin_username_exists');
        }
        $admins = $r->users['admin_count'] ?? null;
        if (is_int($admins) && $admins > 3) {
            $add('too_many_admins', $admins . ' administrator accounts');
        }
        if (($r->flags['file_edit_disabled'] ?? false) !== true) {
            $add('file_editing_on');
        }
        if (($r->flags['wp_debug'] ?? false) === true && ($r->flags['debug_display'] ?? false) === true) {
            $add('debug_display_on');
        }
        if ($inactivePlugins >= 3) {
            $add('inactive_plugins', $inactivePlugins . ' inactive plugins');
        }
        $parentSlug = is_array($r->themes['parent'] ?? null) ? (string) ($r->themes['parent']['slug'] ?? '') : '';
        $inactiveThemes = [];
        foreach (is_array($r->themes['inactive'] ?? null) ? $r->themes['inactive'] : [] as $t) {
            // A parent theme of the active child theme is in use, never "unused".
            if ($parentSlug !== '' && is_array($t) && ($t['slug'] ?? null) === $parentSlug) {
                continue;
            }
            $inactiveThemes[] = $t;
        }
        $nonDefault = 0;
        foreach ($inactiveThemes as $t) {
            $slug = is_array($t) ? ($t['slug'] ?? '') : '';
            if (!is_string($slug) || !str_starts_with($slug, 'twenty')) {
                $nonDefault++;
            }
        }
        if ($nonDefault >= 2 || count($inactiveThemes) >= 3) {
            $add('inactive_themes', count($inactiveThemes) . ' unused themes');
        }

        // Speed
        $autoload = $r->db['autoload_kb'] ?? null;
        if (is_int($autoload) || is_float($autoload)) {
            if ($autoload > 3072) {
                $add('autoload_very_large', (int) $autoload . ' KB of autoloaded data');
            } elseif ($autoload > 1024) {
                $add('autoload_large', (int) $autoload . ' KB of autoloaded data');
            }
        }
        $size = $r->db['size_mb'] ?? null;
        if ((is_int($size) || is_float($size)) && $size > 1024) {
            $add('database_large', (int) $size . ' MB database');
        }
        if (!$r->objectCache && ($activePlugins >= 20 || $r->woocommerce)) {
            $add('no_object_cache', $r->woocommerce ? 'WooCommerce store, no object cache' : $activePlugins . ' active plugins, no object cache');
        }
        $cron = $r->db['cron_overdue'] ?? null;
        if (is_int($cron) && $cron > 0) {
            $add('cron_overdue', $cron === 1 ? '1 scheduled task is late' : $cron . ' scheduled tasks are late');
        }

        // Stability
        if ($r->errors !== null) {
            $fatal = $r->errors['fatal'] ?? 0;
            $fatal = is_int($fatal) ? $fatal : 0;
            $other = 0;
            foreach (['warning', 'notice', 'deprecated'] as $k) {
                $v = $r->errors[$k] ?? 0;
                $other += is_int($v) ? $v : 0;
            }
            if ($fatal > 0) {
                $add('php_fatal_errors', $fatal === 1 ? '1 fatal PHP error in the log' : $fatal . ' fatal PHP errors in the log');
            } elseif ($other > 0) {
                $add('php_errors_logged', $other === 1 ? '1 PHP warning or notice in the log' : $other . ' PHP warnings or notices in the log');
            }
        }
        $critical = [];
        foreach ($r->siteHealth as $item) {
            if (is_array($item) && ($item['status'] ?? null) === 'critical' && is_string($item['test'] ?? null)) {
                $critical[] = $item['test'];
            }
        }
        if ($critical !== []) {
            $add('site_health_critical', implode(', ', array_slice($critical, 0, 5)));
        }
        if (!$r->backupPlugin) {
            $add('no_backup_plugin');
        }
        $mem = $r->php['memory_limit_mb'] ?? null;
        if ((is_int($mem) || is_float($mem)) && $mem > 0 && $mem < 128) {
            $add('low_memory_limit', (int) $mem . ' MB PHP memory limit');
        }
        if ($r->diskFreeMb !== null && $r->diskFreeMb >= 0 && $r->diskFreeMb < 1024) {
            $add('low_disk_space', $r->diskFreeMb . ' MB free on the disk');
        }

        // SEO
        if (($r->flags['search_discouraged'] ?? false) === true) {
            $add('search_engines_discouraged');
        }
        if (($r->flags['plain_permalinks'] ?? false) === true) {
            $add('plain_permalinks');
        }

        return [
            'findings' => $f,
            'status' => ['updates' => 'checked', 'security' => 'checked', 'speed' => 'checked', 'stability' => 'checked', 'seo' => 'checked'],
        ];
    }
}
