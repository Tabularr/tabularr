<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Config\Registry\LibraryRegistry;
use App\Core\Health\HealthSeverity;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Watch\WatchLimitHealthCheck;
use App\Library\Watch\WatchPathMeasure;
use App\Library\Watch\WatchPathState;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;
use Tests\Support\Watch\InMemoryWatchScopeRecord;

/**
 * The watch-limit row reads the watcher's record: an error for a path left out, a warning at 80%
 * of the limit, and nothing once every monitored path fits under it.
 */
final class WatchLimitHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    private InMemoryWatchScopeRecord $record;

    protected function setUp(): void
    {
        $this->record = new InMemoryWatchScopeRecord();
    }

    public function testAScopeWellUnderTheLimitIsQuiet(): void
    {
        $this->rows([['/media/films', WatchPathState::Watched, 1_000]]);

        self::assertSame([], $this->check(['/media/films'])->issues());
    }

    public function testAPathLeftOutIsAnErrorNamingItTheCountTheLimitAndTheCommands(): void
    {
        $this->rows([
            ['/media/films', WatchPathState::Watched, 6_000],
            ['/media/series', WatchPathState::LimitReached, 4_000],
        ]);

        $issues = $this->check(['/media/films', '/media/series'])->issues();

        self::assertCount(1, $issues);
        $issue = $issues[0];
        self::assertSame(WatchLimitHealthCheck::KEY, $issue->key);
        self::assertSame(HealthSeverity::Error, $issue->severity);
        self::assertSame('A library path is not monitored', $issue->title);
        self::assertStringContainsString('/media/series', $issue->message);
        self::assertStringContainsString('the 8,192 inotify watches', $issue->message);
        self::assertStringContainsString('The monitored paths use 6,000', $issue->message);
        self::assertStringContainsString('needs 10,000', $issue->message);
        self::assertStringContainsString('Raise the limit to 65,536', $issue->message);
        self::assertStringContainsString('turn monitoring off for a path', $issue->message);
        self::assertSame(['sudo sysctl fs.inotify.max_user_watches=65536', 'echo fs.inotify.max_user_watches=65536 | sudo tee /etc/sysctl.d/60-tabularr-inotify.conf'], $issue->commands);
        self::assertSame('/settings/libraries?edit_path=%2Fmedia%2Fseries', $issue->actionUrl);
    }

    /** Paths that fit by their count were refused because another program holds watches, which the row says. */
    public function testPathsThatFitByCountNameTheOtherProgram(): void
    {
        $this->rows([
            ['/media/films', WatchPathState::Watched, 3_001],
            ['/media/series', WatchPathState::LimitReached, 3_001],
        ]);

        $message = $this->check(['/media/films', '/media/series'])->issues()[0]->message;

        self::assertStringContainsString('Another program running as the same account holds watches too', $message);
    }

    public function testSeveralPathsLeftOutLinkToTheLibraries(): void
    {
        $this->rows([
            ['/media/series', WatchPathState::LimitReached, 9_000, false],
            ['/media/music', WatchPathState::LimitReached, 9_000, false],
        ]);

        $issue = $this->check(['/media/series', '/media/music'])->issues()[0];

        self::assertSame('2 library paths are not monitored', $issue->title);
        self::assertStringContainsString('needs at least 18,000', $issue->message);
        self::assertSame('/settings/libraries', $issue->actionUrl);
    }

    public function testAScopeAtEightyPercentIsAWarning(): void
    {
        $this->rows([['/media/films', WatchPathState::Watched, 6_600]]);

        $issues = $this->check(['/media/films'])->issues();

        self::assertCount(1, $issues);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertStringContainsString('use 6,600 of the 8,192 inotify watches', $issues[0]->message);
        self::assertNotSame([], $issues[0]->commands);
    }

    /** Turning monitoring off for the path clears the row at once, before the watcher fills again. */
    public function testAPathWhoseMonitoringIsOffNoLongerCounts(): void
    {
        $this->rows([
            ['/media/films', WatchPathState::Watched, 1_000],
            ['/media/series', WatchPathState::LimitReached, 9_000],
        ]);

        self::assertSame([], $this->check(['/media/films'])->issues());
    }

    public function testRowsTheWatcherTurnedOffAreIgnored(): void
    {
        $this->rows([['/media/series', WatchPathState::Off, 9_000]]);

        self::assertSame([], $this->check(['/media/series'])->issues());
    }

    /** A record that cannot be read gives the muted row, because a path may be left unwatched. */
    public function testAnUnreadableRecordSaysMonitoringWasNotChecked(): void
    {
        $this->record->readFailure = 'runtime.db is locked';

        self::assertNotChecked($this->check(['/media/films'])->issues(), WatchLimitHealthCheck::KEY);
    }

    /** With no monitored path there is nothing to check, so a record that cannot be read says nothing. */
    public function testNoMonitoredPathReadsNothing(): void
    {
        $this->record->readFailure = 'runtime.db is locked';

        self::assertSame([], $this->check([])->issues());
    }

    /** @param list<array{0: string, 1: WatchPathState, 2: int, 3?: bool}> $rows */
    private function rows(array $rows): void
    {
        foreach ($rows as $row) {
            $this->record->rows[$row[0]] = new WatchPathMeasure($row[0], $row[1], $row[2], $row[3] ?? true, 8192, '2026-11-13 12:00:00');
        }
    }

    /** @param list<string> $monitored */
    private function check(array $monitored): WatchLimitHealthCheck
    {
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getInotifyEnabledPaths')->willReturn(array_map(
            static fn(string $path): array => ['library_id' => 'l', 'library_name' => 'L', 'path' => $path, 'title_depth' => 1, 'title_folder_exceptions' => []],
            $monitored,
        ));

        return new WatchLimitHealthCheck($this->record, $libraries, new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
