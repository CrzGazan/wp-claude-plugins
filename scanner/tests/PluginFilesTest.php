<?php
declare(strict_types=1);

namespace SiteDoctor\Tests;

use PHPUnit\Framework\TestCase;

final class PluginFilesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    private function json(string $rel): array
    {
        $data = json_decode((string) file_get_contents($this->root . '/' . $rel), true);
        $this->assertIsArray($data, $rel . ' must parse');
        return $data;
    }

    public function test_findings_copies_match_shared(): void
    {
        $shared = file_get_contents($this->root . '/shared/findings.json');
        $this->assertFileDoesNotExist($this->root . '/plugins/wp-site-doctor/skills/site-doctor/findings.json');
        $this->assertSame($shared, file_get_contents($this->root . '/scanner/findings.json'));
    }

    public function test_json_files_parse(): void
    {
        foreach (['.claude-plugin/marketplace.json', 'plugins/wp-site-doctor/.claude-plugin/plugin.json', 'plugins/wp-site-doctor/.mcp.json'] as $f) {
            $this->json($f);
        }
        $m = $this->json('.claude-plugin/marketplace.json');
        $this->assertSame('ashot-wp-plugins', $m['name']);
        $this->assertSame('./plugins/wp-site-doctor', $m['plugins'][0]['source']);
        $p = $this->json('plugins/wp-site-doctor/.claude-plugin/plugin.json');
        $this->assertSame('wp-site-doctor', $p['name']);
        $this->assertSame('GPL-2.0-or-later', $p['license']);
    }

    public function test_mcp_url_exact(): void
    {
        $c = $this->json('plugins/wp-site-doctor/.mcp.json');
        $this->assertSame('https://plugins.vecto.digital/site-doctor/mcp', $c['mcpServers']['site-doctor']['url']);
        $this->assertSame('http', $c['mcpServers']['site-doctor']['type']);
    }

    public function test_versions_match(): void
    {
        $src = (string) file_get_contents($this->root . '/scanner/src/Mcp/Server.php');
        $this->assertSame(1, preg_match("/'serverInfo'\s*=>\s*\[[^\]]*'version'\s*=>\s*'([^']+)'/", $src, $m));
        $p = $this->json('plugins/wp-site-doctor/.claude-plugin/plugin.json');
        $this->assertSame($m[1], $p['version']);
        $this->assertSame('0.1.0', $p['version']);
    }

    public function test_skill_has_exact_footer(): void
    {
        $skill = (string) file_get_contents($this->root . '/plugins/wp-site-doctor/skills/site-doctor/SKILL.md');
        $footer = "Need help fixing this?\nAshot S. - WP Development Team Lead, VECTO Digital\n"
            . "LinkedIn: https://www.linkedin.com/in/ashot-sanamyan-b44a92281\nEmail: sitedoctor@vecto.digital";
        $this->assertStringContainsString($footer, $skill);
        $this->assertStringStartsWith("---\nname: site-doctor\n", $skill);
    }

    public function test_no_em_dash_in_plugin_files(): void
    {
        $n = 0;
        foreach (['plugins', '.claude-plugin', 'bin'] as $d) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/' . $d, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $n++;
                $this->assertStringNotContainsString("\u{2014}", (string) file_get_contents($file->getPathname()), $file->getPathname());
            }
        }
        $this->assertGreaterThan(3, $n);
    }
}
