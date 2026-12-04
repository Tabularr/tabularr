<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The Linux desktop build refuses a warning in Tabularr's own crate, which only the Linux build
 * sees for code that only Windows calls, and it may refuse one only because its compiler is
 * pinned, so a new Rust release cannot add a warning that stops it.
 *
 * Dependencies keep their warnings, because `cargo rustc` hands `-D warnings` to the last crate
 * alone and Cargo caps the lints of every crate it downloads.
 */
final class LinuxDesktopBuildRefusesWarningsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    public function testTheBuildRefusesAWarningInTheCrateItself(): void
    {
        $script = $this->read('deploy/linux/build-desktop.sh');

        self::assertStringContainsString('cargo rustc --release --locked -- -D warnings', $script);
        self::assertDoesNotMatchRegularExpression('/^[^#\n]*\bcargo build\b/m', $script, 'A plain build would let a warning pass.');
    }

    public function testTheImageTakesTheCompilerThePinNames(): void
    {
        $image = $this->read('deploy/linux/desktop-build.Containerfile');
        $script = $this->read('deploy/linux/build-desktop.sh');

        self::assertMatchesRegularExpression('/^ARG RUST_TOOLCHAIN$/m', $image, 'A default in the image could differ from desktop/rust-toolchain.toml.');
        self::assertStringContainsString('--default-toolchain "$RUST_TOOLCHAIN"', $image);
        self::assertStringContainsString('"$APP_ROOT/desktop/rust-toolchain.toml"', $script);
        self::assertStringContainsString('--build-arg RUST_TOOLCHAIN="$RUST_TOOLCHAIN"', $script);
        self::assertStringContainsString('--env RUSTUP_TOOLCHAIN="$RUST_TOOLCHAIN"', $script);
    }

    private function read(string $path): string
    {
        $text = file_get_contents(self::ROOT . '/' . $path);
        self::assertIsString($text, $path . ' is readable.');

        return $text;
    }
}
