<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Config\Config;
use App\Core\AppAddress;
use App\Notifications\ChatFact;
use App\Notifications\ChatLink;
use App\Notifications\ChatNotification;
use App\Notifications\NotificationTone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Notifications\ChatDeliveryFactory;

/**
 * A chat notification reads its title, tone, link, facts and extra links from the envelope,
 * and every chat type shows what it reads.
 */
final class ChatNotificationTest extends TestCase
{
    private const array SCAN_JOB = [
        'id'            => 45799,
        'taskKey'       => 'bb3ab062',
        'taskName'      => 'Library Scan',
        'status'        => 'completed',
        'targetPaths'   => ['/media/series/Mushi-Shi (2005)'],
        'origin'        => 'watch',
        'triggerSource' => 'watch',
        'dryRun'        => false,
        'counts'        => ['total' => 47, 'evaluated' => 47, 'changed' => 2, 'wouldChange' => 0, 'matched' => 0, 'skipped' => 0, 'deferred' => 0, 'failed' => 0],
        'errorMessage'  => null,
        'startedAt'     => '2026-11-03T02:51:24Z',
        'finishedAt'    => '2026-11-03T02:51:24Z',
    ];

    public function testEachEventLinksToThePageAboutIt(): void
    {
        $address = ChatDeliveryFactory::address(self::createStub(Config::class));
        $cases = [
            '/tasks?job=43880'        => ChatDeliveryFactory::taskFailed(),
            '/tasks?job=77'           => ChatDeliveryFactory::envelope('file.changed', 'Renamed.', ['jobId' => 77]),
            '/tasks?job=12'           => ChatDeliveryFactory::envelope('scan.finished', 'Scanned.', ['job' => ['id' => 12]]),
            '/settings/status'        => ChatDeliveryFactory::envelope('health.alert', 'A tool is missing.', ['issue' => ['severity' => 'warning']]),
            '/settings/notifications' => ChatDeliveryFactory::envelope('test', 'A test.'),
            '/'                       => ChatDeliveryFactory::envelope('title.added', 'Added.'),
            '/media/title/5/the-wire' => ChatDeliveryFactory::envelope('title.added', 'Added.', ['title' => ['id' => 5, 'name' => 'The Wire']]),
            // A change to one file opens its title with the file selected, and a trash, which
            // leaves no file, opens the title alone.
            '/media/title/5/the-wire?select_file=900' => ChatDeliveryFactory::envelope('file.changed', 'Renamed.', [
                'jobId' => 77,
                'title' => ['id' => 5, 'name' => 'The Wire'],
                'files' => [['id' => 900, 'name' => 'S01E01.mkv']],
            ]),
            '/media/title/6/heat' => ChatDeliveryFactory::envelope('file.changed', 'Trashed.', [
                'jobId' => 78,
                'title' => ['id' => 6, 'name' => 'Heat'],
                'files' => [],
            ]),
            // A run's summary covers many files, so it opens the run even when they share a title.
            '/tasks?job=79' => ChatDeliveryFactory::envelope('file.changed', 'Changed 3 files.', [
                'jobId'   => 79,
                'summary' => ['files' => 3, 'fileNames' => ['a.mkv'], 'changes' => ['renamed' => 3]],
                'title'   => ['id' => 5],
            ]),
        ];
        foreach ($cases as $path => $envelope) {
            $chat = ChatNotification::fromEnvelope((string) json_encode($envelope), $address);

            self::assertNotNull($chat, $path);
            self::assertSame('https://media.example.test/tabularr' . $path, $chat->link, $path);
        }
    }

    public function testTheTitleIsTheOptionNameAndAnEmptySentenceFallsBackToIt(): void
    {
        $address = ChatDeliveryFactory::address(self::createStub(Config::class), '');

        $test = ChatNotification::fromEnvelope((string) json_encode(ChatDeliveryFactory::envelope('test', 'A test.')), $address);
        $blank = ChatNotification::fromEnvelope((string) json_encode(ChatDeliveryFactory::envelope('update.available', ' ')), $address);

        self::assertSame([ChatNotification::TEST_TITLE, null, NotificationTone::Info], [$test?->title, $test?->link, $test?->tone]);
        self::assertSame(['Update Available', 'Update Available.'], [$blank?->title, $blank?->message]);
        self::assertNull(ChatNotification::fromEnvelope('not json', $address));
    }

    /** A scan raises `task.finished` and `scan.finished` with one sentence, and the two now read apart. */
    public function testTheScanPairIsToldApart(): void
    {
        $sentence = "'Library Scan' finished: 2 of 47 files modified. The file watcher started this run after files changed.";
        $task = $this->chat(ChatDeliveryFactory::envelope('task.finished', $sentence, ['job' => self::SCAN_JOB, 'targetPathsAfterRun' => self::SCAN_JOB['targetPaths']]));
        $scan = $this->chat(ChatDeliveryFactory::envelope('scan.finished', $sentence, [
            'job'        => self::SCAN_JOB,
            'libraryIds' => [1],
            'libraries'  => [['id' => 1, 'name' => 'Anime']],
            'counts'     => ['filesScanned' => 47, 'filesAdded' => 0, 'filesChanged' => 2, 'filesRenamed' => 0, 'filesMoved' => 0, 'filesMissing' => 0, 'titlesAdded' => 0, 'titlesNotAnnounced' => 0],
        ]));

        self::assertSame('Task Finished: Library Scan', $task->title);
        self::assertSame('Scan Finished: Library Scan', $scan->title);
        self::assertSame(
            ['Started By' => 'File Watcher', 'Duration' => 'Under 1 second', 'Files' => '2 changed of 47', 'Target' => 'Mushi-Shi (2005)'],
            $this->facts($task),
        );
        self::assertSame(
            ['Started By' => 'File Watcher', 'Duration' => 'Under 1 second', 'Files' => '47 scanned, 2 changed', 'Library' => 'Anime', 'Folder' => 'Mushi-Shi (2005)'],
            $this->facts($scan),
        );
        self::assertSame([NotificationTone::Success, NotificationTone::Success], [$task->tone, $scan->tone]);
    }

    /** A task's Target names the file as it is after the run, as its `file.changed` does. */
    public function testARenamedFileReadsWithItsNewName(): void
    {
        $chat = $this->chat(ChatDeliveryFactory::taskFailed());

        self::assertSame('Task Failed: Convert *VTT* Subtitles_v2', $chat->title);
        self::assertSame([
            'Started By' => 'Sonarr',
            'Duration'   => '2 minutes 4 seconds',
            'Files'      => '1 changed of 2, 1 failed',
            'Target'     => 'Pioneer One - S01E01 [SRT].mkv and 1 more',
            'Error'      => 'The disk holding the library is full.',
        ], $this->facts($chat));
    }

    /** An envelope written before `targetPathsAfterRun` reads the job's own paths. */
    public function testAnEnvelopeWithoutTheAfterRunPathsReadsTheJobsPaths(): void
    {
        $envelope = ChatDeliveryFactory::taskFailed();
        $data = $envelope['data'];
        self::assertInstanceOf(\stdClass::class, $data);
        unset($data->targetPathsAfterRun);

        self::assertSame('Pioneer One - S01E01.mkv and 1 more', $this->facts($this->chat($envelope))['Target']);
    }

    /** A file name with a backslash in it is named whole, and a path mapped for a receiver on Windows is split at its backslashes. */
    public function testATargetWithABackslashInItsNameIsNamedWhole(): void
    {
        $target = function (string $path): string {
            $task = $this->chat(ChatDeliveryFactory::envelope('task.finished', 'Done.', ['job' => self::SCAN_JOB, 'targetPathsAfterRun' => [$path]]));

            return $this->facts($task)['Target'];
        };

        self::assertSame('AC\\DC.mkv', $target('/media/music/AC\\DC.mkv'));
        self::assertSame('Show', $target('Z:\\TV\\Show\\'));
        self::assertSame('Mushi-Shi (2005)', $target('/media/series/Mushi-Shi (2005)/'));
    }

    /** Error shows only when it says more than the sentence. */
    public function testTheErrorThatRepeatsTheSentenceIsLeftOut(): void
    {
        $envelope = ChatDeliveryFactory::taskFailed('The disk holding the library is full.');

        self::assertArrayNotHasKey('Error', $this->facts($this->chat($envelope)));
    }

    /** A file change names the title and episode, and its file only in the sentence. */
    public function testAFileChangeNamesTheTitleAndEpisode(): void
    {
        $chat = $this->chat(ChatDeliveryFactory::envelope('file.changed', "'Remove Subtitles in Other Languages' rewrote Mushi-Shi (2005) - S01E26 [CMv1].mkv.", [
            'change'         => 'content_replaced',
            'jobId'          => 45796,
            'taskKey'        => '5cf91dee',
            'taskName'       => 'Remove Subtitles in Other Languages',
            'previousFileId' => 720814,
            'files'          => [['id' => 720815, 'name' => 'Mushi-Shi (2005) - S01E26 [CMv1].mkv', 'sizeBytes' => 2288180306]],
            'title'          => ['id' => 24855, 'kind' => 'series', 'name' => 'Mushi-Shi', 'year' => 2005],
            'entries'        => [['id' => 50563, 'volumeNumber' => 1, 'number' => 26, 'name' => 'The Sound of Footsteps on the Grass']],
            'library'        => ['id' => 1, 'name' => 'Anime'],
        ]));

        self::assertSame('File Changed by Task: Mushi-Shi (2005) S01E26', $chat->title);
        self::assertSame(['Task' => 'Remove Subtitles in Other Languages', 'Change' => 'Rewritten', 'Size' => '2.13 GB', 'Library' => 'Anime'], $this->facts($chat));
        self::assertSame(NotificationTone::Info, $chat->tone);
    }

    /**
     * A file whose episodes do not follow each other, or are of two seasons, names every one.
     *
     * @param list<array{int, int}> $episodes
     */
    #[DataProvider('filesOfEpisodes')]
    public function testAFileChangeNamesEveryEpisode(array $episodes, string $named): void
    {
        $chat = $this->chat(ChatDeliveryFactory::envelope('file.changed', 'Renamed.', [
            'change'  => 'renamed',
            'title'   => ['id' => 1, 'kind' => 'series', 'name' => 'Pioneer One', 'year' => 2010],
            'entries' => array_map(static fn(array $episode): array => ['id' => 1, 'volumeNumber' => $episode[0], 'number' => $episode[1], 'name' => null], $episodes),
        ]));

        self::assertSame('File Changed by Task: Pioneer One (2010)' . $named, $chat->title);
    }

    /** @return iterable<string, array{list<array{int, int}>, string}> */
    public static function filesOfEpisodes(): iterable
    {
        yield 'a gap' => [[[2, 18], [2, 20]], ' S02E18, E20'];
        yield 'two seasons' => [[[1, 24], [2, 1]], ' S01E24, S02E01'];
        yield 'linked out of order' => [[[1, 2], [1, 1]], ' S01E01-E02'];
        yield 'none' => [[], ''];
    }

    /** A double episode names its range, or each episode where they are no run, and a movie its year alone. */
    public function testAFileChangeOfADoubleEpisodeOrAMovie(): void
    {
        $double = $this->chat(ChatDeliveryFactory::envelope('file.changed', 'Split.', [
            'change'  => 'split_into_independent',
            'title'   => ['id' => 1, 'kind' => 'series', 'name' => 'Pioneer One', 'year' => 2010],
            'entries' => [['id' => 1, 'volumeNumber' => 1, 'number' => 1, 'name' => null], ['id' => 2, 'volumeNumber' => 1, 'number' => 2, 'name' => null]],
        ]));
        $movie = $this->chat(ChatDeliveryFactory::envelope('file.changed', 'Renamed.', [
            'change'  => 'renamed',
            'title'   => ['id' => 2, 'kind' => 'movie', 'name' => 'Tears of Steel', 'year' => 2012],
            'entries' => [],
        ]));
        $older = $this->chat(ChatDeliveryFactory::envelope('file.changed', 'Moved.', ['change' => 'moved', 'files' => []]));

        self::assertSame('File Changed by Task: Pioneer One (2010) S01E01-E02', $double->title);
        foreach (['S01E01, E03' => [1, 3], 'S01E01, S02E05' => [2, 5]] as $code => [$season, $number]) {
            $apart = $this->chat(ChatDeliveryFactory::envelope('file.changed', 'Split.', [
                'change'  => 'renamed',
                'title'   => ['id' => 1, 'kind' => 'series', 'name' => 'Pioneer One', 'year' => 2010],
                'entries' => [['id' => 1, 'volumeNumber' => 1, 'number' => 1, 'name' => null], ['id' => 2, 'volumeNumber' => $season, 'number' => $number, 'name' => null]],
            ]));
            self::assertSame('File Changed by Task: Pioneer One (2010) ' . $code, $apart->title);
        }
        self::assertSame('File Changed by Task: Tears of Steel (2012)', $movie->title);
        self::assertSame(['File Changed by Task', ['Change' => 'Moved']], [$older->title, $this->facts($older)], 'An envelope without the names still sends.');
    }

    public function testATitleShowsItsFactsAndDatabaseLinks(): void
    {
        $chat = $this->chat(ChatDeliveryFactory::envelope('title.added', 'Added Lake George to Videos.', [
            'title'   => [
                'id'              => 69774,
                'kind'            => 'movie',
                'name'            => 'Lake George',
                'year'            => 2025,
                'imdbId'          => 'tt30954182',
                'tmdbId'          => 1291487,
                'durationSeconds' => 5100,
                'certification'   => 'NR',
                'genres'          => ['Action', 'Crime'],
                'ratings'         => ['imdb' => 8, 'tmdb' => 6.8, 'rottenTomatoesCritic' => 96, 'rottenTomatoesAudience' => null, 'metacritic' => null],
            ],
            'library' => ['id' => 11, 'name' => 'Videos'],
        ]));

        self::assertSame('Title Added: Lake George (2025)', $chat->title);
        self::assertSame([
            'Kind'    => 'Movie',
            'Runtime' => '1h 25m',
            'Rated'   => 'NR',
            'Genres'  => 'Action, Crime',
            'Ratings' => 'IMDb 8, TMDB 6.8, Rotten Tomatoes 96%',
            'Library' => 'Videos',
        ], $this->facts($chat));
        self::assertEquals([
            new ChatLink('IMDb', 'https://www.imdb.com/title/tt30954182/'),
            new ChatLink('TMDB', 'https://www.themoviedb.org/movie/1291487'),
        ], $chat->links);
    }

    /** A fact that repeats the title's subject is left out, so a test shows none. */
    public function testAFactNeverRepeatsTheSubject(): void
    {
        $update = $this->chat(ChatDeliveryFactory::envelope('update.available', 'Tabularr 0.2.0-beta is available.', [
            'currentVersion' => '0.1.0.9177-beta', 'latestVersion' => '0.2.0-beta', 'channel' => 'beta', 'notesUrl' => 'https://tabularr.example/releases/0.2.0-beta',
        ]));
        $health = $this->chat(ChatDeliveryFactory::envelope('health.alert', 'Settings → Status lists an issue: 17 tasks failed.', [
            'issue' => ['key' => 'task.failures', 'severity' => 'warning', 'title' => '17 tasks failed', 'message' => 'Scan & Update: Nothing to scan, and 16 more'],
        ]));
        $test = $this->chat(ChatDeliveryFactory::envelope('test', 'A test.', ['target' => ['id' => 1, 'name' => 'Lab Discord']]));

        self::assertSame(['Update Available: 0.2.0-beta', ['Running' => '0.1.0.9177-beta', 'Channel' => 'Beta']], [$update->title, $this->facts($update)]);
        self::assertEquals([new ChatLink('Release Notes', 'https://tabularr.example/releases/0.2.0-beta')], $update->links);
        self::assertSame(['Health Alert: 17 tasks failed', ['Severity' => 'Warning', 'Details' => 'Scan & Update: Nothing to scan, and 16 more']], [$health->title, $this->facts($health)]);
        self::assertSame(['Test Notification: Lab Discord', []], [$test->title, $this->facts($test)]);
    }

    /** Started By names who set the run going from its origin, and You for a person. */
    public function testStartedByNamesTheOrigin(): void
    {
        $cases = ['manual' => 'You', 'scan_all' => 'You', 'search_bar' => 'You', 'schedule_catchup' => 'Schedule', 'auto_missing' => 'Tabularr', 'cli' => 'Command Line', 'schedule' => 'Schedule', 'external' => 'API', 'script' => 'Trigger', 'radarr' => 'Radarr', 'auto' => 'Tabularr'];
        foreach ($cases as $origin => $name) {
            $chat = $this->chat(ChatDeliveryFactory::envelope('task.finished', 'Done.', ['job' => ['id' => 1, 'taskName' => 'Remux', 'origin' => $origin, 'triggerSource' => $origin]]));

            self::assertSame($name, $this->facts($chat)['Started By'] ?? null, $origin);
        }
    }

    /** A caller's label follows the origin's name and never replaces it, so an API call labeled manual is no person. */
    public function testALabelFollowsTheOriginAndAnEnvelopeWithoutOneLeavesStartedByOut(): void
    {
        $cases = [
            'API (manual)'   => ['external', 'manual'],
            'API (cli)'      => ['external', 'cli'],
            'API (schedule)' => ['external', 'schedule'],
            'API (sonarr)'   => ['external', 'sonarr'],
            'API (servarr)'  => ['external', 'servarr'],
            'Trigger (manual)' => ['script', 'manual'],
        ];
        foreach ($cases as $name => [$origin, $label]) {
            $chat = $this->chat(ChatDeliveryFactory::envelope('task.finished', 'Done.', ['job' => ['id' => 1, 'taskName' => 'Remux', 'origin' => $origin, 'triggerSource' => $label]]));

            self::assertSame($name, $this->facts($chat)['Started By'] ?? null, $label);
        }
        $chat = $this->chat(ChatDeliveryFactory::envelope('task.finished', 'Done.', ['job' => ['id' => 1, 'taskName' => 'Remux', 'triggerSource' => 'manual']]));
        self::assertArrayNotHasKey('Started By', $this->facts($chat));
    }

    public function testTheMomentAndTheSenderComeFromTheEnvelope(): void
    {
        $chat = $this->chat(ChatDeliveryFactory::taskFailed());

        self::assertSame(['2026-11-03T14:22:05Z', 'Tabularr 0.1.0-beta'], [$chat->occurredAt, $chat->footer]);
    }

    /** @param array<string, mixed> $envelope */
    private function chat(array $envelope): ChatNotification
    {
        $chat = ChatNotification::fromEnvelope((string) json_encode($envelope), new AppAddress(self::createStub(Config::class)));
        self::assertNotNull($chat);

        return $chat;
    }

    /** @return array<string, string> */
    private function facts(ChatNotification $chat): array
    {
        return array_combine(
            array_map(static fn(ChatFact $fact): string => $fact->label, $chat->facts),
            array_map(static fn(ChatFact $fact): string => $fact->value, $chat->facts),
        );
    }
}
