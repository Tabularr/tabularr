<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Health;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A health check is only a check if the aggregator is holding it.
 *
 * `SystemHealthService` is handed its list by the composition root, spelled out rather than
 * discovered, and `CoreDefinitions` says why: a scanned list would leave what the topbar
 * badge reports as a question answered by grepping. The cost of spelling it out is that a
 * new check can exist, pass its own test, and never run, which reads as a gate and is not
 * one. This is the check on that.
 *
 * It also asks for the `*Test` beside each, for the reason `PhpstanRuleInventoryTest` gives
 * about a rule: a check nobody has watched fire is evidence of nothing.
 */
final class HealthCheckInventoryTest extends TestCase
{
    private const string APP_DIR = __DIR__ . '/../../../../src';
    private const string TESTS_DIR = __DIR__ . '/../../..';
    private const string DEFINITIONS = __DIR__ . '/../../../../src/Kernel/Definitions/CoreDefinitions.php';

    /** @return array<string, array{string}> */
    public static function checkProvider(): array
    {
        $checks = [];
        foreach (self::phpFiles(self::APP_DIR) as $path) {
            $contents = (string) file_get_contents($path);
            if (!str_contains($contents, 'implements HealthCheck')) {
                continue;
            }

            $name = basename($path, '.php');
            $checks[$name] = [$name];
        }

        self::assertNotSame([], $checks, 'no health checks found — has src/ moved?');

        return $checks;
    }

    #[DataProvider('checkProvider')]
    public function testEveryCheckIsInTheAggregatorsList(string $check): void
    {
        self::assertStringContainsString(
            $check . '::class',
            (string) file_get_contents(self::DEFINITIONS),
            sprintf(
                '%s implements HealthCheck but is not in the SystemHealthService list in '
                . 'CoreDefinitions, so it never runs. A check the aggregator does not hold '
                . 'reads as a gate and is not one.',
                $check,
            ),
        );
    }

    #[DataProvider('checkProvider')]
    public function testEveryCheckHasItsOwnTest(string $check): void
    {
        $found = false;
        foreach (self::phpFiles(self::TESTS_DIR) as $path) {
            if (basename($path) === $check . 'Test.php') {
                $found = true;
                break;
            }
        }

        self::assertTrue(
            $found,
            sprintf(
                '%sTest.php is missing. Every health check ships with a test that watches it '
                . 'fire and stay quiet, because the badge is the only place its verdict shows.',
                $check,
            ),
        );
    }

    /** @return list<string> */
    private static function phpFiles(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory));
        foreach ($iterator as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }

        return $files;
    }
}
