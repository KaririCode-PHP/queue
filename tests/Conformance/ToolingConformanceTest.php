<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Conformance;

use PHPUnit\Framework\TestCase;

/**
 * Spec V4.3.3 §29.1 (quality gate commands), G4 (declared levels),
 * §31 (root tool configuration) and §32 (supply chain).
 */
final class ToolingConformanceTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    public function testDeclaresArfaAndAsvsLevels(): void
    {
        $extra = $this->composer()['extra'] ?? [];

        self::assertSame('1.3', $extra['arfa']['version'] ?? null);
        self::assertIsInt($extra['arfa']['level'] ?? null);
        self::assertSame('5.0', $extra['asvs']['version'] ?? null);
        self::assertIsInt($extra['asvs']['level'] ?? null);
    }

    public function testExposesEveryQualityGateCommand(): void
    {
        $scripts = $this->composer()['scripts'] ?? [];

        foreach (['test', 'test-conformance', 'phpstan', 'psalm', 'cs-check', 'complexity', 'infection', 'security', 'sbom', 'check'] as $command) {
            self::assertArrayHasKey($command, $scripts, "composer {$command}");
        }
    }

    public function testKeepsToolConfigurationAtTheRoot(): void
    {
        foreach (['phpunit.xml.dist', 'phpstan.neon', 'psalm.xml', 'infection.json.dist', '.php-cs-fixer.dist.php', 'tools/sbom.php', 'tools/complexity.php', '.github/workflows/ci.yml'] as $file) {
            self::assertFileExists(self::ROOT . '/' . $file);
        }
    }

    public function testDevelopmentToolingLivesInRequireDev(): void
    {
        $requireDev = $this->composer()['require-dev'] ?? [];

        foreach (['phpunit/phpunit', 'phpstan/phpstan', 'vimeo/psalm', 'friendsofphp/php-cs-fixer', 'infection/infection'] as $tool) {
            self::assertArrayHasKey($tool, $requireDev);
        }

        self::assertArrayNotHasKey('kariricode/devkit', $requireDev);
    }

    public function testTheLockFileIsVersionedButNotDistributed(): void
    {
        self::assertStringNotContainsString('composer.lock', (string) file_get_contents(self::ROOT . '/.gitignore'));
        self::assertMatchesRegularExpression('#^/composer\.lock\s+export-ignore$#m', (string) file_get_contents(self::ROOT . '/.gitattributes'));
    }

    public function testCiActionsArePinnedToCommitShas(): void
    {
        preg_match_all('/uses:\s*([^\s#]+)/', (string) file_get_contents(self::ROOT . '/.github/workflows/ci.yml'), $uses);

        self::assertNotEmpty($uses[1]);

        foreach ($uses[1] as $action) {
            self::assertMatchesRegularExpression('/@[0-9a-f]{40}$/', $action, $action);
        }
    }

    /** @return array<string, mixed> */
    private function composer(): array
    {
        return json_decode((string) file_get_contents(self::ROOT . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
