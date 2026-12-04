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
}
