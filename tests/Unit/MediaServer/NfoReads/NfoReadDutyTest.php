<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\NfoReads;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ScanRequests;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaServer\NfoReads\MediaServerNfoReader;
use App\MediaServer\NfoReads\NfoReadAnswer;
use App\MediaServer\NfoReads\NfoReadDuty;
use App\MediaServer\NfoReads\NfoReadLedgers;
use App\MediaServer\NfoReads\NfoReadRun;
use App\MediaServer\NfoReads\NfoReadServers;
use App\MediaServer\NfoReads\NfoReadTitle;
use App\MediaServer\Notify\RequestPacer;
use App\MediaServer\SeriesWriters\SeriesTwins;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The background runner has the media servers read what a run wrote, once the run is over, one request a pass. */
final class NfoReadDutyTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;

    private const string SHOW = '/media/tv/Firefly';
    private const string OTHER_SHOW = '/media/tv/Serenity';
    private const string MOVIE = '/media/movies/Alien (1979)';

    private string $directory;
    private SpyLogger $logger;
    private RecordingSleeper $sleeper;
    private SettableMonotonicClock $clock;

    /** @var list<string> connection and title of each request, in order */
    private array $asked = [];

    /** @var array<string, bool> by connection, whether its server answers */
    private array $answers = [];

    /** @var list<string> The connections asked for what their reader held for the end of the ledger. */
    private array $lasts = [];

    /** @var array<string, bool> The title folders a reader answers it holds for the end of the ledger. */
    private array $heldFolders = [];

    /** @var list<Connection> */
    private array $connections;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('nfo-reads');
        $this->logger = new SpyLogger();
        $this->sleeper = new RecordingSleeper();
        $this->clock = new SettableMonotonicClock();
        $this->connections = [self::connection('plex1', 'Office Plex', 'plex', 'http://plex:32400'), self::connection('jf', 'Jellyfin', 'jellyfin', 'http://jf:8096')];
    }

    private static function connection(string $id, string $name, string $type, string $url, ScanRequests $requests = ScanRequests::App): Connection
    {
        return new Connection($id, $name, $type, true, $url, 0, false, '', 'token', '', [], $requests);
    }

    private function ledgers(): NfoReadLedgers
    {
        return new NfoReadLedgers($this->directory . '/owed', $this->logger);
    }

    private function servers(): NfoReadServers
    {
        $reader = new class ($this) implements MediaServerNfoReader {
            public function __construct(private readonly NfoReadDutyTest $test) {}

            public function types(): array
            {
                return ['plex', 'jellyfin'];
            }

            public function read(Connection $connection, string $baseUrl, NfoReadTitle $title): Result
            {
                return $this->test->read($connection, $title);
            }

            public function afterLedger(Connection $connection, string $baseUrl): Result
            {
                return $this->test->afterLedger($connection);
            }
        };
        $servers = self::createStub(NfoReadServers::class);
        $servers->method('covering')->willReturnCallback(fn(): array => $this->connections);
        $servers->method('keys')->willReturn(\App\MediaServer\Notify\ServerKeys::byAddress());
        $servers->method('serverOf')->willReturnCallback(static fn(Connection $connection): string => $connection->address);
        $servers->method('baseUrl')->willReturnCallback(static fn(Connection $connection): string => $connection->address);
        $servers->method('connection')->willReturnCallback(fn(string $id): ?Connection => array_find($this->connections, static fn(Connection $c): bool => $c->id === $id));
        $servers->method('readerFor')->willReturn($reader);
        $servers->method('items')->willReturn(Result::successWithArray([['library' => '2', 'id' => '77']]));

        return $servers;
    }

    /** @return Result<null> */
    public function afterLedger(Connection $connection): Result
    {
        $this->lasts[] = $connection->id;
        if (!($this->answers[$connection->id] ?? true)) {
            return Result::dependencyFailure($connection->name . ' did not answer.', LogLevel::Warning);
        }

        return Result::success();
    }

    /** @return Result<NfoReadAnswer> */
    public function read(Connection $connection, NfoReadTitle $title): Result
    {
        $this->asked[] = $connection->id . ' ' . $title->folder;
        if (!($this->answers[$connection->id] ?? true)) {
            return Result::dependencyFailure($connection->name . ' did not answer.', LogLevel::Warning);
        }

        return Result::successWithObject(($this->heldFolders[$title->folder] ?? false) ? NfoReadAnswer::Held : NfoReadAnswer::Asked);
    }

    private function writers(): SeriesWriters
    {
        $twins = self::createStub(SeriesTwins::class);
        $twins->method('with')->willReturnCallback(static fn(array $paths): Result => Result::successWithArray($paths));
        $putBack = self::createStub(WatchPutBackService::class);
        $putBack->method('free')->willReturn(Result::success());

        return new SeriesWriters($this->directory . '/writers', $twins, $putBack);
    }

    private function duty(int $gapMs = 1000): NfoReadDuty
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn($gapMs);

        return new NfoReadDuty($this->ledgers(), $this->servers(), new RequestPacer($this->directory . '/pacing', $this->logger, $this->sleeper->now(...), $this->sleeper->sleep(...)), $this->writers(), $config, $this->clock, $this->logger);
    }

    /** A run that wrote the titles and is over. */
    private function finishedRun(string ...$titles): void
    {
        $run = new NfoReadRun($this->ledgers(), $this->servers());
        $run->begin();
        foreach ($titles as $title) {
            $kind = str_starts_with($title, '/media/tv/') ? MediaKind::Series : MediaKind::Movie;
            $run->wrote(1, $kind, $title, $title, $title . '/a.nfo');
            $run->wrote(1, $kind, $title, $title, $title . '/b.nfo');
        }
        $run->end();
        $this->settle();
    }

    /** Ages the ledgers past the moment a run locks one. */
    private function settle(): void
    {
        foreach ($this->files() as $file) {
            touch($file, time() - 60);
        }
    }

    /** @return list<string> */
    private function warnings(): array
    {
        return array_values(array_map(
            static fn(array $entry): string => is_array($entry['message']) ? implode(' ', $entry['message']) : $entry['message'],
            array_filter($this->logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Warning),
        ));
    }

    /** @return list<string> */
    private function files(): array
    {
        return glob($this->directory . '/owed/*.ledger') ?: [];
    }

    private function pass(NfoReadDuty $duty, int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            self::assertNotFailed($duty->tick());
            $this->sleeper->advanceMilliseconds(1000);
        }
    }

    public function testEachServerIsAskedOncePerTitleWithTheGapBetweenRequests(): void
    {
        $this->finishedRun(self::SHOW, self::MOVIE);
        $duty = $this->duty();

        self::assertNotFailed($duty->tick());
        self::assertNotFailed($duty->tick());
        self::assertSame(['plex1 ' . self::SHOW, 'jf ' . self::SHOW], $this->asked, 'Two servers each take one, and the second request to one server waits its gap.');
        $this->sleeper->advanceMilliseconds(1000);
        $this->pass($duty, 4);

        self::assertSame(['plex1 ' . self::SHOW, 'jf ' . self::SHOW, 'plex1 ' . self::MOVIE, 'jf ' . self::MOVIE], $this->asked);
        self::assertSame([], $this->sleeper->sleeps, 'The runner never waits.');
        self::assertSame([], $this->files(), 'A ledger with nothing left goes.');
    }

    public function testTwoConnectionsToOneServerAskItOnce(): void
    {
        $this->connections = [self::connection('plex1', 'Plex', 'plex', 'http://plex:32400'), self::connection('plex2', 'Plex Movies', 'plex', 'http://plex:32400')];
        $this->finishedRun(self::SHOW);
        $this->pass($this->duty(), 3);

        self::assertSame(['plex1 ' . self::SHOW], $this->asked);
        self::assertSame([], $this->files());
    }

    public function testARunThatIsNotOverIsLeftAlone(): void
    {
        $run = new NfoReadRun($this->ledgers(), $this->servers());
        $run->begin();
        $run->wrote(1, MediaKind::Series, self::SHOW, self::SHOW, self::SHOW . '/tvshow.nfo');
        $this->settle();
        $this->pass($this->duty(), 2);
        self::assertSame([], $this->asked, 'The run still holds its ledger.');

        $run->end();
        $this->settle();
        $this->clock->advance(60.0);
        $this->pass($this->duty(), 3);
        self::assertSame(['plex1 ' . self::SHOW, 'jf ' . self::SHOW], $this->asked);
    }

    public function testARunWhoseProcessEndedIsAskedFor(): void
    {
        $run = new NfoReadRun($this->ledgers(), $this->servers());
        $run->begin();
        $run->wrote(1, MediaKind::Movie, self::MOVIE, self::MOVIE, self::MOVIE . '/movie.nfo');
        // A worker that ends lets go of the lock without saying so.
        $run->begin();
        $this->settle();
        $this->pass($this->duty(), 3);

        self::assertSame(['plex1 ' . self::MOVIE, 'jf ' . self::MOVIE], $this->asked);
    }

    public function testAMovieWithoutAFolderOfItsOwnIsAskedForTheFolderItShares(): void
    {
        $run = new NfoReadRun($this->ledgers(), $this->servers());
        $run->begin();
        $run->wrote(1, MediaKind::Movie, '/media/movies/Alien.mkv', '/media/movies', '/media/movies/Alien.nfo');
        $run->end();
        $this->settle();
        $this->pass($this->duty(), 3);

        self::assertSame(['plex1 /media/movies', 'jf /media/movies'], $this->asked);
    }

    public function testAServerThatDoesNotAnswerIsAskedAgainAndNamedAfterADay(): void
    {
        $this->answers['plex1'] = false;
        $this->finishedRun(self::SHOW, self::MOVIE);
        $duty = $this->duty();
        $this->pass($duty, 4);
        self::assertSame(['plex1 ' . self::SHOW, 'jf ' . self::SHOW, 'jf ' . self::MOVIE], $this->asked, 'A server that did not answer is left alone, and the other goes on.');
        self::assertSame(15, $duty->secondsUntilNextTick(), 'The pass waits no longer than its next look for runs.');

        $this->clock->advance(300.0);
        $this->pass($duty, 2);
        self::assertSame('plex1 ' . self::SHOW, $this->asked[3], 'It is asked again after five minutes.');

        $this->answers['plex1'] = true;
        $this->clock->advance(300.0);
        $this->pass($duty, 3);
        self::assertSame(['plex1 ' . self::SHOW, 'plex1 ' . self::MOVIE], array_slice($this->asked, 4));
        self::assertSame([], $this->files());
        self::assertSame([], $this->warnings());

        $this->asked = [];
        $this->answers['plex1'] = false;
        $this->finishedRun(self::OTHER_SHOW);
        $duty = $this->duty();
        $this->pass($duty, 3);
        for ($i = 0; $i < 290; $i++) {
            $this->clock->advance(300.0);
            $this->pass($duty);
        }
        $warnings = $this->warnings();
        self::assertCount(1, $warnings);
        self::assertStringStartsWith('Office Plex did not answer for a day, so it was not asked to read the NFO files Tabularr wrote for 1 title.', $warnings[0]);
        self::assertSame([], $this->files(), 'Nothing is owed once it is named.');
    }

    public function testARunAfterAServerStoppedAnsweringIsNotHeldByIt(): void
    {
        $this->answers['plex1'] = false;
        $this->finishedRun(self::SHOW);
        $duty = $this->duty();
        $this->pass($duty, 2);
        self::assertSame(['plex1 ' . self::SHOW, 'jf ' . self::SHOW], $this->asked);

        $this->finishedRun(self::MOVIE);
        $this->clock->advance(15.0);
        $this->pass($duty, 2);
        self::assertSame(['plex1 ' . self::SHOW, 'jf ' . self::SHOW, 'jf ' . self::MOVIE], $this->asked, 'The later run is read while the server that did not answer waits.');
    }

    public function testASeriesAnotherTaskHoldsIsAskedOnceItIsLetGo(): void
    {
        $claim = $this->writers()->claim(SeriesWriters::SET_EPISODE_ORDER, [self::SHOW]);
        self::assertTrue($claim->isSuccess());
        $this->finishedRun(self::SHOW, self::MOVIE);
        $duty = $this->duty();
        $this->pass($duty, 3);
        self::assertSame(['plex1 ' . self::MOVIE, 'jf ' . self::MOVIE], $this->asked, 'The movie is asked for, and the held series waits.');

        $claim->getValue()->release();
        $this->clock->advance(300.0);
        $this->pass($duty, 3);
        self::assertSame(['plex1 ' . self::SHOW, 'jf ' . self::SHOW], array_slice($this->asked, 2));
        self::assertSame([], $this->files());
    }

    public function testASeriesHeldForADayIsNamed(): void
    {
        $claim = $this->writers()->claim(SeriesWriters::SET_EPISODE_ORDER, [self::SHOW]);
        self::assertTrue($claim->isSuccess());
        $this->finishedRun(self::SHOW);
        $duty = $this->duty();
        for ($i = 0; $i < 290; $i++) {
            $this->pass($duty);
            $this->clock->advance(300.0);
        }

        self::assertSame([], $this->asked);
        $warnings = $this->warnings();
        self::assertCount(1, $warnings);
        self::assertStringContainsString('because another task held the series for a day: Set Episode Order in Media Servers is working on it.', $warnings[0]);
        self::assertSame([], $this->files());
    }

    /**
     * A title a server reaches only through its whole library is held by its reader, and the server is
     * asked once more after the last title of the run for what it held, once however many titles it
     * held. The titles count as asked only then, so a runner that stops before it asks them again.
     */
    public function testWhatAReaderHeldIsAskedForOnceAfterTheLastTitleOfTheRun(): void
    {
        $this->connections = [self::connection('jf', 'Jellyfin', 'jellyfin', 'http://jf:8096')];
        $this->heldFolders = [self::SHOW => true, self::MOVIE => true];
        $this->finishedRun(self::SHOW, self::MOVIE);
        $first = $this->duty();
        $this->pass($first, 2);
        self::assertSame(['jf ' . self::SHOW, 'jf ' . self::MOVIE], $this->asked);
        self::assertSame([], $this->lasts, 'Nothing is sent until the last title is asked about.');
        $first->shutdown();
        $this->settle();

        $this->asked = [];
        $this->clock->advance(60.0);
        $second = $this->duty();
        $this->pass($second, 4);
        self::assertSame(['jf ' . self::SHOW, 'jf ' . self::MOVIE], $this->asked, 'A runner that stopped before the last request asks the held titles again.');
        self::assertSame(['jf'], $this->lasts, 'Once for the whole run.');
        self::assertSame([], $this->files());
    }

    public function testASecondRunnerAsksWhatTheFirstDidNot(): void
    {
        $this->finishedRun(self::SHOW, self::MOVIE);
        $first = $this->duty();
        $this->pass($first);
        $first->shutdown();
        self::assertCount(1, $this->files());
        $this->settle();

        $this->clock->advance(60.0);
        $this->pass($this->duty(), 4);
        self::assertSame(['plex1 ' . self::SHOW, 'jf ' . self::SHOW, 'plex1 ' . self::MOVIE, 'jf ' . self::MOVIE], $this->asked, 'Nothing is asked twice.');
    }

    public function testTheRunSaysWhoIsAsked(): void
    {
        $run = new NfoReadRun($this->ledgers(), $this->servers());
        $run->begin();
        self::assertSame('', $run->end(), 'A run that wrote nothing says nothing.');
        self::assertSame([], $this->files(), 'and leaves no ledger.');

        $run->begin();
        $run->wrote(1, MediaKind::Series, self::SHOW, self::SHOW, self::SHOW . '/tvshow.nfo');
        $run->wrote(1, MediaKind::Series, self::SHOW, self::SHOW, self::SHOW . '/S01E01.nfo');
        $run->wrote(2, MediaKind::Movie, self::MOVIE, self::MOVIE, self::MOVIE . '/movie.nfo');
        self::assertSame('Office Plex and Jellyfin are asked to read the files of 2 titles now that the run is over.', $run->end());

        $this->connections = [];
        $run->begin();
        $run->wrote(2, MediaKind::Movie, self::MOVIE, self::MOVIE, self::MOVIE . '/movie.nfo');
        self::assertSame('No media server that takes Tabularr\'s changes holds the 1 title written for.', $run->end());
    }
}
