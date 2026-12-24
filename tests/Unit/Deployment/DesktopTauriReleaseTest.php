<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * Holds the desktop window to Tauri 2.13 and holds Tabularr's copy of the single-instance plugin to
 * the release the lockfile resolves.
 *
 * Tauri 2.13 moves Linux to the GTK bindings of glib 0.22, which leaves the unsound glib 0.18 and the
 * unmaintained proc-macro-error behind, and it drops the unmaintained chrono, as 2.12 dropped the five
 * unic crates, so a lockfile that resolves an older Tauri, or that still names one of them, brings
 * cargo-audit's warnings back. `desktop/crates/tauri-plugin-single-instance` stands in for the
 * published plugin through `[patch.crates-io]`, and its manifest names the oldest Tauri 2 it builds
 * against, which the lockfile's Tauri may not be older than. docs/DESKTOP.md "Windows" says what the
 * copy changes.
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

    public function testTheWindowResolvesTauri213(): void
    {
        $versions = self::locked();

        self::assertSame(1, count($versions['tauri'] ?? []), 'desktop/Cargo.lock should resolve exactly one tauri.');
        self::assertMatchesRegularExpression('/^2\.13\.\d+$/', $versions['tauri'][0], 'The desktop window should resolve Tauri 2.13.');
    }

    public function testNoCrateTauri213LeftBehindIsBack(): void
    {
        $versions = self::locked();
        $back = array_values(array_filter(
            array_keys($versions),
            static fn(string $name): bool => str_starts_with($name, 'unic-') || in_array($name, ['chrono', 'proc-macro-error'], true),
        ));

        self::assertSame([], $back, 'desktop/Cargo.lock names crates again that RustSec marks unmaintained and Tauri 2.13 no longer uses.');
        self::assertCount(1, $versions['glib'] ?? [], 'desktop/Cargo.lock should resolve exactly one glib.');
        self::assertTrue(version_compare($versions['glib'][0], '0.20.0', '>='), 'glib before 0.20 holds the unsound VariantStrIter of RUSTSEC-2024-0429.');
    }

    public function testTheSingleInstanceCopyIsTheReleaseTheLockfileResolves(): void
    {
        $manifest = self::read('desktop/crates/tauri-plugin-single-instance/Cargo.toml');
        self::assertSame(1, preg_match('/^\[package\].*?^version = "([^"]+)"/ms', $manifest, $own), 'The copy names no version.');
        self::assertSame(1, preg_match('/^\[dependencies\.tauri\]\nversion = "([0-9]+\.[0-9]+)/m', $manifest, $wants), 'The copy names no tauri requirement.');

        $version = $own[1] ?? '';
        $oldest = $wants[1] ?? '';

        self::assertSame([$version], self::locked()['tauri-plugin-single-instance'] ?? [], 'desktop/Cargo.lock should resolve the copy in desktop/crates/ and no other release of the plugin.');
        self::assertStringStartsWith('2.', $oldest);
        self::assertTrue(version_compare(self::locked()['tauri'][0] ?? '0', $oldest, '>='), 'The copy of the single-instance plugin needs a newer Tauri than the one the window resolves.');
        self::assertStringContainsString("tauri-plugin-single-instance {$version}", self::read('desktop/crates/tauri-plugin-single-instance/README.md'), "The copy's README names another release than its manifest.");
    }
}
