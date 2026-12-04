<?php

declare(strict_types=1);

namespace Tests\Unit\Library\History;

use App\Library\Files\DeleteReason;
use App\Library\History\FileRemoval;
use PHPUnit\Framework\TestCase;

/** Pins how a history row's removal columns become a removal. */
final class FileRemovalTest extends TestCase
{
    public function testARowWithNoRemovalTimeHasNoRemoval(): void
    {
        self::assertNull(FileRemoval::fromRow(['removed_at' => null, 'removed_reason' => null]));
    }

    public function testATrashCopyThatIsGoneReadsAsNotInTheTrash(): void
    {
        $removal = FileRemoval::fromRow([
            'removed_at' => '2026-10-02 08:00:00',
            'removed_reason' => DeleteReason::TRASHED,
            'removed_task_key' => 'abcd1234',
            'removed_in_trash' => 0,
        ]);

        self::assertNotNull($removal);
        self::assertFalse($removal->inTrash);
        self::assertSame('abcd1234', $removal->taskKey);
        self::assertFalse($removal->isLibraryRemoval());
    }

    public function testALibraryOrLibraryPathRemovalLeavesTheFilesOnDisk(): void
    {
        foreach ([DeleteReason::LIBRARY_DELETED, DeleteReason::LIBRARY_PATH_DELETED] as $reason) {
            $removal = FileRemoval::fromRow(['removed_at' => '2026-11-07 17:14:15', 'removed_reason' => $reason]);
            self::assertNotNull($removal);
            self::assertTrue($removal->isLibraryRemoval(), $reason);
            self::assertNull($removal->inTrash);
        }
    }
}
