<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;

/**
 * Holds the site's lock file to the repository's, so a release tree runs what the tests ran.
 *
 * PHPUnit and PHPStan run the site with the root `vendor/`, and a release tree installs
 * `site/composer.lock`. A package both lock files pin must be the same version in each.
 */
final class SiteDependenciesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** The packages the site renders with, which the root holds as development packages. */
    private const array SITE_PACKAGES = ['league/commonmark', 'symfony/yaml'];

    public function testBothLockFilesPinTheSameVersions(): void
    {
        $root = $this->versions(self::ROOT . '/composer.lock', ['packages', 'packages-dev']);
        $site = $this->versions(self::ROOT . '/site/composer.lock', ['packages']);

        foreach (self::SITE_PACKAGES as $package) {
            self::assertArrayHasKey($package, $site, "site/composer.lock does not pin {$package}.");
            self::assertArrayHasKey($package, $root, "composer.lock does not pin {$package}.");
        }

        $differ = [];
        foreach (array_intersect_key($site, $root) as $package => $version) {
            if ($root[$package] !== $version) {
                $differ[] = sprintf('%s is %s in composer.lock and %s in site/composer.lock', $package, $root[$package], $version);
            }
        }

        self::assertSame([], $differ, "Align the two lock files.\n" . implode("\n", $differ));
    }

    public function testTheSiteLockMatchesTheSiteManifest(): void
    {
        $manifest = json_decode((string) file_get_contents(self::ROOT . '/site/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $lock     = json_decode((string) file_get_contents(self::ROOT . '/site/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        self::assertIsArray($lock);
        self::assertIsArray($manifest['require'] ?? null);

        foreach (self::SITE_PACKAGES as $package) {
            self::assertArrayHasKey($package, $manifest['require'], "site/composer.json does not require {$package}.");
        }
        self::assertSame([], $lock['packages-dev'] ?? [], 'The site has no development packages of its own.');
    }

    /**
     * @param list<string> $keys
     * @return array<string, string>
     */
    private function versions(string $lockFile, array $keys): array
    {
        $lock = json_decode((string) file_get_contents($lockFile), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($lock, "{$lockFile} is not a lock file.");

        $versions = [];
        foreach ($keys as $key) {
            foreach (is_array($lock[$key] ?? null) ? $lock[$key] : [] as $package) {
                if (is_array($package) && is_string($package['name'] ?? null) && is_string($package['version'] ?? null)) {
                    $versions[$package['name']] = $package['version'];
                }
            }
        }
        self::assertNotSame([], $versions, "{$lockFile} lists no package, so this gate is checking nothing.");

        return $versions;
    }
}
