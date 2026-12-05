<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The Windows and macOS builds of the desktop window stop when the cargo they run is not the
 * version desktop/rust-toolchain.toml pins.
 *
 * Only rustup's cargo reads that file. A cargo installed another way, such as Homebrew's `rust`, a
 * distribution's package, or a standalone Rust installer, compiles with its own version and says
 * nothing: in this computer's WSL Debian, `/usr/bin/cargo` in desktop/ answered 1.96.1 on
 * 2026-12-05. The builds refuse a warning in the window's own crate, which is safe only under the
 * pinned compiler, so an unpinned one either fails the build on a warning a newer release added or
 * builds the release with a compiler nobody chose. The Linux build runs in an image that installs
 * the pinned version and names it, so it is not asked here.
 */
final class DesktopBuildUsesThePinnedRustTest extends TestCase
{
    public function testTheWindowsBuildChecksTheCargoVersionBeforeItCompiles(): void
    {
        $script = $this->read('deploy/windows/shell/build-shell.ps1');
        $check = strpos($script, '$pinned = ');
        $compile = strpos($script, '& $Cargo rustc --release --locked -- -D warnings');
        self::assertIsInt($check, 'build-shell.ps1 does not read the pinned version.');
        self::assertIsInt($compile);
        self::assertLessThan($compile, $check, 'The version is checked before the window compiles.');
        self::assertStringContainsString("rust-toolchain.toml'", $script);
        self::assertMatchesRegularExpression('/\$cargoVersion = \(& \$Cargo --version\)/', $script);
        self::assertMatchesRegularExpression('/if \(\$cargoVersion -notmatch \("\^cargo " \+ \[regex\]::Escape\(\$pinned\) \+ " "\)\) \{\s+throw/', $script);
    }

    public function testTheMacBuildChecksTheCargoVersionBeforeItCompiles(): void
    {
        $script = $this->read('deploy/macos/build-app.sh');
        $check = strpos($script, 'PINNED_RUST=');
        $compile = strpos($script, 'cargo rustc --release --locked -- -D warnings');
        self::assertIsInt($check, 'build-app.sh does not read the pinned version.');
        self::assertIsInt($compile);
        self::assertLessThan($compile, $check, 'The version is checked before the window compiles.');
        self::assertStringContainsString('rust-toolchain.toml', substr($script, $check, 400));
        self::assertMatchesRegularExpression('/case "\$\(cd "\$APP_ROOT\/desktop" && cargo --version\)" in\s+"cargo \$PINNED_RUST "\*\) ;;\s+\*\) die /', $script);
    }

    private function read(string $path): string
    {
        $text = file_get_contents(dirname(__DIR__, 3) . '/' . $path);
        self::assertIsString($text, $path . ' has moved, so this test checks nothing.');

        return str_replace("\r\n", "\n", $text);
    }
}
