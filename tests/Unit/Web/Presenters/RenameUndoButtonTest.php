<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\RenameUndoButton;
use PHPUnit\Framework\TestCase;

final class RenameUndoButtonTest extends TestCase
{
    public function testTheQuestionCountsTheFilesItRenamesBack(): void
    {
        self::assertSame('Rename 1 file back to its previous name?', RenameUndoButton::question(1));
        self::assertSame('Rename 1,200 files back to their previous names?', RenameUndoButton::question(1200));
    }

    /** The Undo of a run that moved files into folders names a move, because the files kept their names. */
    public function testTheUndoOfAMoveAsksToMoveTheFilesBack(): void
    {
        self::assertSame(['Undo Move', 'Undo Rename'], [RenameUndoButton::label(true), RenameUndoButton::label(false)]);
        self::assertSame('Move 1 file back to the folder it came from?', RenameUndoButton::question(1, true));
        self::assertSame('Move 1,200 files back to the folders they came from?', RenameUndoButton::question(1200, true));
    }
}
