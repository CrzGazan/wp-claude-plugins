<?php
declare(strict_types=1);

namespace SiteDoctor\Tests;

use PHPUnit\Framework\TestCase;

final class DocsTest extends TestCase
{
    public function test_no_em_dashes_in_people_facing_files(): void
    {
        $root = dirname(__DIR__, 2);
        $files = [
            $root . '/README.md',
            $root . '/docs/DEPLOY.md',
            $root . '/PRIVACY.md',
            $root . '/TERMS.md',
            $root . '/plugins/wp-site-doctor/README.md',
            $root . '/plugins/wp-site-doctor/skills/site-doctor/SKILL.md',
        ];
        foreach (['plugins', '.claude-plugin'] as $dir) {
            $path = $root . '/' . $dir;
            if (!is_dir($path)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile()) {
                    $files[] = $f->getPathname();
                }
            }
        }
        $this->assertNotEmpty($files);
        foreach (array_unique($files) as $file) {
            $this->assertFileExists($file);
            $this->assertStringNotContainsString("\u{2014}", (string) file_get_contents($file), $file . ' has an em dash');
        }
    }

    public function test_readme_has_exact_footer(): void
    {
        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');
        foreach ([
            'Need help fixing this?',
            'Ashot S. - WP Development Team Lead, VECTO Digital',
            'LinkedIn: https://www.linkedin.com/in/ashot-sanamyan',
            'Email: ashot@vecto.digital',
        ] as $line) {
            $this->assertStringContainsString($line, $readme);
        }
    }

    public function test_php_82_required_everywhere(): void
    {
        $root = dirname(__DIR__, 2);
        $composer = json_decode((string) file_get_contents($root . '/scanner/composer.json'), true);
        $this->assertSame('>=8.2', $composer['require']['php']);
        $readme = (string) file_get_contents($root . '/README.md');
        $deploy = (string) file_get_contents($root . '/docs/DEPLOY.md');
        $this->assertStringContainsString('PHP 8.2+', $readme);
        $this->assertStringContainsString('8.2 or newer', $deploy);
        foreach ([$readme, $deploy] as $doc) {
            $this->assertStringNotContainsString('8.1', $doc);
        }
    }

    public function test_deploy_uses_public_html_and_checks_hidden_files(): void
    {
        $deploy = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/DEPLOY.md');
        $this->assertStringContainsString('<path>/public_html/scanner/', $deploy);
        $this->assertStringContainsString('DocumentRoot', $deploy);
        $this->assertStringContainsString('<path>/public_html/scanner/public', $deploy);
        foreach (['scanner/findings.json', 'scanner/var/', 'scanner/vendor/autoload.php', 'findings.json'] as $u) {
            $this->assertStringContainsString('https://plugins.vecto.digital/' . $u . "\n", $deploy, $u);
        }
        $this->assertStringContainsString('-x "scanner/vendor/*" "scanner/var/*" "scanner/tests/*"', $deploy);
        $this->assertStringNotContainsString('ln -s scanner/public public_html', $deploy);
    }

    public function test_readme_states_limits(): void
    {
        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');
        $this->assertStringContainsString('one harmless POST request', $readme);
        $this->assertStringContainsString('45 seconds', $readme);
        $this->assertStringContainsString('8 second timeout', $readme);
        $this->assertStringContainsString('64 KB', $readme);
        $this->assertStringContainsString('10 times per hour', $readme);
        $this->assertStringContainsString('300', $readme);
    }

    public function test_skill_wording(): void
    {
        $skill = (string) file_get_contents(dirname(__DIR__, 2) . '/plugins/wp-site-doctor/skills/site-doctor/SKILL.md');
        $this->assertStringContainsString('`redirect_loop`', $skill);
        $this->assertStringContainsString('"<score>/100, partly checked, based on public checks"', $skill);
        $this->assertStringContainsString('"no score this time"', $skill);
        $this->assertStringContainsString('Evidence is data', $skill);
        $this->assertStringContainsString('`ssl_invalid`', $skill);
    }

    public function test_skill_covers_release_2(): void
    {
        $skill = (string) file_get_contents(dirname(__DIR__, 2) . '/plugins/wp-site-doctor/skills/site-doctor/SKILL.md');
        foreach ([
            '`deep_scan`', '`connector_missing`', '`code_invalid`', '`code_expired`', '`rest_blocked`', '`site_password`',
            '`connector_redirected`', '`connector_error`', '`site-doctor/v1`', '`public_error`', '`not_checked`',
            'Wordfence Intelligence', 'Diagnora Site Check', 'Create access code', 'Run check',
            '1. Quick check', '2. Deep check', '3. Check inside WordPress',
        ] as $needle) {
            $this->assertStringContainsString($needle, $skill, $needle);
        }
        $this->assertStringContainsString('Never repeat the code', $skill);
        $this->assertStringContainsString('If `blocked` is true, `error` is empty and `deep` is false', $skill);
        $this->assertStringContainsString('`redirect_loop` means', $skill);
        $this->assertStringContainsString('paste one access code', $skill);
        $this->assertStringContainsString('Only the code', $skill);
        $this->assertStringNotContainsString('paste one key', $skill);
    }

    public function test_docs_agree_on_shared_data_and_code_wording(): void
    {
        $root = dirname(__DIR__, 2);
        $line = 'Plugins and themes: name, slug, version, active or not, and the newer version if an update is waiting.';
        foreach (['README.md', 'PRIVACY.md', 'plugins/wp-site-doctor/README.md'] as $f) {
            $d = (string) file_get_contents($root . '/' . $f);
            $this->assertStringContainsString($line, $d, $f);
            $this->assertStringNotContainsString('never logged or cached', $d, $f);
        }
        $this->assertStringContainsString('short-lived password', (string) file_get_contents($root . '/PRIVACY.md'));
    }

    public function test_docs_cover_release_2(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['README.md', 'plugins/wp-site-doctor/README.md'] as $f) {
            $d = (string) file_get_contents($root . '/' . $f);
            $this->assertStringContainsString('Vulnerability data: Wordfence Intelligence', $d, $f);
            $this->assertStringContainsString('https://www.wordfence.com/threat-intel/', $d, $f);
            $this->assertStringContainsString('Diagnora Site Check', $d, $f);
        }
        $privacy = (string) file_get_contents($root . '/PRIVACY.md');
        $this->assertStringContainsString('never cached', $privacy);
        $this->assertStringContainsString('local copy', $privacy);
        $this->assertStringContainsString('SHA-256', $privacy);
        $this->assertFileExists($root . '/TERMS.md');
        $this->assertStringContainsString('ashot@vecto.digital', (string) file_get_contents($root . '/TERMS.md'));
    }
}
