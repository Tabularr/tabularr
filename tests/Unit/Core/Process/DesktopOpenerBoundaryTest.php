<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\DesktopOpenAction;
use App\Core\Process\DesktopOpener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\RecordingDesktopSpawner;

final class DesktopOpenerBoundaryTest extends TestCase
{
    public function testDefaultPlatformMatchesTheHostWithoutStartingAProcess(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner());

        self::assertSame(
            PHP_OS_FAMILY === 'Windows' ? ['explorer.exe', 'C:\\Media\\film.mkv'] : ['xdg-open', 'C:/Media/film.mkv'],
            $opener->commandsFor(DesktopOpenAction::Open, 'C:/Media/film.mkv')[0]->argv(),
        );
    }

    public function testBothEntryPointsTrimPathsBeforeSelectingTheCommand(): void
    {
        $spawner = new RecordingDesktopSpawner();
        $opener = new DesktopOpener($spawner, onWindows: true);

        self::assertTrue($opener->run(DesktopOpenAction::Open, " \tC:/Media/film.mkv\r\n")->isSuccess());
        self::assertSame([['explorer.exe', 'C:\\Media\\film.mkv']], $spawner->argvs());
        self::assertSame(['explorer.exe', 'C:\\Media\\film.mkv'], $opener->commandsFor(DesktopOpenAction::Open, ' C:/Media/film.mkv ')[0]->argv());
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidPaths(): iterable
    {
        yield 'empty' => ['', 'No path was given.'];
        yield 'whitespace' => [" \t\r\n", 'No path was given.'];
        yield 'relative' => [' relative/film.mkv ', 'Not an absolute path: relative/film.mkv'];
    }

    #[DataProvider('invalidPaths')]
    public function testInvalidPathsExplainTheRefusalAndNeverReachTheSpawner(string $path, string $message): void
    {
        $spawner = new RecordingDesktopSpawner();
        $result = (new DesktopOpener($spawner, onWindows: true))->run(DesktopOpenAction::Open, $path);

        self::assertTrue($result->isFailure());
        self::assertSame($message, $result->getMessage());
        self::assertSame([], $spawner->argvs());
    }

    public function testExhaustedFallbackNamesTheRequestedAction(): void
    {
        $result = (new DesktopOpener(new RecordingDesktopSpawner(fails: true), onWindows: true))
            ->run(DesktopOpenAction::Reveal, 'C:/Media/film.mkv');

        self::assertTrue($result->isFailure());
        self::assertSame('This computer has no program to reveal that file with.', $result->getMessage());
        self::assertSame('DesktopOpener', $result->getCategory());
    }
}
