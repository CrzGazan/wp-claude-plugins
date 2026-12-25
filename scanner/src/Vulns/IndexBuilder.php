<?php
declare(strict_types=1);

namespace SiteDoctor\Vulns;

/** Turns Wordfence Intelligence feed records into a small lookup index. */
final class IndexBuilder
{
    private const TYPES = ['core', 'plugin', 'theme'];

    /** @var array<string, array<string, list<array<string, mixed>>>> */
    private array $index = ['core' => [], 'plugin' => [], 'theme' => []];
    private int $count = 0;
    /** @var list<string> */
    private array $notices = [];
    /** @var array<string, int> */
    private array $noticeIds = [];

    /** @param array<string, mixed> $record */
    public function add(string $id, array $record): void
    {
        if (!empty($record['informational'])) {
            return;
        }
        $title = (string) ($record['title'] ?? '');
        $cvss = isset($record['cvss']['score']) && is_numeric($record['cvss']['score'])
            ? (float) $record['cvss']['score'] : null;
        $link = $this->link($id, $record['references'] ?? []);
        $noticeId = $this->noticeId($this->notice($record['copyrights'] ?? []));

        $added = false;
        foreach ($record['software'] ?? [] as $sw) {
            $type = $sw['type'] ?? '';
            if (!in_array($type, self::TYPES, true)) {
                continue;
            }
            $slug = $type === 'core' ? 'wordpress' : (string) ($sw['slug'] ?? '');
            if ($slug === '') {
                continue;
            }
            $patched = $this->lowest($sw['patched_versions'] ?? []);
            foreach ($sw['affected_versions'] ?? [] as $range) {
                $this->index[$type][$slug][] = [
                    'title' => $title,
                    'from' => (string) ($range['from_version'] ?? '*'),
                    'from_inclusive' => (bool) ($range['from_inclusive'] ?? true),
                    'to' => (string) ($range['to_version'] ?? '*'),
                    'to_inclusive' => (bool) ($range['to_inclusive'] ?? true),
                    'patched' => $patched,
                    'cvss' => $cvss,
                    'link' => $link,
                    'notice_id' => $noticeId,
                ];
                $added = true;
            }
        }
        if ($added) {
            $this->count++;
        }
    }

    public function count(): int
    {
        return $this->count;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['built_at' => time(), 'records' => $this->count, 'notices' => $this->notices] + $this->index;
    }

    /**
     * The sharded form: meta plus one array per shard name ("plugin-3f").
     *
     * @return array{meta: array<string, mixed>, shards: array<string, array<string, list<array<string, mixed>>>>}
     */
    public function toShards(): array
    {
        $shards = [];
        foreach (self::TYPES as $type) {
            foreach ($this->index[$type] as $slug => $entries) {
                $shards[VulnIndex::shardName($type, (string) $slug)][(string) $slug] = $entries;
            }
        }
        ksort($shards);
        return [
            'meta' => ['built_at' => time(), 'records' => $this->count, 'format' => 2, 'notices' => $this->notices],
            'shards' => $shards,
        ];
    }

    private function noticeId(string $notice): int
    {
        if (!isset($this->noticeIds[$notice])) {
            $this->noticeIds[$notice] = count($this->notices);
            $this->notices[] = $notice;
        }
        return $this->noticeIds[$notice];
    }

    /** @param mixed $refs */
    private function link(string $id, $refs): string
    {
        if (is_array($refs)) {
            foreach ($refs as $ref) {
                if (is_string($ref) && str_starts_with($ref, 'https://www.wordfence.com/threat-intel/vulnerabilities/')) {
                    return $ref;
                }
            }
        }
        return 'https://www.wordfence.com/threat-intel/vulnerabilities/id/' . $id;
    }

    /** @param mixed $c */
    private function notice($c): string
    {
        if (!is_array($c)) {
            return '';
        }
        $parts = [];
        foreach ([$c['message'] ?? null, $c['defiant']['notice'] ?? null, $c['mitre']['notice'] ?? null] as $p) {
            if (is_string($p) && $p !== '') {
                $parts[] = $p;
            }
        }
        return implode(' ', $parts);
    }

    /** @param mixed $versions */
    private function lowest($versions): ?string
    {
        $best = null;
        if (is_array($versions)) {
            foreach ($versions as $v) {
                if (is_string($v) && $v !== '' && ($best === null || version_compare(VulnIndex::normalize($v), VulnIndex::normalize($best), '<'))) {
                    $best = $v;
                }
            }
        }
        return $best;
    }
}
