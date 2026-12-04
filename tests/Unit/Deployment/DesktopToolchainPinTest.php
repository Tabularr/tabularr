<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every build of the desktop window uses the Rust version desktop/rust-toolchain.toml pins, and
 * refuses a warning in Tabularr's own crate, which is safe only because that version cannot change
 * between two builds. {@see LinuxDesktopBuildRefusesWarningsTest} covers the Linux build's image.
 */
final class DesktopToolchainPinTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    public function testTheToolchainFilePinsOneVersionWithEverySystemsTarget(): void
    {
        $pin = $this->read('desktop/rust-toolchain.toml');

        self::assertMatchesRegularExpression('/^channel = "\d+\.\d+\.\d+"$/m', $pin, 'A channel such as stable would let a new release fail the build.');
        foreach (['x86_64-pc-windows-msvc', 'aarch64-apple-darwin', 'x86_64-unknown-linux-gnu', 'aarch64-unknown-linux-gnu'] as $target) {
            self::assertStringContainsString('"' . $target . '"', $pin);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function buildScripts(): iterable
    {
        yield 'Windows' => ['deploy/windows/shell/build-shell.ps1'];
        yield 'macOS' => ['deploy/macos/build-app.sh'];
        yield 'Linux' => ['deploy/linux/build-desktop.sh'];
    }

    #[DataProvider('buildScripts')]
    public function testTheBuildRefusesAWarningInTheCrateItself(string $path): void
    {
        $script = $this->read($path);

        self::assertStringContainsString('rustc --release --locked -- -D warnings', $script);
        self::assertDoesNotMatchRegularExpression('/^[^#\n]*\bcargo build\b/m', $script, 'A plain build would let a warning pass.');
        self::assertDoesNotMatchRegularExpression('/^[^#\n]*\$Cargo build\b/m', $script, 'A plain build would let a warning pass.');
    }

    private function read(string $path): string
    {
        $text = file_get_contents(self::ROOT . '/' . $path);
        self::assertIsString($text, $path . ' is readable.');

        return $text;
    }
}
