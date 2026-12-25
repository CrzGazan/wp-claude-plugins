<?php

declare(strict_types=1);

namespace SiteDoctor\Findings;

use InvalidArgumentException;

final class Catalog
{
    /** @param array<string, array{id:string,area:string,severity:string,title:string,meaning:string,fix:string,points?:int}> $entries */
    private function __construct(private readonly array $entries)
    {
    }

    public static function load(string $path): self
    {
        $json = @file_get_contents($path);
        if ($json === false) {
            throw new InvalidArgumentException("Cannot read findings file: $path");
        }
        $list = json_decode($json, true);
        if (!is_array($list)) {
            throw new InvalidArgumentException("Invalid findings file: $path");
        }
        $entries = [];
        foreach ($list as $entry) {
            $entries[$entry['id']] = $entry;
        }
        return new self($entries);
    }

    /** @return array{id:string,area:string,severity:string,title:string,meaning:string,fix:string,points?:int} */
    public function get(string $id): array
    {
        if (!isset($this->entries[$id])) {
            throw new InvalidArgumentException("Unknown finding id: $id");
        }
        return $this->entries[$id];
    }

    /** @return list<array{id:string,area:string,severity:string,title:string,meaning:string,fix:string,points?:int}> */
    public function all(): array
    {
        return array_values($this->entries);
    }
}
