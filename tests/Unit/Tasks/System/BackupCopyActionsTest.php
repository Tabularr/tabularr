<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Library\Files\TrashCopy;
use App\Library\Files\TrashCopyRole;
use App\Library\Restore\BackupCopyRestoreCheck;
use App\Library\Restore\BackupCopyRestorer;
use App\Tasks\Staging\StagedOutputReturner;
use App\Tasks\System\BackupCopyActionKind;
use App\Tasks\System\BackupCopyActions;
use PHPUnit\Framework\TestCase;

/**
 * The actions Settings, Trash draws for a backup copy come from its record alone, so the page
 * never asks the disk the full check asks.
 */
final class BackupCopyActionsTest extends TestCase
{
    public function testTheRecordDecidesEachActionWithoutTheFullChecks(): void
    {
        $restorer = $this->createMock(BackupCopyRestorer::class);
        $restorer->expects(self::never())->method('check');
        $restorer->method('checkRecord')->willReturnCallback(static fn(TrashCopy $copy): BackupCopyRestoreCheck => $copy->role === TrashCopyRole::REPLACED
            ? BackupCopyRestoreCheck::refused('This copy never had a place in the library, so it has nowhere to go back to.')
            : BackupCopyRestoreCheck::to((string) $copy->originalPath));
        $returner = $this->createMock(StagedOutputReturner::class);
        $returner->expects(self::never())->method('refusal');
        $actions = new BackupCopyActions($restorer, $returner);

        $rejected = $actions->fromRecord($this->copy(TrashCopyRole::REJECTED, null));
        $version = $actions->fromRecord($this->copy(TrashCopyRole::ORIGINAL, null));
        $subtitle = $actions->fromRecord($this->copy(TrashCopyRole::ORIGINAL_SUBTITLE, '/tv/Show/a.en.srt'));
        $replaced = $actions->fromRecord($this->copy(TrashCopyRole::REPLACED, null));

        self::assertSame([BackupCopyActionKind::ReturnToStaged, '/tv/Show/a.mkv', ''], [$rejected->kind, $rejected->path, $rejected->refusal]);
        self::assertSame([BackupCopyActionKind::RestoreVersion, '/tv/Show/a.mkv', ''], [$version->kind, $version->path, $version->refusal]);
        self::assertSame([BackupCopyActionKind::Restore, '/tv/Show/a.en.srt', ''], [$subtitle->kind, $subtitle->path, $subtitle->refusal]);
        self::assertSame(BackupCopyActionKind::Restore, $replaced->kind);
        self::assertTrue($replaced->isRefused());
        self::assertSame('/tv/Show/a.mkv', $replaced->path, 'A refused restore still names the file the copy came from.');
    }

    private function copy(string $role, ?string $originalPath): TrashCopy
    {
        return new TrashCopy(1, 5, '/tv/Show/a.mkv', '/tv', 9, 'task', $role, '/tv/.trash/a.trashed', $originalPath, null, null, null, '2026-11-01 10:00:00');
    }
}
