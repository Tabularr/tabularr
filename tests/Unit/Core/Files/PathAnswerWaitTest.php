<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\PathAnswerWait;
use App\Core\Models\LogLevel;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\HeldPathAnswerProbe;
use Tests\Support\Logging\SpyLogger;

/**
 * The lines {@see PathAnswerWait} gives a run about a silent folder, asserted whole because
 * the wording is all a person gets.
 *
 * On a Mac a folder under `/Volumes`, Documents, Desktop or Downloads is silent while macOS's
 * privacy prompt for it waits on the Mac's screen, so its lines say where to answer it.
 */
final class PathAnswerWaitTest extends TestCase
{
    private const string PROMPT = "macOS may be asking on this Mac's screen whether Tabularr can read it. Choose Allow there."
        . ' A share that is not answering looks the same.';

    public function testAShareGivenUpOnAMacNamesThePromptBeforeScanningAgain(): void
    {
        self::assertSame(
            'It did not answer within the 2 minutes the scan waits for silent folders, so the scan went on without it'
            . ' and nothing indexed there was treated as deleted. ' . self::PROMPT . ' Scan again once it answers.',
            PathAnswerWait::givenUpReason('/Volumes/share1/Films', 120.0, HostPlatform::MacOs),
        );
    }

    /** No prompt guards a share on Linux or an unguarded folder on a Mac, so neither names one. */
    public function testAFolderNoPromptGuardsKeepsTheReasonAsItWas(): void
    {
        $expected = 'It did not answer within the 2 minutes the scan waits for silent folders, so the scan went on without it'
            . ' and nothing indexed there was treated as deleted. Scan again once it answers.';

        self::assertSame($expected, PathAnswerWait::givenUpReason('/Volumes/share1/Films', 120.0, HostPlatform::Linux));
        self::assertSame($expected, PathAnswerWait::givenUpReason('/Users/Shared/Films', 120.0, HostPlatform::MacOs));
    }

    public function testThePromptSuffixLeadsWithASpaceOnlyWhenAPromptMayHoldTheFolder(): void
    {
        self::assertSame(' ' . self::PROMPT, PathAnswerWait::promptSuffix('/Volumes/Media', HostPlatform::MacOs));
        self::assertSame('', PathAnswerWait::promptSuffix('/Volumes/Media', HostPlatform::Linux));
        self::assertSame('', PathAnswerWait::promptSuffix('/Users/Shared/Media', HostPlatform::MacOs));
    }

    /** The waiting line still leads with the folder, because the task list shows its start. */
    public function testTheWaitingLineLeadsWithTheFolder(): void
    {
        self::assertSame(
            'Waiting for /srv/media to answer, silent for 1 minute.',
            PathAnswerWait::waitingMessage('/srv/media', 75.0, HostPlatform::Linux),
        );
    }

    /**
     * A task's waiting line on a Mac names the prompt and still says a share that is down
     * looks the same, so a share that is truly down never reads as only a prompt.
     */
    public function testAMacWaitingLineNamesThePromptAndAShareThatIsDown(): void
    {
        self::assertSame(
            'Waiting for /Volumes/Media/TV to answer, silent for 40 seconds. ' . self::PROMPT,
            PathAnswerWait::waitingMessage('/Volumes/Media/TV', 40.0, HostPlatform::MacOs),
        );
    }

    /**
     * A wait reports how long it was silent, so a caller spreading one limit over several waits
     * charges each its silence. A path that answers within the patience costs nothing, and a
     * silence past the limit is given up at the limit.
     */
    public function testAWaitReportsHowLongItWasSilent(): void
    {
        $wait = new PathAnswerWait(new HeldPathAnswerProbe(['/srv/slow' => 2, '/srv/gone' => PHP_INT_MAX]), new SpyLogger());
        $quiet = static function (string $line): void {};

        self::assertSame(
            [
                ['givenUp' => [], 'silentSeconds' => 0.0, 'silences' => []],
                ['givenUp' => [], 'silentSeconds' => 6.0, 'silences' => ['/srv/slow' => 6.0]],
                ['givenUp' => ['/srv/gone'], 'silentSeconds' => 12.0, 'silences' => ['/srv/gone' => 12.0]],
            ],
            [
                $wait->silenceWithin(['/srv/fast'], 'test', $quiet, 'test', 120.0),
                $wait->silenceWithin(['/srv/slow'], 'test', $quiet, 'test', 120.0),
                $wait->silenceWithin(['/srv/gone'], 'test', $quiet, 'test', 12.0),
            ],
        );
    }

    /**
     * Silence met before the wait, such as a stat Windows held for 85 s, leaves the wait what
     * is left of the limit, and the lines give the whole silence. A path that answers ignores it.
     */
    public function testSilenceMetBeforeTheWaitCountsTowardItsLimit(): void
    {
        $logger = new SpyLogger();
        $wait = new PathAnswerWait(new HeldPathAnswerProbe(['/srv/gone' => PHP_INT_MAX]), $logger);
        $quiet = static function (string $line): void {};

        self::assertSame(
            [
                ['givenUp' => [], 'silentSeconds' => 0.0, 'silences' => []],
                ['givenUp' => ['/srv/gone'], 'silentSeconds' => 36.0, 'silences' => ['/srv/gone' => 36.0]],
                [
                    'Waiting for /srv/gone to answer. It has been silent for 1 minute 28 seconds, and the test goes on when it answers.',
                    '/srv/gone has not answered for 2 minutes, so the test goes on without it.',
                ],
            ],
            [
                $wait->silenceWithin(['/srv/fast'], 'test', $quiet, 'test', 120.0, 85.0),
                $wait->silenceWithin(['/srv/gone'], 'test', $quiet, 'test', 120.0, 85.0),
                $logger->messagesAt(LogLevel::Notice),
            ],
        );
    }
    /**
     * A probe whose child did not start asked nothing. Each kind of wait logs one notice for it,
     * blames no folder, and lets the run go on.
     */
    public function testAChildThatDidNotStartIsOneNoticeAndNoSilence(): void
    {
        $logger = new SpyLogger();
        $wait = new PathAnswerWait(new HeldPathAnswerProbe(started: false), $logger);
        $lines = [];
        $onMessage = static function (string $line) use (&$lines): void {
            $lines[] = $line;
        };

        $waited = $wait->await(['/srv/media'], 'scan', $onMessage, 'Test');
        $within = $wait->silenceWithin(['/srv/media'], 'scan', $onMessage, 'Test', 120.0);
        $first = $wait->firstSilent(['/srv/media'], 'media info pass', 'Test');

        self::assertFalse($waited);
        self::assertSame(['givenUp' => [], 'silentSeconds' => 0.0, 'silences' => []], $within);
        self::assertSame([], $first);
        self::assertSame([], $lines, 'A slow start puts no waiting line on the run.');
        self::assertSame([
            'The process that asks whether /srv/media answers did not start within 30 seconds, so the scan goes on without asking first.',
            'The process that asks whether /srv/media answers did not start within 30 seconds, so the scan goes on without asking first.',
            'The process that asks whether /srv/media answers did not start within 30 seconds, so the media info pass goes on without asking first.',
        ], $logger->messagesAt(LogLevel::Notice));
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
    }

    /**
     * The media info pass asks a child about hundreds of files at once, so the notice for a
     * child that did not start names the first few and counts the rest.
     */
    public function testAChildThatDidNotStartForManyPathsNamesTheFirstFew(): void
    {
        $logger = new SpyLogger();
        $wait = new PathAnswerWait(new HeldPathAnswerProbe(started: false), $logger);
        $paths = array_map(static fn(int $index): string => '/srv/media/film' . $index . '.mkv', range(1, 200));

        $first = $wait->firstSilent($paths, 'media info pass', 'Test');

        self::assertSame([], $first);
        self::assertSame([
            'The process that asks whether /srv/media/film1.mkv, /srv/media/film2.mkv, /srv/media/film3.mkv, and 197 more answer'
            . ' did not start within 30 seconds, so the media info pass goes on without asking first.',
        ], $logger->messagesAt(LogLevel::Notice));
    }
}
