<?php

declare(strict_types=1);

namespace SiteDoctor;

use SiteDoctor\Findings\Catalog;
use SiteDoctor\Findings\Finding;

final class Scorer
{
    private const WEIGHTS = [
        'security' => 30,
        'updates' => 25,
        'speed' => 20,
        'stability' => 15,
        'seo' => 10,
    ];

    private const POINTS = ['red' => 25, 'yellow' => 10];

    public function __construct(private readonly Catalog $catalog)
    {
    }

    /**
     * @param list<Finding> $findings
     * @param array<string, string> $areaStatus area => checked|partial|not_checked
     * @return array{score: ?int, verdict: ?string, areas: array<string, array{score: ?int, status: string}>}
     */
    public function score(array $findings, array $areaStatus): array
    {
        $loss = array_fill_keys(array_keys(self::WEIGHTS), 0);
        foreach ($findings as $finding) {
            $entry = $this->catalog->get($finding->id);
            $loss[$entry['area']] += $entry['points'] ?? self::POINTS[$entry['severity']] ?? 0;
        }

        $areas = [];
        $weighted = 0;
        $totalWeight = 0;
        foreach (self::WEIGHTS as $area => $weight) {
            $status = $areaStatus[$area] ?? 'not_checked';
            if ($status === 'not_checked') {
                $areas[$area] = ['score' => null, 'status' => $status];
                continue;
            }
            $areaScore = max(0, 100 - $loss[$area]);
            $areas[$area] = ['score' => $areaScore, 'status' => $status];
            $weighted += $areaScore * $weight;
            $totalWeight += $weight;
        }

        if ($totalWeight === 0) {
            return ['score' => null, 'verdict' => null, 'areas' => $areas];
        }
        $score = (int) round($weighted / $totalWeight);
        return ['score' => $score, 'verdict' => $this->verdictFor($score), 'areas' => $areas];
    }

    public function verdictFor(int $score): string
    {
        if ($score >= 80) {
            return 'Healthy';
        }
        return $score >= 50 ? 'Needs attention' : 'At risk';
    }
}
