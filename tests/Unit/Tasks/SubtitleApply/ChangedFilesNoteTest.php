<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleApply;

use App\Core\Utils\NameMark;
use App\Tasks\SubtitleApply\ChangedFilesNote;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** The closing sentence names the files that changed after Edit Subtitles read them, and says to open them again. */
#[CoversClass(ChangedFilesNote::class)]
final class ChangedFilesNoteTest extends TestCase
{
    public function testARunWithNoChangedFileSaysNothing(): void
    {
        self::assertSame('', ChangedFilesNote::of([]));
    }

    public function testOneFileIsNamed(): void
    {
        self::assertSame(
            NameMark::fromStars('The file Pilot.en.srt changed after *Edit Subtitles* read it, so it was left as it is. Open it in *Edit Subtitles* again.'),
            ChangedFilesNote::of(['Pilot.en.srt']),
        );
    }

    /**
     * The reason the tasks declare is the one Edit Subtitles looks for, once the task's skip has
     * turned the names it writes between asterisks into marks.
     */
    public function testTheTasksDeclareTheSameReason(): void
    {
        foreach ([\App\Tasks\User\Subtitles\EditSubtitleFiles::class, \App\Tasks\User\Subtitles\CleanSubtitleFiles::class, \App\Tasks\User\Subtitles\FixSubtitleFiles::class] as $task) {
            $declared = (new \ReflectionClassConstant($task, 'PLAN_CHANGED'))->getValue();
            self::assertIsString($declared);
            self::assertSame(ChangedFilesNote::REASON, NameMark::fromStars($declared), $task);
        }
    }

    /** The row's reason the service looks for is the one the task fills. */
    public function testTheReasonOfARowIsTheOneTheTaskFills(): void
    {
        self::assertSame(
            \App\Tasks\Batch\Results\TaskSkip::of(ChangedFilesNote::REASON, file: 'Pilot.en.srt')->reason,
            ChangedFilesNote::reasonFor('Pilot.en.srt'),
        );
    }

    public function testManyFilesNameThreeAndCountTheRest(): void
    {
        self::assertSame(
            NameMark::fromStars('The files A.srt, B.srt, C.srt, and 2 more changed after *Edit Subtitles* read them, so they were left as they are. Open them in *Edit Subtitles* again.'),
            ChangedFilesNote::of(['A.srt', 'B.srt', 'C.srt', 'D.srt', 'E.srt']),
        );
    }
}
