<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerFileRename;
use PHPUnit\Framework\TestCase;

/** Verifies rename and skip plans preserve file identity and source paths. */
final class MediaManagerFileRenameTest extends TestCase
{
    public function testRenameCarriesTheDestinationWithoutASkipReason(): void
    {
        $rename = MediaManagerFileRename::rename(7, '/titles/old.mkv', '/titles/new.mkv');
        self::assertSame(7, $rename->fileId);
        self::assertSame('/titles/old.mkv', $rename->oldPath);
        self::assertSame('/titles/new.mkv', $rename->newPath);
        self::assertNull($rename->skipReason);
    }

    public function testSkipKeepsTheSourceAsItsDestination(): void
    {
        $skip = MediaManagerFileRename::skip(7, '/titles/old.mkv', 'No safe suggestion.');
        self::assertSame(7, $skip->fileId);
        self::assertSame('/titles/old.mkv', $skip->oldPath);
        self::assertSame('/titles/old.mkv', $skip->newPath);
        self::assertSame('No safe suggestion.', $skip->skipReason);
        self::assertFalse($skip->leavesTitleFolder);
    }

    public function testASuggestionLeavingTheTitleFolderIsASkipThatSaysSo(): void
    {
        $skip = MediaManagerFileRename::leavesTitleFolder(7, '/titles/old.mkv', 'Outside the title folder.');
        self::assertSame('/titles/old.mkv', $skip->newPath);
        self::assertSame('Outside the title folder.', $skip->skipReason);
        self::assertTrue($skip->leavesTitleFolder);
        self::assertFalse(MediaManagerFileRename::rename(7, '/titles/old.mkv', '/titles/new.mkv')->leavesTitleFolder);
    }
}
