<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Vulns;

use JsonMachine\Items;
use JsonMachine\JsonDecoder\ExtJsonDecoder;
use PHPUnit\Framework\TestCase;
use SiteDoctor\Vulns\IndexBuilder;

final class IndexBuilderTest extends TestCase
{
    private function build(): IndexBuilder
    {
        $b = new IndexBuilder();
        $items = Items::fromFile(__DIR__ . '/../fixtures/wordfence-sample.json', ['decoder' => new ExtJsonDecoder(true)]);
        foreach ($items as $id => $record) {
            $b->add((string) $id, $record);
        }
        return $b;
    }

    public function test_builds_ranges_and_patched(): void
    {
        $b = $this->build();
        $a = $b->toArray();
        $e = $a['plugin']['plugin-a'][0];
        $this->assertSame('Plugin A XSS', $e['title']);
        $this->assertSame('*', $e['from']);
        $this->assertSame('1.2.3', $e['to']);
        $this->assertTrue($e['to_inclusive']);
        $this->assertSame('1.2.4', $e['patched']);
        $this->assertSame(6.4, $e['cvss']);
        $this->assertSame('https://www.wordfence.com/threat-intel/vulnerabilities/id/aaaa-1', $e['link']);
        $this->assertNull($a['plugin']['plugin-b'][0]['patched']);
        $this->assertNull($a['plugin']['plugin-b'][0]['cvss']);
        $this->assertSame('https://www.wordfence.com/threat-intel/vulnerabilities/id/custom-link', $a['plugin']['plugin-b'][0]['link']);
        $this->assertSame('theme-c', array_key_first($a['theme']));
        $this->assertSame(5, $a['records']);
        $this->assertSame(5, $b->count());
        $this->assertIsInt($a['built_at']);
    }

    public function test_skips_informational(): void
    {
        $this->assertArrayNotHasKey('plugin-e', $this->build()->toArray()['plugin']);
    }

    public function test_core_slug_wordpress(): void
    {
        $this->assertArrayHasKey('wordpress', $this->build()->toArray()['core']);
    }

    public function test_notice_includes_defiant_and_mitre(): void
    {
        $a = $this->build()->toArray();
        $n = $a['notices'][$a['plugin']['plugin-a'][0]['notice_id']];
        $this->assertStringContainsString('subject to copyright', $n);
        $this->assertStringContainsString('Defiant Inc.', $n);
        $this->assertStringContainsString('MITRE Corporation', $n);
    }

    public function test_notices_stored_once(): void
    {
        $a = $this->build()->toArray();
        $this->assertCount(1, $a['notices']);
    }

    public function test_patched_is_lowest_of_several(): void
    {
        $b = new IndexBuilder();
        $b->add('x', ['title' => 't', 'software' => [['type' => 'plugin', 'slug' => 'p',
            'affected_versions' => ['a' => ['from_version' => '*', 'from_inclusive' => true, 'to_version' => '2.0', 'to_inclusive' => true]],
            'patched_versions' => ['2.10', '2.1.0', '3.0']]]]);
        $this->assertSame('2.1.0', $b->toArray()['plugin']['p'][0]['patched']);
        $b->add('y', ['title' => 'no software']);
        $this->assertSame(1, $b->count());
    }
}
