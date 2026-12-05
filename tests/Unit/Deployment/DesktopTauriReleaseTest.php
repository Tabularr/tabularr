<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * Holds the desktop window to Tauri 2.12 and holds Tabularr's copy of the single-instance plugin to
 * the release made for it.
 *
 * Tauri 2.12 is the release that drops the five unmaintained unic crates cargo-audit warned of, so a
 * lockfile that resolves an older Tauri, or that still names a unic crate, brings those warnings
 * back. `desktop/crates/tauri-plugin-single-instance` stands in for the published plugin through
 * `[patch.crates-io]`, and a copy made for an older Tauri would build against the newer one only
 * while their interfaces happen to agree, so the copy names the same Tauri minor as the lockfile.
 * docs/DESKTOP.md "Windows" says what the copy changes.
 */
final class DesktopTauriReleaseTest extends TestCase
{
    private static function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /**
     * Every version desktop/Cargo.lock resolves for each crate it names.
     *
     * @return array<string, list<string>>
     */
    private static function locked(): array
    {
        preg_match_all('/^\[\[package\]\]\nname = "([^"]+)"\nversion = "([^"]+)"/m', self::read('desktop/Cargo.lock'), $packages, PREG_SET_ORDER);
        self::assertNotEmpty($packages, 'desktop/Cargo.lock names no crate this test can read.');
        $versions = [];
        foreach ($packages as [, $name, $version]) {
            $versions[$name][] = $version;
        }

        return $versions;
    }

    public function testTheWindowResolvesTauri212(): void
    {
        $versions = self::locked();

        self::assertSame(1, count($versions['tauri'] ?? []), 'desktop/Cargo.lock should resolve exactly one tauri.');
        self::assertMatchesRegularExpression('/^2\.12\.\d+$/', $versions['tauri'][0], 'The desktop window should resolve Tauri 2.12.');
    }

    public function testNoUnmaintainedUnicCrateIsLeft(): void
    {
        $unic = array_values(array_filter(array_keys(self::locked()), static fn(string $name): bool => str_starts_with($name, 'unic-')));

        self::assertSame([], $unic, 'desktop/Cargo.lock still names unic crates, which RustSec marks unmaintained and Tauri 2.12 no longer uses.');
    }

    public function testTheSingleInstanceCopyIsTheReleaseTheLockfileResolves(): void
    {
        $manifest = self::read('desktop/crates/tauri-plugin-single-instance/Cargo.toml');
        self::assertSame(1, preg_match('/^\[package\].*?^version = "([^"]+)"/ms', $manifest, $own), 'The copy names no version.');
        self::assertSame(1, preg_match('/^\[dependencies\.tauri\]\nversion = "([0-9]+\.[0-9]+)/m', $manifest, $wants), 'The copy names no tauri requirement.');

        $version = $own[1] ?? '';
        $minor = $wants[1] ?? '';

        self::assertSame([$version], self::locked()['tauri-plugin-single-instance'] ?? [], 'desktop/Cargo.lock should resolve the copy in desktop/crates/ and no other release of the plugin.');
        self::assertStringStartsWith($minor . '.', self::locked()['tauri'][0] ?? '', 'The copy of the single-instance plugin is a release made for another Tauri minor than the one the window resolves.');
        self::assertStringContainsString("tauri-plugin-single-instance {$version}", self::read('desktop/crates/tauri-plugin-single-instance/README.md'), "The copy's README names another release than its manifest.");
    }
}
