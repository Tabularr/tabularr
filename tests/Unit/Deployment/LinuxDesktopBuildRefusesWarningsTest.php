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

    public function testTheImagePinsTheCompilerThatDecidesWhatIsAWarning(): void
    {
        $image = $this->read('deploy/linux/desktop-build.Containerfile');

        self::assertMatchesRegularExpression('/^ARG RUST_TOOLCHAIN=\d+\.\d+\.\d+$/m', $image, 'A channel such as stable would let a new release fail the build.');
        self::assertStringContainsString('--default-toolchain "$RUST_TOOLCHAIN"', $image);
    }

    private function read(string $path): string
    {
        $text = file_get_contents(self::ROOT . '/' . $path);
        self::assertIsString($text, $path . ' is readable.');

        return $text;
    }
}
