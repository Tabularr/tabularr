<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Models;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** A reader never reads SQLite's own text, and reads every other failure as it is. */
final class ReaderMessageTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function databaseMessages(): iterable
    {
        yield 'a wrong statement' => ['prepare failed (1): near "SELCT": syntax error', ReaderMessage::DATABASE_ERROR];
        yield 'a constraint' => ['Failed saving setting key=x: UNIQUE constraint failed: settings.key', ReaderMessage::DATABASE_ERROR];
        yield 'a lock' => ['execute failed (5): database is locked', ReaderMessage::DATABASE_BUSY];
        yield 'a locked table' => ['execute failed (6): database table is locked', ReaderMessage::DATABASE_BUSY];
        yield 'a read-mark that could not be taken' => ['events count: execute failed (15): locking protocol', ReaderMessage::DATABASE_BUSY];
        yield 'a full disk' => ['executeWrite failed (13): database or disk is full', ReaderMessage::DATABASE_DISK_FULL];
        yield 'a read-only file' => ['Could not save: attempt to write a readonly database', ReaderMessage::DATABASE_READ_ONLY];
    }

    #[DataProvider('databaseMessages')]
    public function testADatabaseFailureReadsAsOneSentence(string $raw, string $read): void
    {
        self::assertSame($read, ReaderMessage::of(Result::databaseFailure($raw)));
    }

    public function testTheCauseOfADatabaseFailureNamesItsClass(): void
    {
        $result = Result::databaseFailure('The list was not read.')
            ->withCause(Result::databaseFailure('execute failed (5): database is locked'));

        self::assertSame(ReaderMessage::DATABASE_BUSY, ReaderMessage::of($result));
    }

    public function testAMessageWrittenForAReaderStays(): void
    {
        $result = Result::databaseFailure('The pinned tasks could not be saved.')->withFailureReason(MessageAudience::Reader);

        self::assertSame('The pinned tasks could not be saved.', ReaderMessage::of($result));
    }

    public function testEveryOtherFailureReadsAsItIs(): void
    {
        self::assertSame('Choose a group.', ReaderMessage::of(Result::invalidArgumentFailure('Choose a group.')));
        self::assertSame(
            'Database is read-only. Check permissions on x.db and its -wal/-shm files.',
            ReaderMessage::of(Result::databaseReadOnlyFailure('Database is read-only. Check permissions on x.db and its -wal/-shm files.')),
        );
    }

    /** The statement runner is where most raw text starts, so its own failure is read here. */
    public function testAFailedStatementReadsAsOneSentenceAndLogsItsReason(): void
    {
        $logger = new SpyLogger();
        $runner = new SqliteStatementRunner(new SqliteConnection(':memory:'), $logger);

        $failed = $runner->fetchAll('SELECT x FROM nowhere', [], 'test');

        self::assertSame(ReaderMessage::DATABASE_ERROR, ReaderMessage::of($failed));
        self::assertStringContainsString('no such table: nowhere', $failed->getMessage());
        self::assertStringContainsString('no such table: nowhere', implode("\n", $logger->messagesAt(LogLevel::Error)));
    }

    /** The log keeps what the reader does not see, once. */
    public function testAFailureMadeFromADatabaseFailureLogsItsReason(): void
    {
        $logger = new SpyLogger();
        $cause = Result::databaseFailure('execute failed (1): no such column: x');

        Result::runtimeFailure('The view could not be read: ' . ReaderMessage::of($cause))
            ->withCause($cause)
            ->log(new ResultHandler($logger));

        self::assertSame(
            ['The view could not be read: ' . ReaderMessage::DATABASE_ERROR . ' | cause: execute failed (1): no such column: x'],
            $logger->messagesAt(LogLevel::Error),
        );
    }

    /** A cause whose text the message already holds is not written a second time. */
    public function testACauseTheMessageHoldsIsLoggedOnce(): void
    {
        $logger = new SpyLogger();
        $cause = Result::fileSystemFailure('The folder is full.');

        Result::runtimeFailure('Nothing was written. ' . ReaderMessage::of($cause))
            ->withCause($cause)
            ->log(new ResultHandler($logger));

        self::assertSame(['Nothing was written. The folder is full.'], $logger->messagesAt(LogLevel::Error));
    }

    /**
     * A damage failure is told by its own text or a cause's, and nothing that is not a database
     * failure counts, whatever its words.
     */
    public function testDamageIsToldByTheFailureItselfOrACause(): void
    {
        self::assertTrue(ReaderMessage::isDamage(Result::databaseFailure('step failed (11): database disk image is malformed')));
        self::assertTrue(ReaderMessage::isDamage(Result::databaseFailure('The events could not be read.')
            ->withCause(Result::databaseFailure('file is not a database'))));
        self::assertFalse(ReaderMessage::isDamage(Result::databaseFailure('step failed (5): database is locked')));
        self::assertFalse(ReaderMessage::isDamage(Result::runtimeFailure('database disk image is malformed')));
    }

    /**
     * A full disk is told by the failure's own text or a cause's, in SQLite's words or the
     * system's, so a backup that ran out of space says so in Backup History.
     */
    public function testAFullDiskIsToldByTheFailureItselfOrACause(): void
    {
        self::assertTrue(ReaderMessage::isDiskFull(Result::databaseFailure('step failed (13): database or disk is full')));
        self::assertTrue(ReaderMessage::isDiskFull(Result::fileSystemFailure('The backup could not be moved.')
            ->withCause(Result::fileSystemFailure('write failed: No space left on device'))));
        self::assertFalse(ReaderMessage::isDiskFull(Result::databaseFailure('step failed (5): database is locked')));
        self::assertFalse(ReaderMessage::isDiskFull(Result::fileSystemFailure('The diskful folder is missing.')));
    }
}
