<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\DesktopOpenAction;
use App\Core\Process\DesktopOpener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\FixedDesktopTypeLookup;
use Tests\Support\Process\RecordingDesktopSpawner;

/**
 * On Linux, Open and "Open with" hand a file to `xdg-open` only when the desktop types it as a
 * kind the opener lists, because `xdg-open` picks the program by that type. A file the desktop
 * types as unknown bytes gets the "Open with" chooser alone, and a chooser that asks in a
 * terminal is never started. Outside a desktop session nothing starts and no file is typed.
 * Windows and macOS pick by extension and do not ask.
 */
final class DesktopOpenerTypeTest extends TestCase
{
    private const string SUBTITLE = '/srv/medialib/Film.sup';

    private string|false $path = false;

    protected function setUp(): void
    {
        $this->path = getenv('PATH');
    }

    protected function tearDown(): void
    {
        putenv($this->path === false ? 'PATH' : 'PATH=' . $this->path);
    }

    /** @return iterable<string, array{DesktopOpenAction, ?string}> */
    public static function refusedTypes(): iterable
    {
        foreach ([DesktopOpenAction::Open, DesktopOpenAction::OpenWith] as $action) {
            yield $action->value . ' a web page' => [$action, 'text/html'];
            yield $action->value . ' a program' => [$action, 'application/x-executable'];
            yield $action->value . ' a desktop entry' => [$action, 'application/x-desktop'];
            yield $action->value . ' an image that runs script' => [$action, 'image/svg+xml'];
            yield $action->value . ' a SAMI subtitle' => [$action, 'application/x-sami'];
            yield $action->value . ' a SAMI subtitle typed as SMIL' => [$action, 'application/smil+xml'];
            yield $action->value . ' a TTML or DFXP subtitle' => [$action, 'application/xml'];
            yield $action->value . ' a file no lookup could type' => [$action, null];
        }
    }

    #[DataProvider('refusedTypes')]
    public function testATypeTheOpenerDoesNotListStartsNothing(DesktopOpenAction $action, ?string $type): void
    {
        $spawner = new RecordingDesktopSpawner();
        $types = new FixedDesktopTypeLookup($type);

        $result = (new DesktopOpener($spawner, platform: HostPlatform::Linux, types: $types, inDesktopSession: true))->run($action, self::SUBTITLE);

        self::assertTrue($result->isInvalidFileExtensionFailure());
        self::assertSame(
            'The desktop types ' . self::SUBTITLE . ' as ' . ($type ?? 'nothing') . ', which Tabularr does not open.',
            $result->getMessage(),
        );
        self::assertSame([self::SUBTITLE], $types->asked());
        self::assertSame([], $spawner->argvs());
    }

    /** @return iterable<string, array{DesktopOpenAction}> */
    public static function unrecognizedFiles(): iterable
    {
        foreach ([DesktopOpenAction::Open, DesktopOpenAction::OpenWith] as $action) {
            yield $action->value => [$action];
        }
    }

    /** A PGS `.sup`, which GIO and `mimetype` type as unknown bytes, gets the chooser and never `xdg-open`. */
    #[DataProvider('unrecognizedFiles')]
    public function testAFileTheDesktopDoesNotRecognizeGetsTheChooserAlone(DesktopOpenAction $action): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), platform: HostPlatform::Linux, types: new FixedDesktopTypeLookup('application/octet-stream'));

        self::assertSame(
            [['mimeopen', '-a', self::SUBTITLE]],
            array_map(static fn(CommandLine $command): array => $command->argv(), $opener->commandsFor($action, self::SUBTITLE, true)),
        );
    }

    #[DataProvider('unrecognizedFiles')]
    public function testAFileTheDesktopDoesNotRecognizeIsRefusedWithoutAChooser(DesktopOpenAction $action): void
    {
        putenv('PATH=');
        $spawner = new RecordingDesktopSpawner();
        $types = new FixedDesktopTypeLookup('application/octet-stream');

        $result = (new DesktopOpener($spawner, platform: HostPlatform::Linux, types: $types, inDesktopSession: true))->run($action, self::SUBTITLE);

        self::assertTrue($result->isInvalidFileExtensionFailure());
        self::assertSame(
            'The desktop does not recognize ' . self::SUBTITLE . ', and this computer has no "Open with" chooser for it.',
            $result->getMessage(),
        );
        self::assertSame([self::SUBTITLE], $types->asked());
        self::assertSame([], $spawner->argvs());
    }

    /** @return iterable<string, array{DesktopOpenAction, string, ?string}> */
    public static function everyVerbAndKindOfFile(): iterable
    {
        foreach (DesktopOpenAction::cases() as $action) {
            yield $action->value . ' a film' => [$action, '/srv/medialib/Film.mkv', 'video/x-matroska'];
            yield $action->value . ' a file no desktop recognizes' => [$action, self::SUBTITLE, 'application/octet-stream'];
            yield $action->value . ' a web page' => [$action, self::SUBTITLE, 'text/html'];
            yield $action->value . ' a file no lookup could type' => [$action, self::SUBTITLE, null];
        }
    }

    /** Where no desktop session runs, as for the Server under systemd, every verb says so for every file. */
    #[DataProvider('everyVerbAndKindOfFile')]
    public function testOutsideADesktopSessionEveryVerbSaysWhyAndStartsNothing(DesktopOpenAction $action, string $path, ?string $type): void
    {
        $spawner = new RecordingDesktopSpawner();
        $types = new FixedDesktopTypeLookup($type);

        $result = $this->linuxOpener($spawner, $types, false, ['xdg-open', 'mimeopen', 'dbus-send'])->run($action, $path);

        self::assertTrue($result->isCommandFailure());
        self::assertSame(
            "Tabularr runs outside this computer's desktop, so a browser here can't open or show files. The desktop app can.",
            $result->getMessage(),
        );
        self::assertSame([], $types->asked());
        self::assertSame([], $spawner->argvs());
    }

    public function testOnlyLinuxOutsideADesktopSessionCannotShowAFile(): void
    {
        $spawner = new RecordingDesktopSpawner();

        self::assertFalse((new DesktopOpener($spawner, platform: HostPlatform::Linux, inDesktopSession: false))->canShow());
        self::assertTrue((new DesktopOpener($spawner, platform: HostPlatform::Linux, inDesktopSession: true))->canShow());
        self::assertTrue((new DesktopOpener($spawner, platform: HostPlatform::MacOs, inDesktopSession: false))->canShow());
        self::assertTrue((new DesktopOpener($spawner, onWindows: true, inDesktopSession: false))->canShow());
    }

    /** `mimeopen -a` reads the choice from a terminal the spawner never gives it, so it is never started. */
    #[DataProvider('unrecognizedFiles')]
    public function testInADesktopSessionAFileTheDesktopDoesNotRecognizeSaysTheChooserNeedsATerminal(DesktopOpenAction $action): void
    {
        $this->assertNeedsATerminal($action, self::SUBTITLE, 'application/octet-stream');
    }

    public function testInADesktopSessionOpenWithSaysTheChooserNeedsATerminal(): void
    {
        $this->assertNeedsATerminal(DesktopOpenAction::OpenWith, '/srv/medialib/Film.mkv', 'video/x-matroska');
    }

    private function assertNeedsATerminal(DesktopOpenAction $action, string $path, string $type): void
    {
        $spawner = new RecordingDesktopSpawner();

        $result = $this->linuxOpener($spawner, new FixedDesktopTypeLookup($type), true, ['xdg-open', 'mimeopen'])->run($action, $path);

        self::assertTrue($result->isCommandFailure());
        self::assertSame(
            "This computer's app chooser, mimeopen, asks in a terminal, and Tabularr has none to show it in. The desktop app has a chooser of its own.",
            $result->getMessage(),
        );
        self::assertSame([], $spawner->argvs());
    }

    /** With no `mimeopen`, "Open with" inside a session still opens the file in its default program. */
    public function testInADesktopSessionOpenWithWithoutAChooserOpensTheFile(): void
    {
        $spawner = new RecordingDesktopSpawner();

        $result = $this->linuxOpener($spawner, new FixedDesktopTypeLookup('video/x-matroska'), true, ['xdg-open'])
            ->run(DesktopOpenAction::OpenWith, '/srv/medialib/Film.mkv');

        self::assertTrue($result->isSuccess());
        self::assertSame([['xdg-open', '/srv/medialib/Film.mkv']], $spawner->argvs());
    }

    /** With the chooser installed, Open of a listed type inside a session still goes to `xdg-open`. */
    public function testInADesktopSessionOpenOfAListedTypeGoesToXdgOpen(): void
    {
        $spawner = new RecordingDesktopSpawner();

        $result = $this->linuxOpener($spawner, new FixedDesktopTypeLookup('video/x-matroska'), true, ['xdg-open', 'mimeopen'])
            ->run(DesktopOpenAction::Open, '/srv/medialib/Film.mkv');

        self::assertTrue($result->isSuccess());
        self::assertSame([['xdg-open', '/srv/medialib/Film.mkv']], $spawner->argvs());
    }

    /** @param list<string> $programs the programs installed */
    private function linuxOpener(RecordingDesktopSpawner $spawner, FixedDesktopTypeLookup $types, bool $inDesktopSession, array $programs): DesktopOpener
    {
        return new DesktopOpener(
            $spawner,
            platform: HostPlatform::Linux,
            types: $types,
            inDesktopSession: $inDesktopSession,
            hasProgram: static fn(string $program): bool => in_array($program, $programs, true),
        );
    }

    public function testARecognizedFileStillFallsBackToXdgOpenForOpenWith(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), platform: HostPlatform::Linux, types: new FixedDesktopTypeLookup('video/x-matroska'));

        self::assertSame(
            ['mimeopen', 'xdg-open'],
            array_map(static fn(CommandLine $command): string => $command->program(), $opener->commandsFor(DesktopOpenAction::OpenWith, self::SUBTITLE)),
        );
    }

    public function testRevealIgnoresRecognition(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), platform: HostPlatform::Linux);

        self::assertSame('dbus-send', $opener->commandsFor(DesktopOpenAction::Reveal, self::SUBTITLE, true)[0]->program());
    }

    public function testAnOpenerWithoutALookupRefusesOnLinux(): void
    {
        $spawner = new RecordingDesktopSpawner();

        $result = (new DesktopOpener($spawner, platform: HostPlatform::Linux, inDesktopSession: true))->run(DesktopOpenAction::Open, '/srv/medialib/Film.mkv');

        self::assertTrue($result->isInvalidFileExtensionFailure());
        self::assertSame([], $spawner->argvs());
    }

    public function testAListedTypeGoesOnToTheCommands(): void
    {
        $types = new FixedDesktopTypeLookup('video/x-matroska');

        $result = (new DesktopOpener(new RecordingDesktopSpawner(), platform: HostPlatform::Linux, types: $types, inDesktopSession: true))
            ->run(DesktopOpenAction::Open, '/srv/medialib/Film.mkv');

        self::assertFalse($result->isInvalidFileExtensionFailure());
        self::assertSame(['/srv/medialib/Film.mkv'], $types->asked());
    }

    public function testRevealDoesNotAsk(): void
    {
        $types = new FixedDesktopTypeLookup('text/html');

        $result = (new DesktopOpener(new RecordingDesktopSpawner(), platform: HostPlatform::Linux, types: $types, inDesktopSession: true))
            ->run(DesktopOpenAction::Reveal, self::SUBTITLE);

        self::assertFalse($result->isInvalidFileExtensionFailure());
        self::assertSame([], $types->asked());
    }

    /** @return iterable<string, array{DesktopOpener}> */
    public static function otherPlatforms(): iterable
    {
        yield 'Windows' => [new DesktopOpener(new RecordingDesktopSpawner(), onWindows: true, types: new FixedDesktopTypeLookup('text/html'))];
        yield 'macOS' => [new DesktopOpener(new RecordingDesktopSpawner(), platform: HostPlatform::MacOs, types: new FixedDesktopTypeLookup('text/html'))];
    }

    #[DataProvider('otherPlatforms')]
    public function testWindowsAndMacOsDoNotAsk(DesktopOpener $opener): void
    {
        $result = $opener->run(DesktopOpenAction::Open, 'C:/Media/Film.sup');

        self::assertFalse($result->isInvalidFileExtensionFailure());
    }
}
