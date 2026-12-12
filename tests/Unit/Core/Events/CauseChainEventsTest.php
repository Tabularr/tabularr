<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Events;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Events\EventBuffer;
use App\Core\Events\EventFlusher;
use App\Core\Events\EventRepository;
use App\Core\Events\FlushedEventsAnnouncer;
use App\Core\Events\OutboxFlush;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogThreshold;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\CollectingLogSink;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * One fault that four layers log, each translating the one below with `withCause()`, is one row
 * on the Events page, while every layer keeps its own log line. Fix IsStreamable on a file with
 * no readable index wrote four Error rows for it (FfprobeClient, Mp4ChapterStreams,
 * FixIsStreamable, and AbstractBatchProcessor).
 */
final class CauseChainEventsTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const string PATH = '/srv/lib/Anime/Broken Stream (2020)/Season 01/Broken Stream (2020) - S01E01.mp4';

    private ?SqliteConnection $db = null;
    private EventBuffer $buffer;
    private CollectingLogSink $file;
    private ResultHandler $handler;

    protected function setUp(): void
    {
        $this->buffer = new EventBuffer();
        $this->file = new CollectingLogSink();
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturn('UTC');
        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Debug,
            new LogClock($config),
            'run',
            27650,
            new ConsoleSink(RunOptionsFactory::with([]), false),
            [$this->file],
            eventSink: $this->buffer,
        );
        $this->handler = new ResultHandler($logger);
    }

    protected function tearDown(): void
    {
        $this->db?->close();
        $this->db = null;
    }

    public function testOneCauseChainIsOneEventsRowAndEveryLayerKeepsItsLogLine(): void
    {
        $this->logTheBrokenStreamChain();

        self::assertCount(8, $this->file->records, 'each of the four layers keeps its line and its continuation line');
        $entries = $this->buffer->drain();
        self::assertCount(1, $entries);
        self::assertSame('error', $entries[0]->level);
        self::assertSame('App\Tasks\Batch\Processors\AbstractBatchProcessor::processBatch', $entries[0]->origin);
        self::assertStringStartsWith('Could not remux the file.', $entries[0]->message);
        self::assertStringContainsString('moov atom not found', $entries[0]->message);
        self::assertSame(1, $entries[0]->repeatCount);
    }

    /**
     * A command-line run lands the first fault at once, so a worker killed a moment later keeps
     * it, and the outer lines that follow within the second turn that stored row into theirs.
     */
    public function testTheChainTurnsTheRowItsFirstFaultAlreadyStoredIntoItsOwn(): void
    {
        $clock = new SettableMonotonicClock();
        $flusher = $this->flusher($clock);
        $this->buffer->onFault($flusher->flushFault(...));

        $inner = Result::commandFailure('ffprobe failed with exit code 1: ' . self::PATH . ": Invalid data found when processing input\n[mov,mp4 @ 0x5b8a] moov atom not found");
        $inner->log($this->handler, 'App\MediaInfo\FfprobeClient::container');
        self::assertSame(1, $this->storedRows(), 'the first fault landed at once');
        $firstId = $this->db()->querySingle('SELECT id FROM runtime.events');

        $this->logOuterLayers($inner);
        $clock->advance(1.0);
        $flusher->flushPendingFault();

        self::assertSame(1, $this->storedRows());
        $row = $this->db()->querySingle('SELECT id, level, origin, message, repeat_count FROM runtime.events', true);
        self::assertIsArray($row);
        self::assertSame($firstId, $row['id'], 'the row keeps its id and its time');
        self::assertSame('error', $row['level']);
        self::assertSame('App\Tasks\Batch\Processors\AbstractBatchProcessor::processBatch', $row['origin']);
        self::assertIsString($row['message']);
        self::assertStringStartsWith('Could not remux the file.', $row['message']);
        self::assertSame(1, $row['repeat_count']);
    }

    /** A fault outside the chain keeps its row, between the chain's lines and after them. */
    public function testAFaultOutsideTheChainKeepsItsRow(): void
    {
        $flusher = $this->flusher(new SettableMonotonicClock());
        $inner = Result::commandFailure('ffprobe failed with exit code 1: ' . self::PATH);
        $inner->log($this->handler, 'App\MediaInfo\FfprobeClient::container');
        Result::databaseFailure('The library row could not be saved.')->log($this->handler, 'App\Library\Repo::save');
        $flusher->flush();
        $this->logOuterLayers($inner);
        Result::runtimeFailure('Mercure refused the update.')->log($this->handler, 'App\Realtime\Hub::publish');
        $flusher->flush();

        $messages = $this->db()->query('SELECT message FROM runtime.events ORDER BY id');
        self::assertNotFalse($messages);
        $rows = [];
        while (($row = $messages->fetchArray(SQLITE3_ASSOC)) !== false) {
            self::assertIsString($row['message']);
            $rows[] = $row['message'];
        }
        self::assertCount(3, $rows);
        self::assertStringStartsWith('Could not remux the file.', $rows[0]);
        self::assertSame('The library row could not be saved.', $rows[1]);
        self::assertSame('Mercure refused the update.', $rows[2]);
    }

    /**
     * A cause whose outer Result is logged below warning makes no row of its own to take the
     * cause's place, so the cause's row stays.
     */
    public function testACauseHandledQuietlyKeepsItsRow(): void
    {
        $inner = Result::commandFailure('ffprobe failed with exit code 1: ' . self::PATH);
        $inner->log($this->handler, 'App\MediaInfo\FfprobeClient::container');
        Result::success('The file is left as it was.', LogLevel::Info)->withCause($inner)->log($this->handler, 'App\Tasks\X::run');

        $entries = $this->buffer->drain();
        self::assertCount(1, $entries);
        self::assertStringStartsWith('ffprobe failed with exit code 1', $entries[0]->message);
    }

    /**
     * A cause stored as a repeat of an earlier row counts one occurrence fewer there, so the
     * earlier occurrence keeps its row, and the chain gets a row of its own.
     */
    public function testACauseThatRepeatedAnEarlierRowLeavesThatRowItsEarlierCount(): void
    {
        $flusher = $this->flusher(new SettableMonotonicClock());
        Result::commandFailure('ffprobe failed with exit code 1: ' . self::PATH)->log($this->handler, 'App\MediaInfo\FfprobeClient::container');
        $flusher->flush();
        $inner = Result::commandFailure('ffprobe failed with exit code 1: ' . self::PATH);
        $inner->log($this->handler, 'App\MediaInfo\FfprobeClient::container');
        $flusher->flush();
        self::assertSame(2, $this->db()->querySingle('SELECT repeat_count FROM runtime.events'));

        $this->logOuterLayers($inner);
        $flusher->flush();

        self::assertSame(2, $this->storedRows());
        self::assertSame(1, $this->db()->querySingle("SELECT repeat_count FROM runtime.events WHERE message LIKE 'ffprobe%'"));
        self::assertSame(1, $this->db()->querySingle("SELECT COUNT(*) FROM runtime.events WHERE message LIKE 'Could not remux the file.%'"));
    }

    /** The same chain logged twice is one row counted twice, as the same line logged twice is. */
    public function testTheSameChainTwiceIsOneRowCountedTwice(): void
    {
        $this->logTheBrokenStreamChain();
        $this->logTheBrokenStreamChain();

        $entries = $this->buffer->drain();
        self::assertCount(1, $entries, 'the second chain repeats the first');
        self::assertSame(2, $entries[0]->repeatCount);
    }

    /**
     * One cause carried by two faults, as a failure kept and handed to the run of each file is,
     * makes two chains, so each fault keeps its row: the second fault takes the place of nothing
     * the first one made, whether the first one's row waits in the buffer or was stored.
     */
    public function testTwoFaultsThatCarryOneCauseKeepARowEach(): void
    {
        foreach ([false, true] as $flushBetween) {
            $this->setUp();
            $flusher = $this->flusher(new SettableMonotonicClock());
            $shared = Result::commandFailure('ffprobe is not installed, so no stream can be read.');
            $shared->log($this->handler, 'App\MediaInfo\FfprobeClient::container');
            Result::runtimeFailure('Could not remux A.mp4')->withCause($shared)->log($this->handler, 'App\Tasks\Batch\Processors\AbstractBatchProcessor::processBatch');
            if ($flushBetween) {
                $flusher->flush();
            }
            Result::runtimeFailure('Could not remux B.mp4')->withCause($shared)->log($this->handler, 'App\Tasks\Batch\Processors\AbstractBatchProcessor::processBatch');
            $flusher->flush();

            $messages = $this->db()->query('SELECT message FROM runtime.events ORDER BY id');
            self::assertNotFalse($messages);
            $rows = [];
            while (($row = $messages->fetchArray(SQLITE3_ASSOC)) !== false) {
                self::assertIsString($row['message']);
                $rows[] = strtok($row['message'], '.');
            }
            self::assertSame(['Could not remux A', 'Could not remux B'], $rows, $flushBetween ? 'the first fault was stored' : 'both faults waited in the buffer');
            $this->tearDown();
        }
    }

    /** The four layers of Fix IsStreamable on a file with no readable index, as guest 1210 logged them. */
    private function logTheBrokenStreamChain(): void
    {
        $inner = Result::commandFailure('ffprobe failed with exit code 1: ' . self::PATH . ": Invalid data found when processing input\n[mov,mp4 @ 0x5b8a] moov atom not found");
        $inner->log($this->handler, 'App\MediaInfo\FfprobeClient::container');
        $this->logOuterLayers($inner);
    }

    /** @param Result<mixed> $inner */
    private function logOuterLayers(Result $inner): void
    {
        $chapters = Result::commandFailure('ffprobe could not verify the stream data of ' . self::PATH . ': ' . $inner->getMessage())->withCause($inner);
        $chapters->log($this->handler, 'App\MediaProcessing\Mp4ChapterStreams::exclusions');
        $remux = Result::commandFailure('Remuxing failed: ' . $chapters->getMessage())->withCause($chapters);
        $remux->log($this->handler, 'App\Tasks\User\FixIsStreamable::processItem');
        Result::runtimeFailure('Could not remux the file')->withCause($remux)->log($this->handler, 'App\Tasks\Batch\Processors\AbstractBatchProcessor::processBatch');
    }

    private function storedRows(): int
    {
        $count = $this->db()->querySingle('SELECT COUNT(*) FROM runtime.events');
        self::assertIsInt($count);

        return $count;
    }

    private function db(): SqliteConnection
    {
        self::assertNotNull($this->db);

        return $this->db;
    }

    private function flusher(SettableMonotonicClock $clock): EventFlusher
    {
        $dir = $this->createTemporaryDirectory('cause-chain-events');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $this->db = $main->getDb();
        self::assertSucceeded((new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir))->ensureAttached($this->db));
        $announcer = self::createStub(FlushedEventsAnnouncer::class);
        $announcer->method('announceFlushed')->willReturn(Result::success('published.', LogLevel::Debug));

        return new EventFlusher(
            $this->buffer,
            new EventRepository($main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class)),
            $announcer,
            self::createStub(OutboxFlush::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            $clock,
        );
    }
}
