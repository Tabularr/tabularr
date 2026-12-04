<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Config\SettingsRegistry;
use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Execution\Support\TaskTargetWait;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\HeldPathAnswerProbe;
use Tests\Support\Logging\SpyLogger;

/**
 * A task whose targets sit on a share that does not answer says which folder it waits for,
 * keeps waiting, and goes on the moment the folder answers. It asks about the library folder
 * holding each target rather than every file, and about the first target too.
 */
final class TaskTargetWaitTest extends TestCase
{
    private const string SERIES = '/srv/library/media/Series/TV-MAIN-SD';
    private const string MOVIES = '/srv/library/media/Videos/Movies';
    private const string EPISODE = self::SERIES . '/Frasier (1993) {tvdb-77811}/Season 11/Frasier - S11E01.mkv';

    public function testTargetsAreAskedAboutThroughTheFoldersHoldingThem(): void
    {
        $wait = $this->wait(new HeldPathAnswerProbe());

        self::assertSame(
            [self::SERIES, '/downloads/loose.mkv', self::MOVIES, self::EPISODE],
            $wait->foldersToAsk([
                self::EPISODE,
                self::SERIES . '/Frasier (1993) {tvdb-77811}/Season 11/Frasier - S11E02.mkv',
                '/downloads/loose.mkv',
                self::MOVIES . '/Dune (2021)/Dune.mkv',
            ]),
        );
        self::assertSame([], $wait->foldersToAsk([]));
    }

    public function testFoldersThatAnswerAtOnceSayNothing(): void
    {
        $messages = [];
        $logger = new SpyLogger();
        $probe = new HeldPathAnswerProbe();

        $waited = $this->wait($probe, $logger)->await([self::EPISODE], static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        self::assertFalse($waited);
        self::assertSame([['paths' => [self::SERIES, self::EPISODE], 'patience' => SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS]], $probe->asked);
        self::assertSame([], $messages);
        self::assertSame([], $logger->entries);
    }

    public function testASilentFolderBecomesTheTasksLineAndOneNoticeAndTheTaskGoesOn(): void
    {
        $messages = [];
        $logger = new SpyLogger();
        $probe = new HeldPathAnswerProbe([self::SERIES => 25]);

        $waited = $this->wait($probe, $logger)->await([self::EPISODE], static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        self::assertTrue($waited);
        self::assertSame('Waiting for ' . self::SERIES . ' to answer, silent for 3 seconds.', $messages[0]);
        self::assertSame('Waiting for ' . self::SERIES . ' to answer, silent for 1 minute.', end($messages));
        self::assertSame([self::SERIES, self::EPISODE], $probe->answered, 'the wait ends when the folder answers, and the target is asked next');
        $notices = array_values(array_filter($logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Notice));
        self::assertCount(1, $notices);
        self::assertSame(
            'Waiting for ' . self::SERIES . ' to answer. It has been silent for 3 seconds, and the task goes on when it answers.',
            $notices[0]['message'],
        );
        foreach ($logger->entries as $entry) {
            self::assertNotContains($entry['level'], [LogLevel::Warning, LogLevel::Error], 'a wait is not an Events row');
        }
    }

    public function testATaskWithNoTargetsAsksNothing(): void
    {
        $probe = new HeldPathAnswerProbe();

        self::assertFalse($this->wait($probe)->await([], static function (): void {}));
        self::assertSame([], $probe->asked);
    }

    private function wait(HeldPathAnswerProbe $probe, ?SpyLogger $logger = null): TaskTargetWait
    {
        $logger ??= new SpyLogger();
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([self::SERIES, self::MOVIES, '/srv/library/media/Series']));

        return new TaskTargetWait(
            new PathAnswerWait($probe, $logger),
            new LibraryPathGuard($libraries, self::createStub(LoggerInterface::class), new ResultHandler($logger)),
        );
    }
}
