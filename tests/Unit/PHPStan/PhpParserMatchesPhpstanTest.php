<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPUnit\Framework\TestCase;

/**
 * Keeps the project's nikic/php-parser at the version PHPStan's phar bundles.
 *
 * PHPStan's phar holds its own copy of the parser under the same class names, and PHP keeps
 * whichever copy a process loads first. A guard test that parses PHP loads the project's copy
 * from vendor/, so a rule test that runs after it in the same process hands PHPStan the
 * project's parser. When the project's copy is older, PHPStan calls methods it lacks, such as
 * isPartialFunctionApplication(), and the rule test fails beside the other tests while it
 * passes alone.
 */
final class PhpParserMatchesPhpstanTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    public function testTheProjectsParserIsTheOnePhpstanBundles(): void
    {
        $phar = realpath(self::ROOT . '/vendor/phpstan/phpstan/phpstan.phar');
        self::assertIsString($phar, 'PHPStan is installed as its phar.');
        $bundled = include 'phar://' . $phar . '/vendor/composer/installed.php';
        self::assertIsArray($bundled);

        self::assertSame(
            self::version($bundled, 'phpstan/phpstan bundles'),
            self::lockedVersion(),
            'composer.json pins nikic/php-parser to the version PHPStan bundles, so move the pin with every PHPStan update.',
        );
    }

    /** @param array<mixed> $installed */
    private static function version(array $installed, string $what): string
    {
        $versions = $installed['versions'] ?? null;
        self::assertIsArray($versions, $what);
        $parser = $versions['nikic/php-parser'] ?? null;
        self::assertIsArray($parser, $what . ' nikic/php-parser');
        $version = $parser['pretty_version'] ?? null;
        self::assertIsString($version);

        return ltrim($version, 'v');
    }

    private static function lockedVersion(): string
    {
        $lock = json_decode((string) file_get_contents(self::ROOT . '/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($lock);
        foreach (['packages', 'packages-dev'] as $section) {
            $packages = $lock[$section] ?? [];
            self::assertIsArray($packages);
            foreach ($packages as $package) {
                if (is_array($package) && ($package['name'] ?? null) === 'nikic/php-parser') {
                    $version = $package['version'] ?? null;
                    self::assertIsString($version);

                    return ltrim($version, 'v');
                }
            }
        }
        self::fail('composer.lock holds nikic/php-parser.');
    }
}
