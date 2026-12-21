<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Updates\MacAppUpdate;
use App\Updates\OldMacApp;
use App\Updates\OldMacAppSearch;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The earlier version of the Mac app that an update could not delete, because another account
 * installed it, as Last Update on the Status page tells it.
 */
final class OldMacAppSearchTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string LEFT = '.Tabularr.app.update-812';

    private string $apps;

    private string $program;

    /** @var list<string> The names of the folders this account owns. */
    private array $own = [];

    /** @var array<int, string> The running processes' command lines by their numbers. */
    private array $processes = [];

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('old-mac-app');
        $this->apps = $root . '/Applications';
        $this->program = $root . '/server';
        mkdir($this->program);
        mkdir($this->apps . '/Tabularr.app/Contents', 0o777, true);
        file_put_contents($this->program . '/app-location', $this->apps . "/Tabularr.app\n1 2\n");
    }

    public function testAnEarlierVersionOfAnotherAccountIsFoundForAsLongAsItIsThere(): void
    {
        self::assertNull($this->search()->find());

        $this->leave(self::LEFT, '0.2.0', '23410');
        self::assertEquals(new OldMacApp($this->apps, self::LEFT, '0.2.0'), $this->search()->find());

        unlink($this->apps . '/' . self::LEFT . '/Contents/Info.plist');
        rmdir($this->apps . '/' . self::LEFT . '/Contents');
        rmdir($this->apps . '/' . self::LEFT);
        self::assertNull($this->search()->find(), 'The note goes with the folder.');
    }

    /** On a volume that cannot swap two folders the old app was moved aside instead. */
    public function testTheAppThatWasMovedAsideIsFoundToo(): void
    {
        $this->leave('.Tabularr.app.old-812', '0.2.0', '23410');

        self::assertSame('.Tabularr.app.old-812', $this->search()->find()?->name);
    }

    /** The server's next start deletes a copy of this account's own by itself. */
    public function testACopyOfThisAccountsOwnIsNotToldOf(): void
    {
        $this->leave(self::LEFT, '0.2.0', '23410');
        $this->own = [self::LEFT];

        self::assertNull($this->search()->find());
    }

    /** macOS names another account's shell without its arguments, so any shell under the number counts. */
    public function testACopyAnUpdateStillUsesIsNotToldOf(): void
    {
        $this->leave(self::LEFT, '0.2.0', '23410');
        foreach (['/bin/bash /copy/deploy/macos/update-app.sh --image x.dmg', '(bash)'] as $command) {
            $this->processes = [812 => $command];
            self::assertNull($this->search()->find(), $command);
        }

        $this->processes = [812 => '/usr/sbin/cupsd -l'];
        self::assertNotNull($this->search()->find(), 'Another program has the number by now.');
    }

    /** An update that stopped before it took the app's place left a copy of the new version. */
    public function testACopyOfAVersionThatNeverRanIsNotToldOf(): void
    {
        $this->leave(self::LEFT, '0.4.0', '30000');
        self::assertNull($this->search()->find());

        $this->leave('.Tabularr.app.update-813', '', '');
        self::assertNull($this->search()->find(), 'A copy without a version is no whole app.');
    }

    public function testOnlyTheMacAppLooks(): void
    {
        $this->leave(self::LEFT, '0.2.0', '23410');

        self::assertNull((new OldMacAppSearch(new MacAppUpdate($this->program, false), static fn(): bool => false, static fn(): string => '', '26150'))->find());
    }

    private function search(): OldMacAppSearch
    {
        return new OldMacAppSearch(
            new MacAppUpdate($this->program, true),
            fn(string $folder): bool => in_array(basename($folder), $this->own, true),
            fn(int $process): string => $this->processes[$process] ?? '',
            '26150',
        );
    }

    private function leave(string $name, string $version, string $build): void
    {
        mkdir($this->apps . '/' . $name . '/Contents', 0o777, true);
        file_put_contents(
            $this->apps . '/' . $name . '/Contents/Info.plist',
            $version === '' ? '' : "<plist><dict>\n\t<key>CFBundleShortVersionString</key>\n\t<string>{$version}</string>\n\t<key>CFBundleVersion</key>\n\t<string>{$build}</string>\n</dict></plist>\n",
        );
    }
}
