<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Library\Identity\TitleFolderPresence;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A title folder counts as gone only while the folder that held it opens and lists an entry. */
final class TitleFolderPresenceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAFolderMissingFromAParentThatListsEntriesIsGone(): void
    {
        $library = $this->createTemporaryDirectory('title-folder-presence') . '/Series';
        mkdir($library . '/Other Show', 0777, true);

        self::assertTrue(TitleFolderPresence::isGoneFromAnsweringParent($library . '/Moved Show'));
        self::assertFalse(TitleFolderPresence::isGoneFromAnsweringParent($library . '/Other Show'));
    }

    /** An empty or missing parent reads like a share that dropped, so nothing counts as gone. */
    public function testAFolderUnderAnEmptyOrMissingParentIsNotGone(): void
    {
        $base = $this->createTemporaryDirectory('title-folder-presence');
        mkdir($base . '/Empty');

        self::assertFalse(TitleFolderPresence::isGoneFromAnsweringParent($base . '/Empty/Show'));
        self::assertFalse(TitleFolderPresence::isGoneFromAnsweringParent($base . '/Unmounted/Show'));
    }

    /** An album whose artist folder went with it is gone once the library folder answers. */
    public function testAMissingParentPassesTheQuestionUpOnlyWhenAskedTo(): void
    {
        $music = $this->createTemporaryDirectory('title-folder-presence') . '/Music';
        mkdir($music . '/Kept Artist/Kept Album', 0777, true);

        self::assertFalse(TitleFolderPresence::isGoneFromAnsweringParent($music . '/Moved Artist/Album'));
        self::assertTrue(TitleFolderPresence::isGoneFromAnsweringParent($music . '/Moved Artist/Album', 2));
        self::assertFalse(TitleFolderPresence::isGoneFromAnsweringParent($music . '/Kept Artist/Kept Album', 2));
        self::assertFalse(TitleFolderPresence::isGoneFromAnsweringParent(dirname($music) . '/Unmounted/Artist/Album', 2));
    }

    /** A loose file at title depth is its own title path, so a file there is not gone. */
    public function testALooseFileAtTheTitlePathIsNotGone(): void
    {
        $library = $this->createTemporaryDirectory('title-folder-presence');
        touch($library . '/Movie (2020).mkv');

        self::assertFalse(TitleFolderPresence::isGoneFromAnsweringParent($library . '/Movie (2020).mkv'));
    }
}
