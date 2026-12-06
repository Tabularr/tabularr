<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\TaskMessageText;
use PHPUnit\Framework\TestCase;

/**
 * The machinery's name comes off the front of what a user reads, and only off the front.
 *
 * A Result message carries its component so the log is greppable, and that prefix rode
 * all the way to the task dashboard: a user who pressed *Scan Libraries* was shown
 * `[LibraryScanSystemTask] [LibraryScanner] Nothing to scan …`. The sentence after the
 * brackets was written for them; the brackets were not.
 */
final class TaskMessageTextTest extends TestCase
{
    public function testTheComponentPrefixIsRemoved(): void
    {
        self::assertSame(
            'Nothing to scan — none of these paths could be opened.',
            TaskMessageText::forDisplay('[LibraryScanner] Nothing to scan — none of these paths could be opened.'),
        );
    }

    /** A task wrapping the collaborator it delegated to is the ordinary case, not an edge one. */
    public function testStackedPrefixesAllComeOff(): void
    {
        self::assertSame(
            'Nothing to scan.',
            TaskMessageText::forDisplay('[LibraryScanSystemTask] [LibraryScanner] Nothing to scan.'),
        );
    }

    public function testALogLevelTagComesOffWithItsComponent(): void
    {
        self::assertSame(
            'Worker started.',
            TaskMessageText::forDisplay('[INFO] [TaskWorkerService] Worker started.'),
        );
    }

    /**
     * Only the front. A path is allowed to contain brackets, and a message that names
     * one. Which is most of the interesting ones. Must not be cut at it.
     */
    public function testBracketsInsideTheSentenceSurvive(): void
    {
        $message = '[LibraryScanner] Could not open /media/Anime [Season 1]/ep.mkv';

        self::assertSame('Could not open /media/Anime [Season 1]/ep.mkv', TaskMessageText::forDisplay($message));
    }

    /** A message that never had a prefix is returned as it was. */
    public function testAMessageWithNoPrefixIsUntouched(): void
    {
        $message = 'The task could not start: the machine ran out of memory.';

        self::assertSame($message, TaskMessageText::forDisplay($message));
    }

    /** A message that is itself a log line loses its level, timestamp and script name. */
    public function testALeadingLogLinePrefixComesOff(): void
    {
        self::assertSame(
            'Library path does not exist: /media/Videos.',
            TaskMessageText::forDisplay('[WARNING] 2026-10-16 19:40:50.059 +00:00 [task-worker]: Library path does not exist: /media/Videos.'),
        );
        self::assertSame(
            'Queue is empty.',
            TaskMessageText::forDisplay('[NOTICE] 2026-10-16 19:40:50 [task-worker]: Queue is empty.'),
        );
        self::assertSame(
            'Nothing to scan.',
            TaskMessageText::forDisplay('2026-10-16T19:40:50Z [LibraryScanner] Nothing to scan.'),
        );
    }

    /**
     * The live history's first shape: a worker's log line quoted after the sentence that
     * introduces it. The prefix in the middle comes off and the sentence stays.
     */
    public function testAQuotedWorkerLogLineLosesItsPrefix(): void
    {
        $stored = 'The task could not start. Its worker reported: [WARNING] 2026-10-17 06:00:12.045 +00:00 '
            . '[task-worker]: Library path does not exist: /srv/library/media/Videos. The folder does not '
            . 'exist. The deepest part of that path that does exist is /, so everything below that is …';

        self::assertSame(
            'The task could not start. Its worker reported: Library path does not exist: /srv/library/media/Videos. '
            . 'The folder does not exist. The deepest part of that path that does exist is /, so everything below that is …',
            TaskMessageText::forDisplay($stored),
        );
    }

    /** A boot error quoted in a message loses its `[BOOT-ERROR]` tag with the prefix. */
    public function testAQuotedBootErrorLosesItsTag(): void
    {
        self::assertSame(
            'The task could not start: its worker crashed while starting up. Details: Container build failed',
            TaskMessageText::forDisplay(
                'The task could not start: its worker crashed while starting up. Details: '
                . '[ERROR] 2026-10-17 06:00:12.051 +00:00 [task-worker]: [BOOT-ERROR] Container build failed',
            ),
        );
    }

    /** The live history's second shape names nothing a display rule could improve. */
    public function testAStoredStackFrameIsLeftAsItIs(): void
    {
        $stored = 'The task could not start. Its worker reported: #42 {main}';

        self::assertSame($stored, TaskMessageText::forDisplay($stored));
    }

    /** A date and time inside a sentence is content rather than a log prefix. */
    public function testATimestampInsideTheSentenceSurvives(): void
    {
        $message = 'The backup from 2026-10-16 19:40:50 [Daily] is incomplete.';

        self::assertSame($message, TaskMessageText::forDisplay($message));
    }

    public function testNothingIsSafeToPassIn(): void
    {
        self::assertSame('', TaskMessageText::forDisplay(null));
        self::assertSame('', TaskMessageText::forDisplay(''));
        self::assertSame('', TaskMessageText::forDisplay('[LibraryScanner] '));
    }

    public function testWhitespaceIsRemovedAroundAnUnprefixedMessage(): void
    {
        self::assertSame('Done.', TaskMessageText::forDisplay(" \nDone. \t"));
    }

    /** Run Info shows a direction override in a name as its escape, as the Events page does. */
    public function testADirectionOverrideInANameIsShownAsItsEscape(): void
    {
        self::assertSame('The folder "\u{202e}RTL" was kept.', TaskMessageText::forDisplay("The folder \"\u{202e}RTL\" was kept."));
    }
}
