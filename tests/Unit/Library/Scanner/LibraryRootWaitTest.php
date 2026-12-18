<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\SettingsRegistry;
use App\Core\Files\PathAnswerWait;
use App\Core\Models\LogLevel;
use App\Library\Scanner\LibraryRootWait;
use App\Library\Scanner\WalkSilenceCheck;
use App\Library\ValueObjects\ScanPhase;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\HeldPathAnswerProbe;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingScanProgressListener;

/**
 * A scan whose root does not answer says which folder it is waiting for, on the job and in
 * the log, goes on the moment the root answers, and goes on without it after the limit.
 */
final class LibraryRootWaitTest extends TestCase
{
    private const string SILENT = '/srv/library/media/Traps/Music';
    private const string SERIES = '/srv/library/media/Series/TV-MAIN-SD';

    /** A folder on a share of its own, which a guard marks apart from the local library. */
    private const string MARKED = '//nas-marked/media/Music';

    public function testRootsThatAnswerAtOnceSayNothing(): void
    {
        $probe = new HeldPathAnswerProbe();
        $logger = new SpyLogger();
        $listener = new RecordingScanProgressListener();

        (new LibraryRootWait(new PathAnswerWait($probe, $logger)))->await([self::SILENT, self::SERIES], $listener);

        self::assertSame([['paths' => [self::SILENT, self::SERIES], 'patience' => SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS]], $probe->asked);
        self::assertSame([], $listener->events);
        self::assertSame([], $logger->entries);
    }

    public function testASilentRootBecomesTheJobsMessageAndOneNotice(): void
    {
        $logger = new SpyLogger();
        $listener = new RecordingScanProgressListener();

        (new LibraryRootWait(new PathAnswerWait(new HeldPathAnswerProbe([self::SILENT => 2]), $logger)))->await([self::SILENT], $listener);

        self::assertSame(
            [
                [ScanPhase::reconcile(), 1, 'Waiting for ' . self::SILENT . ' to answer, silent for 3 seconds.', null],
                [ScanPhase::reconcile(), 1, 'Waiting for ' . self::SILENT . ' to answer, silent for 6 seconds.', null],
            ],
            $listener->events,
        );
        $notices = array_values(array_filter($logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Notice));
        self::assertCount(1, $notices, 'one notice per silent folder, however long it waits');
        self::assertSame(
            'Waiting for ' . self::SILENT . ' to answer. It has been silent for 3 seconds, and the scan goes on when it answers.',
            $notices[0]['message'],
        );
        foreach ($logger->entries as $entry) {
            self::assertNotContains($entry['level'], [LogLevel::Warning, LogLevel::Error], 'a wait is not an Events row');
        }
    }

    /**
     * A root on a share the guard has already marked as not answering is refused at once, as the
     * folder pickers refuse it, and is never asked, so the scan does not wait its 2 minutes
     * again, as scan 47 on guest 1088 did on 2026-12-08. The job says so, and the folder is
     * recorded for the scan the share is owed once it answers.
     */
    public function testARootOnAMarkedShareIsRefusedAtOnceAndOwedAScan(): void
    {
        $probe = new HeldPathAnswerProbe([self::MARKED => 600]);
        $listener = new RecordingScanProgressListener();
        $guard = \Tests\Support\Files\ProbeGuardFactory::skipping(self::MARKED);
        $refused = new \App\Library\Scanner\RefusedShareScans(sys_get_temp_dir() . '/tabularr-root-wait-' . bin2hex(random_bytes(4)));

        $wait = (new LibraryRootWait(new PathAnswerWait($probe, new SpyLogger()), rootGuard: $guard, refused: $refused))
            ->awaitRoots([self::MARKED, self::SERIES], $listener);

        self::assertSame([self::MARKED], $wait['givenUp']);
        self::assertSame([self::MARKED], $wait['marked']);
        self::assertSame([['paths' => [self::SERIES], 'patience' => SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS]], $probe->asked);
        self::assertSame(
            [[ScanPhase::reconcile(), 1, self::MARKED . ' did not answer when Tabularr last asked, so the scan goes on without it and scans it once it answers.', null]],
            $listener->events,
        );
        self::assertSame([$guard->rootOf(self::MARKED) => [self::MARKED]], $refused->all());
    }

    /** A root that answers within the limit holds the scan until it does, and nothing is given up. */
    public function testARootThatAnswersWithinTheLimitIsWaitedFor(): void
    {
        $probe = new HeldPathAnswerProbe([self::SILENT => 30]);

        $givenUp = (new LibraryRootWait(new PathAnswerWait($probe, new SpyLogger())))
            ->await([self::SILENT, self::SERIES], new RecordingScanProgressListener());

        self::assertSame([], $givenUp);
        self::assertSame([self::SILENT, self::SERIES], $probe->answered);
    }

    /**
     * A root silent for the limit is given up on and returned, and the roots after it are
     * asked in a new probe, so one silent share holds the scan for the limit and no longer. A
     * Windows SMB client kept a scan waiting 15 min on a server that stopped answering.
     */
    public function testARootSilentForTheLimitIsGivenUpAndTheRestAreStillAsked(): void
    {
        $probe = new HeldPathAnswerProbe([self::SILENT => PHP_INT_MAX]);
        $listener = new RecordingScanProgressListener();
        $logger = new SpyLogger();

        $givenUp = (new LibraryRootWait(new PathAnswerWait($probe, $logger)))->await([self::SILENT, self::SERIES], $listener);

        self::assertSame([self::SILENT], $givenUp);
        $limitSilences = (int) (SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS / SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS);
        self::assertCount($limitSilences, $probe->silences);
        self::assertSame([self::SERIES], $probe->asked[1]['paths']);
        self::assertSame([self::SERIES], $probe->answered);
        self::assertSame('Waiting for ' . self::SILENT . ' to answer, silent for 2 minutes.', $listener->lastMessage());
        $notices = array_column(array_filter($logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Notice), 'message');
        self::assertContains(self::SILENT . ' has not answered for 2 minutes, so the scan goes on without it.', $notices);
    }

    /**
     * The limit is one budget for the whole wait. A second root on the server that went silent
     * gets one patience once the first has spent it, so a NAS holding three roots costs the
     * scan the limit once. Measured on Windows on 2026-11-11, the per-root limit held a scan
     * for 2 min per share of one silent server.
     */
    public function testASecondSilentRootAfterTheLimitIsGivenUpAfterOnePatience(): void
    {
        $second = '/srv/library/media/Traps/Films';
        $probe = new HeldPathAnswerProbe([self::SILENT => PHP_INT_MAX, $second => PHP_INT_MAX]);
        $logger = new SpyLogger();

        $givenUp = (new LibraryRootWait(new PathAnswerWait($probe, $logger)))
            ->await([self::SILENT, $second, self::SERIES], new RecordingScanProgressListener());

        self::assertSame([self::SILENT, $second], $givenUp);
        $secondSilences = array_values(array_filter($probe->silences, static fn(array $silence): bool => $silence[0] === $second));
        self::assertSame([[$second, SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS]], $secondSilences);
        self::assertSame([self::SERIES], $probe->answered);
        $notices = array_column(array_filter($logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Notice), 'message');
        self::assertContains($second . ' has not answered for 3 seconds, so the scan goes on without it.', $notices);
    }

    /**
     * A root that answers its stat and its open can still sit on a silent server, because a Linux
     * SMB client answers both from its cache, so the roots that answered are asked about their
     * server too, within the same limit. A lab scan otherwise waited 4 minutes in the walk's first
     * call before it could ask anything.
     */
    public function testARootOnASilentServerIsGivenUpWithinTheOneLimit(): void
    {
        $logger = new SpyLogger();
        $server = new HeldPathAnswerProbe([self::SILENT => PHP_INT_MAX]);
        $wait = new LibraryRootWait(
            new PathAnswerWait(new HeldPathAnswerProbe([self::SERIES => 10]), $logger),
            serverCheck: new WalkSilenceCheck(new PathAnswerWait($server, $logger)),
        );

        $result = $wait->awaitRoots([self::SILENT, self::SERIES], new RecordingScanProgressListener());

        self::assertSame([self::SILENT], $result['givenUp']);
        self::assertSame([self::SERIES => 30.0], $result['waits']);
        self::assertSame([self::SILENT, self::SERIES], $server->asked[0]['paths'], 'every root that answered is asked about its server');
        $silences = array_values(array_filter($server->silences, static fn(array $silence): bool => $silence[0] === self::SILENT));
        self::assertSame(SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS - 30.0, $silences[count($silences) - 1][1], 'the wait before counts against the limit');
        self::assertContains(self::SILENT . ' has not answered for 2 minutes, so the scan goes on without it.', $logger->messagesAt(LogLevel::Notice));
    }

    /** Servers that answer leave the wait as it was. */
    public function testRootsWhoseServersAnswerAreNotHeld(): void
    {
        $server = new HeldPathAnswerProbe();
        $wait = new LibraryRootWait(new PathAnswerWait(new HeldPathAnswerProbe(), new SpyLogger()), serverCheck: new WalkSilenceCheck(new PathAnswerWait($server, new SpyLogger())));

        $result = $wait->awaitRoots([self::SILENT, self::SERIES], new RecordingScanProgressListener());

        self::assertSame(['givenUp' => [], 'waits' => [], 'marked' => []], $result);
        self::assertSame([self::SILENT, self::SERIES], $server->answered);
    }

    /** Silence a root answered after still counts, so the wait stays within the limit in all. */
    public function testSilenceBeforeAnAnswerCountsAgainstTheLimit(): void
    {
        $probe = new HeldPathAnswerProbe([self::SERIES => 30, self::SILENT => PHP_INT_MAX]);

        $givenUp = (new LibraryRootWait(new PathAnswerWait($probe, new SpyLogger())))
            ->await([self::SERIES, self::SILENT], new RecordingScanProgressListener());

        self::assertSame([self::SILENT], $givenUp);
        $silentSilences = array_values(array_filter($probe->silences, static fn(array $silence): bool => $silence[0] === self::SILENT));
        self::assertNotSame([], $silentSilences);
        self::assertSame(SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS - 90.0, $silentSilences[count($silentSilences) - 1][1]);
    }

    /** A message that reads the same is not sent again, so a long wait writes the job once a minute. */
    public function testALongWaitUpdatesTheJobOncePerMinute(): void
    {
        $listener = new RecordingScanProgressListener();

        (new LibraryRootWait(new PathAnswerWait(new HeldPathAnswerProbe([self::SILENT => 60]), new SpyLogger()), 600.0))->await([self::SILENT], $listener);

        $messages = array_map(static fn(array $event): string => $event[2], $listener->events);
        self::assertSame($messages, array_values(array_unique($messages)));
        self::assertContains('Waiting for ' . self::SILENT . ' to answer, silent for 57 seconds.', $messages);
        self::assertContains('Waiting for ' . self::SILENT . ' to answer, silent for 1 minute.', $messages);
        self::assertContains('Waiting for ' . self::SILENT . ' to answer, silent for 3 minutes.', $messages);
        self::assertCount(19 + 3, $messages, '19 messages in seconds, then one per minute');
    }

    public function testEachSilentRootIsAnnouncedOnce(): void
    {
        $logger = new SpyLogger();

        (new LibraryRootWait(new PathAnswerWait(new HeldPathAnswerProbe([self::SILENT => 3, self::SERIES => 3]), $logger)))
            ->await([self::SILENT, self::SERIES], new RecordingScanProgressListener());

        $notices = array_values(array_filter($logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Notice));
        self::assertCount(2, $notices);
        self::assertIsString($notices[0]['message']);
        self::assertIsString($notices[1]['message']);
        self::assertStringContainsString(self::SILENT, $notices[0]['message']);
        self::assertStringContainsString(self::SERIES, $notices[1]['message']);
    }
}
