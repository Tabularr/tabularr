<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Core\Process\CommandLine;
use App\Updates\MacAppUpdate;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * How Install Update in the Mac app finds the app it replaces and composes the command that
 * replaces it.
 *
 * The server runs from a copy whose `app-location` file names the app it came from on its first
 * line, which `deploy/macos/tabularr-agent.sh` writes. Each case builds such a copy in a temporary
 * folder.
 */
final class MacAppUpdateTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    private string $program;

    private string $app;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('mac-app-update-class');
        $this->program = $this->root . '/server';
        $this->app = $this->root . '/Applications/Tabularr.app';
        mkdir($this->program . '/deploy/macos', 0o777, true);
        mkdir($this->app . '/Contents/MacOS', 0o777, true);
        file_put_contents($this->program . '/deploy/macos/update-app.sh', "#!/bin/bash\n");
        file_put_contents($this->program . '/app-location', $this->app . "\n16777220 1234\n");
    }

    public function testTheAppIsTheOneTheCopyCameFrom(): void
    {
        self::assertSame($this->app, $this->update()->appFolder());
        self::assertTrue($this->update()->isInstalled());
    }

    /** Only the Mac app updates itself, so the Homebrew server and every other install cannot. */
    public function testOnlyTheMacAppCanUpdateItself(): void
    {
        self::assertFalse($this->update(macApp: false)->isInstalled());
    }

    /** @return iterable<string, array{string|null}> */
    public static function missingApps(): iterable
    {
        yield 'no app-location file' => [null];
        yield 'an empty file' => [''];
        yield 'a folder that is no app' => ["/Applications/Other\n"];
        yield 'an app that is gone' => ["/Applications/Gone.app\n"];
        yield 'a relative path' => ["Tabularr.app\n"];
    }

    /** Without an app that exists to replace, nothing offers to replace it. */
    #[\PHPUnit\Framework\Attributes\DataProvider('missingApps')]
    public function testWithoutTheAppItCannotUpdate(?string $location): void
    {
        if ($location === null) {
            unlink($this->program . '/app-location');
        } else {
            file_put_contents($this->program . '/app-location', $location);
        }

        self::assertNull($this->update()->appFolder());
        self::assertFalse($this->update()->isInstalled());
    }

    /** The copy's record is written when the app opens, so an app moved since is found by its numbers. */
    public function testAnAppThatWasMovedOrRenamedIsStillTheOneToReplace(): void
    {
        mkdir($this->root . '/vol/16777220/1234/Contents', 0o777, true);
        rename($this->app, $this->root . '/Applications/Renamed.app');

        self::assertSame($this->root . '/vol/16777220/1234', $this->update()->appFolder());
        self::assertTrue($this->update()->isInstalled());
    }

    public function testACopyWithoutTheScriptCannotUpdate(): void
    {
        unlink($this->program . '/deploy/macos/update-app.sh');

        self::assertFalse($this->update()->isInstalled());
    }

    /** The command runs the copy's own script with every path quoted for a POSIX shell. */
    public function testTheCommandRunsTheCopysScriptWithEveryPathQuoted(): void
    {
        $command = $this->update()->command("/tmp/it's/Tabularr.dmg", '0.3.0.200-beta', '/tmp/outcome.txt');

        self::assertSame(
            '/bin/bash ' . CommandLine::quoteFor($this->program . '/deploy/macos/update-app.sh', false)
            . " --image '/tmp/it'\\''s/Tabularr.dmg' --app " . CommandLine::quoteFor($this->app, false)
            . ' --version 0.3.0.200-beta --outcome /tmp/outcome.txt',
            $command,
        );
    }

    /**
     * The app in its place is replaced while the old server still runs, so a second Install Update
     * that this server runs then must see the new app's version rather than its own.
     */
    public function testTheVersionIsTheOneOfTheAppInItsPlace(): void
    {
        file_put_contents($this->app . '/Contents/Info.plist', <<<'PLIST'
            <?xml version="1.0" encoding="UTF-8"?>
            <plist version="1.0">
            <dict>
                <key>CFBundleIdentifier</key>
                <string>com.tabularr.tabularr</string>
                <key>CFBundleShortVersionString</key>
                <string>0.2.0</string>
                <key>CFBundleVersion</key>
                <string>26377</string>
            </dict>
            </plist>
            PLIST);

        self::assertSame('0.2.0.26377', $this->update()->appVersion());
    }

    public function testAnAppWhoseVersionCannotBeReadHasNone(): void
    {
        self::assertNull($this->update()->appVersion(), 'no Info.plist');

        file_put_contents($this->app . '/Contents/Info.plist', "bplist00\x01\x02");
        self::assertNull($this->update()->appVersion(), 'a binary property list');

        file_put_contents($this->program . '/app-location', '');
        self::assertNull($this->update()->appVersion(), 'no app');
    }

    private function update(bool $macApp = true): MacAppUpdate
    {
        return new MacAppUpdate($this->program, $macApp, $this->root . '/vol');
    }
}
