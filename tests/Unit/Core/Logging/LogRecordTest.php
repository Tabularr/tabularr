<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Core\Logging\LogRecord;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see LogRecord}. The immutable log event rendered by every sink.
 *
 * Pinned: levelName() uppercases the level's string value, toLine() is the per-script format
 * (no source tag), and toMainLogLine() inserts `[sourceTag:pid]` after the timestamp so the
 * shared app.log can attribute each line to a worker.
 */
final class LogRecordTest extends TestCase
{
    public function testJobIdentityIsSharedAcrossFileAndCaptureFormats(): void
    {
        $record = new LogRecord(LogLevel::Info, 'processing', 'time', 'worker', 42, jobId: 7, sequence: 3);
        self::assertSame('[INFO] time: [job=7 pid=42 seq=3] processing', $record->toLine());
        self::assertSame('[INFO] time [worker:42]: [job=7 pid=42 seq=3] processing', $record->toMainLogLine());
    }

    /** A web request's id follows any job identity, in both formats, and an empty id adds nothing. */
    public function testRequestIdentityNamesTheRequestInBothFormats(): void
    {
        $record = new LogRecord(LogLevel::Warning, 'refused', 'time', 'web', 42, requestId: '4e805312a3f18fad');
        self::assertSame('[WARNING] time: [req=4e805312a3f18fad] refused', $record->toLine());
        self::assertSame('[WARNING] time [web:42]: [req=4e805312a3f18fad] refused', $record->toMainLogLine());

        $both = new LogRecord(LogLevel::Info, 'step', 'time', 'web', 42, jobId: 7, sequence: 3, requestId: 'abc');
        self::assertSame('[INFO] time: [job=7 pid=42 seq=3] [req=abc] step', $both->toLine());

        self::assertSame('[INFO] time: step', (new LogRecord(LogLevel::Info, 'step', 'time', 'web', 42))->toLine());
    }
    private static function record(): LogRecord
    {
        return new LogRecord(
            level: LogLevel::Warning,
            message: 'disk almost full',
            timestamp: '2026-07-11 14:32:05.123 +02:00',
            sourceTag: 'task-worker',
            pid: 4242,
        );
    }

    public function testLevelNameUppercasesTheLevelValue(): void
    {
        self::assertSame('WARNING', self::record()->levelName());
        self::assertSame('INFO', (new LogRecord(LogLevel::Info, 'm', 't', 's', 1))->levelName());
    }

    public function testToLineIsBracketLevelTimestampMessage(): void
    {
        // Per-script line: no source tag, colon+space before the message.
        self::assertSame(
            '[WARNING] 2026-07-11 14:32:05.123 +02:00: disk almost full',
            self::record()->toLine(),
        );
    }

    public function testToMainLogLineInsertsSourceTagAndPid(): void
    {
        // app.log line: `[sourceTag:pid]` sits between the timestamp and the message.
        self::assertSame(
            '[WARNING] 2026-07-11 14:32:05.123 +02:00 [task-worker:4242]: disk almost full',
            self::record()->toMainLogLine(),
        );
    }

    public function testInfoRendersCategoryAndNeverOrigin(): void
    {
        $record = new LogRecord(
            LogLevel::Info,
            'Scan complete. scanned=4',
            '2026-08-25 23:58:17.926 -07:00',
            'index',
            830765,
            'LibraryScanSystemTask',
            'App\\Tasks\\System\\LibraryScanSystemTask::execute',
        );

        self::assertSame(
            '[INFO] 2026-08-25 23:58:17.926 -07:00 [index:830765]: [LibraryScanSystemTask] Scan complete. scanned=4',
            $record->toMainLogLine(),
        );
    }

    public function testDebugRendersCategoryAndOriginSuffix(): void
    {
        $record = new LogRecord(
            LogLevel::Debug,
            'updateProgress: executed (1 row(s) affected).',
            '2026-08-25 23:58:17.833 -07:00',
            'index',
            830765,
            'TaskJobLifecycleRepository',
            'App\\Web\\Repositories\\TaskProgressReporter::emit',
        );

        self::assertSame(
            '[DEBUG] 2026-08-25 23:58:17.833 -07:00 [index:830765]: [TaskJobLifecycleRepository] updateProgress: executed (1 row(s) affected). [TaskProgressReporter::emit]',
            $record->toMainLogLine(),
        );
    }

    public function testWarningDerivesCategoryFromOriginWhenCategoryIsNull(): void
    {
        $record = new LogRecord(
            LogLevel::Warning,
            'hub unreachable',
            't',
            's',
            1,
            null,
            'App\\Realtime\\Mercure\\MercurePublisher::publish',
        );

        self::assertSame(
            '[WARNING] t [s:1]: [MercurePublisher] hub unreachable [MercurePublisher::publish]',
            $record->toMainLogLine(),
        );
    }

    public function testNoticeNeverRendersOrigin(): void
    {
        $record = new LogRecord(
            LogLevel::Notice,
            'client sent a malformed request',
            't',
            's',
            1,
            'AuthGuard',
            'App\\Web\\Security\\AuthGuard::check',
        );

        self::assertSame(
            '[NOTICE] t [s:1]: [AuthGuard] client sent a malformed request',
            $record->toMainLogLine(),
        );
    }

    public function testUnmigratedLeadingBracketRendersVerbatim(): void
    {
        $record = new LogRecord(
            LogLevel::Info,
            '[PlexSyncService] plex_main done.',
            't',
            's',
            1,
        );

        self::assertSame(
            '[INFO] t [s:1]: [PlexSyncService] plex_main done.',
            $record->toMainLogLine(),
        );
    }
}
