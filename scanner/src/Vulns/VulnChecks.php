<?php
declare(strict_types=1);

namespace SiteDoctor\Vulns;

use SiteDoctor\Findings\Finding;

/** Turns lookups in an already-loaded VulnIndex into findings. */
final class VulnChecks
{
    private const MAX_EVIDENCE = 200;
    private const MAX_TITLES = 3;
    private const FALLBACK_LINK = 'https://www.wordfence.com/threat-intel/vulnerabilities/';
    private const FALLBACK_NOTICE = 'Vulnerability data provided by Wordfence Intelligence (Defiant, Inc.).';

    public function __construct(private VulnIndex $index)
    {
    }

    public function checked(): bool
    {
        return $this->index->isFresh();
    }

    /** @return list<Finding> */
    public function forCore(?string $version): array
    {
        if ($version === null || $version === '') {
            return [];
        }
        $f = $this->finding('vulnerable_core', 'core', 'wordpress', $version);
        return $f === null ? [] : [$f];
    }

    /**
     * @param list<array{slug:string, version:string, name?:string}> $items
     * @return list<Finding>
     */
    public function forSoftware(string $type, array $items): array
    {
        if (!in_array($type, ['plugin', 'theme'], true)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($items as $item) {
            $slug = (string) ($item['slug'] ?? '');
            $version = (string) ($item['version'] ?? '');
            if ($slug === '' || $version === '') {
                continue;
            }
            if (isset($seen[$slug])) {
                continue;
            }
            $seen[$slug] = true;
            $f = $this->finding('vulnerable_' . $type, $type, $slug, $version);
            if ($f !== null) {
                $out[] = $f;
            }
        }
        return $out;
    }

    private function finding(string $id, string $type, string $slug, string $version): ?Finding
    {
        if (!$this->index->isFresh()) {
            return null;
        }
        $hits = $this->index->lookup($type, $slug, $version);
        if ($hits === []) {
            return null;
        }

        $titles = [];
        $fixed = null;
        $unpatchedTitles = [];
        foreach ($hits as $h) {
            $title = (string) ($h['title'] ?? '');
            $p = $h['patched'] ?? null;
            if (!is_string($p) || $p === '') {
                $unpatchedTitles[$title] = true;
            } elseif ($fixed === null || version_compare(VulnIndex::normalize($p), VulnIndex::normalize($fixed)) > 0) {
                $fixed = $p;
            }
            if ($title !== '' && !in_array($title, $titles, true)) {
                $titles[] = $title;
            }
        }
        $titles = array_slice($titles, 0, self::MAX_TITLES);

        $unpatched = count($unpatchedTitles);
        if ($fixed === null) {
            $suffix = ' (no fix yet)';
        } elseif ($unpatched === 0) {
            $suffix = ' (fixed in ' . $fixed . ')';
        } elseif ($unpatched === 1) {
            $suffix = ' (fixed in ' . $fixed . ', one issue has no fix yet)';
        } else {
            $suffix = ' (fixed in ' . $fixed . ', some issues have no fix yet)';
        }

        $prefix = mb_substr($slug, 0, 60) . ' ' . mb_substr($version, 0, 30) . ': ';
        $room = max(0, self::MAX_EVIDENCE - mb_strlen($prefix) - mb_strlen($suffix));
        $list = implode('; ', $titles);
        if (mb_strlen($list) > $room) {
            $list = $room > 3 ? mb_substr($list, 0, $room - 3) . '...' : mb_substr($list, 0, $room);
        }
        $evidence = $prefix . $list . $suffix;

        $link = '';
        $notice = '';
        foreach ($hits as $h) {
            $link = $link !== '' ? $link : (string) ($h['link'] ?? '');
            $notice = $notice !== '' ? $notice : (string) ($h['notice'] ?? '');
        }

        return new Finding($id, $evidence, [
            'link' => $link !== '' ? $link : self::FALLBACK_LINK,
            'notice' => $notice !== '' ? $notice : self::FALLBACK_NOTICE,
        ]);
    }
}
