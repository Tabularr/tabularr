<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Tasks\Batch\Models\MissingNeed;
use App\Tasks\Batch\Processors\RunStartNeeds;
use App\Tasks\Contracts\ToolFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\FileNeedsDouble;

/**
 * A run whose every file needs a tool or a model that cannot run here stops before its first file
 * with one sentence that names it and where to install it, and a run where one file can be worked
 * on goes on. Run #9915 opened 2,660 files to skip each one for the same missing English model.
 */
final class RunStartNeedsTest extends TestCase
{
    private const string STEP = 'Press Install beside Tesseract on Settings → Media Tools.';

    /** Every file needs the missing model, so the sentence names it first and then where to install it. */
    public function testEveryFileNeedingTheMissingModelStopsTheRunWithOneSentence(): void
    {
        $needs = RunStartNeeds::of([], self::processor(['/tv/a.mkv' => 'eng', '/tv/b.mkv' => 'eng']));

        self::assertSame(
            "Tesseract's English model is not installed, and every file of this run needs it, so the run stopped before its first file. " . self::STEP,
            $needs->stopSentence([['/tv/a.mkv'], ['/tv/b.mkv']]),
        );
    }

    /** One file that can be worked on keeps the run going, and the check asks no further page. */
    public function testOneFileThatCanBeWorkedOnKeepsTheRunGoing(): void
    {
        $processor = self::processor(['/tv/a.mkv' => 'eng']);
        $needs = RunStartNeeds::of([], $processor);

        self::assertNull($needs->stopSentence((static function (): \Generator {
            yield ['/tv/a.mkv', '/tv/b.mkv'];
            self::fail('The check asked a page after a file that can be worked on.');
        })()));
        self::assertSame(1, $processor->asked);
    }

    /** Nothing missing means nothing to check, so a run asks no file. */
    public function testARunWithNothingMissingAsksNoFile(): void
    {
        $processor = self::processor([], missing: false);
        $needs = RunStartNeeds::of([ToolFiles::MKV => []], $processor);

        self::assertFalse($needs->checksFiles());
        self::assertNull($needs->stopSentence([['/tv/a.mkv']]));
        self::assertSame(0, $processor->asked);
    }

    /** A declared tool of an MKV is judged by the file's extension, so a run of other files goes on. */
    public function testAToolAnMkvNeedsIsJudgedByTheExtension(): void
    {
        $mkvmerge = new MissingNeed('mkvmerge', 'mkvmerge is not installed, or not on this machine\'s PATH', 'Settings → Media Tools installs it, or says how to.');
        $needs = RunStartNeeds::of([ToolFiles::MKV => [$mkvmerge], ToolFiles::UNREAD => [$mkvmerge]], new \stdClass());

        self::assertSame(
            'mkvmerge is not installed, or not on this machine\'s PATH, and the file of this run needs it, so the run stopped before its first file. Settings → Media Tools installs it, or says how to.',
            $needs->stopSentence([['/movies/A.mkv']]),
        );
        self::assertNull($needs->stopSentence([['/movies/A.mkv', '/movies/B.mp4']]));
    }

    /**
     * Files that need different things name each cause with its step right after it, so a step
     * that says "it" follows the tool or the model it is about.
     */
    public function testFilesNeedingDifferentThingsNameEachCause(): void
    {
        $mkvmerge = new MissingNeed('mkvmerge', 'mkvmerge is not installed, or not on this machine\'s PATH', 'Settings → Media Tools installs it, or says how to.');
        $needs = RunStartNeeds::of([ToolFiles::MKV => [$mkvmerge]], self::processor(['/tv/a.mp4' => 'eng']));

        self::assertSame(
            'Every file of this run needs a tool or a model that cannot run here, so the run stopped before its first file. '
            . 'mkvmerge is not installed, or not on this machine\'s PATH. Settings → Media Tools installs it, or says how to. '
            . 'Tesseract\'s English model is not installed. ' . self::STEP,
            $needs->stopSentence([['/tv/a.mkv', '/tv/a.mp4']]),
        );
    }

    /** A run with no file has nothing to stop. */
    public function testARunWithNoFileDoesNotStop(): void
    {
        self::assertNull(RunStartNeeds::of([], self::processor([]))->stopSentence([[]]));
    }

    /** @param array<string, string> $waiting */
    private static function processor(array $waiting, bool $missing = true): FileNeedsDouble
    {
        return new FileNeedsDouble($waiting, $missing);
    }
}
