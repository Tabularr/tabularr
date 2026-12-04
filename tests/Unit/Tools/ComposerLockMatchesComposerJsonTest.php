<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use Composer\Semver\Semver;
use PHPUnit\Framework\TestCase;

/**
 * `composer.lock` agrees with `composer.json`.
 *
 * Composer stores a hash of the dependency-relevant parts of `composer.json` in the lock's
 * `content-hash`. A `composer.json` edit without a lock refresh leaves that hash stale, and
 * `composer validate` and `composer install` then warn that the lock is out of date. Run
 * `composer update --lock` after editing `composer.json`, and commit both files together.
 */
final class ComposerLockMatchesComposerJsonTest extends TestCase
{
    public function testTheLockContentHashMatchesComposerJson(): void
    {
        $lock = self::readJson('composer.lock');

        self::assertArrayHasKey('content-hash', $lock, 'composer.lock has no content-hash.');
        self::assertSame(
            self::contentHash((string) file_get_contents(self::repoPath('composer.json'))),
            $lock['content-hash'],
            'composer.lock was not refreshed after the last composer.json edit.'
            . ' Run `composer update --lock` and commit composer.lock with composer.json.',
        );
    }

    /**
     * Pins `contentHash()` to the value Composer 2.9.7's `Locker::getContentHash()` returns
     * for one input, which covers the key list, the key order and `config.platform`.
     */
    public function testTheHashFollowsComposersAlgorithm(): void
    {
        $composerJson = '{"scripts":{"test":"phpunit"},"require":{"a/b":"^1.0"},"name":"x/y",'
            . '"config":{"platform":{"php":"8.5.0"},"process-timeout":0},'
            . '"extra":{"patches":{"a/b":{"Fix":"p.patch"}}}}';

        self::assertSame('f0216ac5f0223fdaab27618fe4fa7269', self::contentHash($composerJson));
    }

    /**
     * A hand-edited lock can keep a fresh hash and still miss a package, so every package
     * `composer.json` requires is locked at a version its constraint accepts.
     */
    public function testEveryRequiredPackageIsLockedAtAnAcceptedVersion(): void
    {
        $composer = self::readJson('composer.json');
        $lock = self::readJson('composer.lock');

        $runtime = self::lockedVersions($lock['packages'] ?? []);
        $all = $runtime + self::lockedVersions($lock['packages-dev'] ?? []);

        $sections = ['require' => $runtime, 'require-dev' => $all];
        foreach ($sections as $section => $locked) {
            $requires = $composer[$section] ?? [];
            self::assertIsArray($requires);

            foreach ($requires as $name => $constraint) {
                self::assertIsString($name);
                self::assertIsString($constraint);
                if (!str_contains($name, '/')) {
                    continue;
                }

                $key = strtolower($name);
                self::assertArrayHasKey($key, $locked, "$section package $name is not in composer.lock.");
                self::assertTrue(
                    Semver::satisfies($locked[$key], $constraint),
                    "$section package $name is locked at {$locked[$key]}, which $constraint does not accept.",
                );
            }
        }
    }

    /**
     * Mirrors `Composer\Package\Locker::getContentHash()`.
     */
    private static function contentHash(string $composerJson): string
    {
        $content = json_decode($composerJson, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($content);

        $relevantKeys = [
            'name',
            'version',
            'require',
            'require-dev',
            'conflict',
            'replace',
            'provide',
            'minimum-stability',
            'prefer-stable',
            'repositories',
            'extra',
        ];

        $relevant = [];
        foreach (array_intersect($relevantKeys, array_keys($content)) as $key) {
            $relevant[$key] = $content[$key];
        }
        $config = $content['config'] ?? null;
        if (is_array($config) && isset($config['platform'])) {
            $relevant['config'] = ['platform' => $config['platform']];
        }

        ksort($relevant);

        return md5(json_encode($relevant, JSON_THROW_ON_ERROR));
    }

    /**
     * @param mixed $packages
     * @return array<string, string> version by lowercased package name
     */
    private static function lockedVersions(mixed $packages): array
    {
        self::assertIsArray($packages);

        $versions = [];
        foreach ($packages as $package) {
            self::assertIsArray($package);
            self::assertIsString($package['name'] ?? null);
            self::assertIsString($package['version'] ?? null);
            $versions[strtolower($package['name'])] = $package['version'];
        }

        return $versions;
    }

    /**
     * @return array<mixed>
     */
    private static function readJson(string $relative): array
    {
        $decoded = json_decode((string) file_get_contents(self::repoPath($relative)), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private static function repoPath(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;

        self::assertFileExists($path);

        return $path;
    }
}
