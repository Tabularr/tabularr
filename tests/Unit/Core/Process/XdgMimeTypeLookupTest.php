<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\XdgMimeTypeLookup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The type comes from `xdg-mime query filetype`, the lookup `xdg-open` picks a program by, and
 * from the generic backend's `mimetype` when `xdg-mime` names none. `file` is asked only outside a
 * desktop session, where `xdg-open` types by it too.
 */
final class XdgMimeTypeLookupTest extends TestCase
{
    private const string PATH = '/srv/medialib/Film.sup';

    /** @var list<list<string>> */
    private array $asked = [];

    public function testItAsksXdgMimeFirst(): void
    {
        $type = (new XdgMimeTypeLookup($this->runnerAnswering([[true, 0, "text/html\n"]]), true))->typeOf(self::PATH);

        self::assertSame('text/html', $type);
        self::assertSame([['xdg-mime', 'query', 'filetype', self::PATH]], $this->asked);
    }

    /** Xfce without the `gio` command makes `xdg-mime` print nothing and exit 0. */
    public function testAnEmptyAnswerFallsToMimetype(): void
    {
        $type = (new XdgMimeTypeLookup($this->runnerAnswering([[true, 0, ''], [true, 0, "text/html\n"]]), true))->typeOf(self::PATH);

        self::assertSame('text/html', $type);
        self::assertSame(
            [['xdg-mime', 'query', 'filetype', self::PATH], ['mimetype', '--brief', '--dereference', self::PATH]],
            $this->asked,
        );
    }

    public function testOutsideADesktopSessionAMissingMimetypeFallsToFile(): void
    {
        $runner = $this->runnerAnswering([[true, 0, ''], [false, 0, ''], [true, 0, "video/x-matroska\n"]]);

        self::assertSame('video/x-matroska', (new XdgMimeTypeLookup($runner, false))->typeOf(self::PATH));
        self::assertSame(['xdg-mime', 'mimetype', 'file'], array_map(static fn(array $argv): string => $argv[0], $this->asked));
        self::assertSame(['file', '--brief', '--dereference', '--mime-type', self::PATH], $this->asked[2]);
    }

    /**
     * On Xfce without the `gio` command and without `mimetype`, `exo-open` still types the file
     * through GIO, whose rules `file` does not share, so `file` is never asked there.
     */
    public function testInADesktopSessionFileIsNeverAsked(): void
    {
        $runner = $this->runnerAnswering([[true, 0, ''], [false, 0, ''], [true, 0, "video/mp4\n"]]);

        self::assertNull((new XdgMimeTypeLookup($runner, true))->typeOf(self::PATH));
        self::assertSame(['xdg-mime', 'mimetype'], array_map(static fn(array $argv): string => $argv[0], $this->asked));
    }

    public function testNoAnswerFromAnyGivesNoType(): void
    {
        $runner = $this->runnerAnswering([[false, 0, "text/plain\n"], [true, 2, "text/plain\n"], [true, 0, "cannot open\n"]]);

        self::assertNull((new XdgMimeTypeLookup($runner, false))->typeOf(self::PATH));
        self::assertCount(3, $this->asked);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function desktopSessions(): iterable
    {
        yield 'Xfce' => [['XDG_CURRENT_DESKTOP' => 'XFCE']];
        yield 'MATE' => [['XDG_CURRENT_DESKTOP' => 'MATE']];
        yield 'LXDE' => [['XDG_CURRENT_DESKTOP' => 'LXDE']];
        yield 'GNOME on Ubuntu' => [['XDG_CURRENT_DESKTOP' => 'ubuntu:GNOME']];
        yield 'GNOME Classic' => [['XDG_CURRENT_DESKTOP' => 'GNOME-Classic:GNOME']];
        yield 'KDE' => [['XDG_CURRENT_DESKTOP' => 'KDE']];
        yield 'Cinnamon' => [['XDG_CURRENT_DESKTOP' => 'X-Cinnamon']];
        yield 'a session name only' => [['DESKTOP_SESSION' => 'xfce']];
        yield 'Lubuntu by session name' => [['DESKTOP_SESSION' => 'Lubuntu']];
        yield 'the old MATE variable' => [['MATE_DESKTOP_SESSION_ID' => 'this-is-deprecated']];
        yield 'a display and no name' => [['DISPLAY' => ':0']];
        yield 'sway' => [['XDG_CURRENT_DESKTOP' => 'sway', 'WAYLAND_DISPLAY' => 'wayland-1']];
    }

    /** @param array<string, string> $environment */
    #[DataProvider('desktopSessions')]
    public function testANamedDesktopOrADisplayIsASession(array $environment): void
    {
        self::assertTrue(XdgMimeTypeLookup::isDesktopSession($environment));
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function noSessions(): iterable
    {
        yield 'the Server under systemd' => [['HOME' => '/var/lib/tabularr', 'PATH' => '/usr/bin:/bin']];
        yield 'nothing' => [[]];
        yield 'empty values' => [['DISPLAY' => '', 'XDG_CURRENT_DESKTOP' => '']];
        yield 'a desktop xdg-utils does not name, with no display' => [['XDG_CURRENT_DESKTOP' => 'sway']];
    }

    /** @param array<string, string> $environment */
    #[DataProvider('noSessions')]
    public function testNoDesktopAndNoDisplayIsNoSession(array $environment): void
    {
        self::assertFalse(XdgMimeTypeLookup::isDesktopSession($environment));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function mirroredLists(): iterable
    {
        yield 'desktop names' => ['DESKTOP_NAMES', XdgMimeTypeLookup::DESKTOP_NAMES];
        yield 'session variables' => ['SESSION_VARIABLES', XdgMimeTypeLookup::SESSION_VARIABLES];
    }

    /** @param list<string> $expected */
    #[DataProvider('mirroredLists')]
    public function testTheDesktopWindowKnowsTheSameSessions(string $constant, array $expected): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/desktop/src/program_files.rs');
        self::assertIsString($source);
        preg_match('/pub const ' . $constant . ': &\[&str\] = &\[(.*?)\];/s', $source, $list);
        $body = $list[1] ?? '';
        self::assertNotSame('', $body, 'program_files.rs declares ' . $constant . ' as one constant.');
        preg_match_all('/"([^"]+)"/', $body, $names);

        self::assertSame($expected, $names[1]);
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function answers(): iterable
    {
        yield 'a type' => ["video/x-matroska\n", 'video/x-matroska'];
        yield 'a type with a charset' => ["text/plain; charset=us-ascii\n", 'text/plain'];
        yield 'capitals and spaces' => ["  Text/HTML \r\n", 'text/html'];
        yield 'only the first line' => ["text/html\ntext/plain\n", 'text/html'];
        yield 'nothing' => ['', null];
        yield 'an error sentence' => ["xdg-mime: file '/x' does not exist\n", null];
        yield 'a bare word' => ["text\n", null];
    }

    #[DataProvider('answers')]
    public function testTheTypeIsTheFirstLineWithoutParameters(string $answer, ?string $type): void
    {
        self::assertSame($type, XdgMimeTypeLookup::typeIn($answer));
    }

    /**
     * A runner whose runs answer in turn, each as [ran, exit code, stdout].
     *
     * @param list<array{bool, int, string}> $answers
     */
    private function runnerAnswering(array $answers): CommandRunner
    {
        $current = [false, 0, ''];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('runWithTimeout')->willReturnCallback(
            function (CommandLine $command) use (&$answers, &$current): Result {
                $this->asked[] = $command->argv();
                $current = array_shift($answers) ?? [false, 0, ''];

                return $current[0] ? Result::success('ran') : Result::commandFailure('did not run');
            },
        );
        $runner->method('returnCode')->willReturnCallback(static function () use (&$current): int {
            return $current[1];
        });
        $runner->method('stdout')->willReturnCallback(static function () use (&$current): string {
            return $current[2];
        });

        return $runner;
    }
}
