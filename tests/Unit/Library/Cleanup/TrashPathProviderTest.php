<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Model\MountMap;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\DirectoryWriteAccess;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\DirectoryMaker;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;
use App\Core\Utils\UniquePathBuilder;
use App\Library\Cleanup\TrashFailure;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Paths\TitlePathResolver;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\FixedDirectoryWriteAccess;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class TrashPathProviderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempRoot;
    private string $trashDir;
    private string $seriesDir;
    private string $musicDir;
    private ?\Tests\Support\RecordedTrashMoves $moves = null;

    protected function setUp(): void
    {
        $this->tempRoot = $this->createTemporaryDirectory('trashpathprovider') . '/trashpathprovider';
        $this->trashDir = $this->tempRoot . '/Trash';
        $this->seriesDir = $this->tempRoot . '/Series';
        $this->musicDir = $this->tempRoot . '/Music';

        mkdir($this->trashDir, 0777, true);
        mkdir($this->seriesDir, 0777, true);
        mkdir($this->musicDir, 0777, true);
    }

    /** A Music file keeps its artist and album below the process folder. */
    public function testAMusicFileKeepsItsArtistAndAlbum(): void
    {
        $realPath = $this->musicDir . '/808 State/Gorgeous (1998)/01 - Plan 9.mp3';
        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, 'audio');

        $result = $this->createTrashPathProvider('move_to_trash')->getTrashFile($realPath, TrashFolder::of('MoveToTrash'));

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertSame(
            str_replace('\\', '/', $this->trashDir . '/MoveToTrash/808 State/Gorgeous (1998)/01 - Plan 9.mp3.trashed'),
            str_replace('\\', '/', $result->getValue()),
        );
    }

    /** Two artists' albums of one name stay apart, so a restore and a reader can tell them apart. */
    public function testTwoAlbumsOfOneNameStayUnderTheirOwnArtists(): void
    {
        $provider = $this->createTrashPathProvider('move_to_trash');
        $paths = [];
        foreach (['Artist A', 'Artist B'] as $artist) {
            $realPath = $this->musicDir . '/' . $artist . '/Greatest Hits (2001)/01 - Intro.mp3';
            mkdir(dirname($realPath), 0777, true);
            file_put_contents($realPath, 'audio');
            $paths[] = str_replace('\\', '/', $provider->getTrashFile($realPath, TrashFolder::of('MoveToTrash'))->getValue());
        }

        $this->assertSame([
            str_replace('\\', '/', $this->trashDir . '/MoveToTrash/Artist A/Greatest Hits (2001)/01 - Intro.mp3.trashed'),
            str_replace('\\', '/', $this->trashDir . '/MoveToTrash/Artist B/Greatest Hits (2001)/01 - Intro.mp3.trashed'),
        ], $paths);
    }

    /** A disc folder below the album stays below it. */
    public function testAMusicFileInADiscFolderKeepsTheDiscFolder(): void
    {
        $realPath = $this->musicDir . '/Artist/Album (2000)/CD 2/01 - Track.flac';
        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, 'audio');

        $this->assertSame(
            'Artist/Album (2000)/CD 2/01 - Track.flac',
            $this->createTrashPathProvider('move_to_trash')->getTrashRelativePath($realPath),
        );
    }

    /** A loose track beside the albums is its own title and keeps its artist. */
    public function testALooseTrackAtTitleDepthKeepsItsArtist(): void
    {
        $realPath = $this->musicDir . '/Artist/Single.mp3';
        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, 'audio');

        $this->assertSame('Artist/Single.mp3', $this->createTrashPathProvider('move_to_trash')->getTrashRelativePath($realPath));
    }

    public function testGetTrashFileUsesProcessorFolderAndTitleRelativeStructureForSeries(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('move_to_trash');
        $realPath = $this->seriesDir . '/DOCUMENTARY-SD/Hoarders (2009) {tvdb-109621}/Season 15/Hoarders (2009) - S15E10 - Episode.mkv';

        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, 'video');

        $trashPathResult = $trashPathProvider->getTrashFile($realPath, TrashFolder::of('MoveToTrash'));

        $this->assertTrue($trashPathResult->isSuccess());
        $this->assertSame(
            str_replace('\\', '/', $this->trashDir . '/MoveToTrash/Hoarders (2009) {tvdb-109621}/Season 15/Hoarders (2009) - S15E10 - Episode.mkv.trashed'),
            str_replace('\\', '/', $trashPathResult->getValue()),
        );
    }

    /**
     * A backup copy of a file that STAYS live gets the same layout, with the variant
     * marker folded into the filename.
     *
     * This replaces seven hand-built `{trash_dir}/.ORIGINAL_<stamp>_<name>` paths that
     * heaped every subtitle and audio backup flat at the trash root, beside Sonarr's and
     * Radarr's own trash directories.
     */
    public function testGetTrashVariantFilePutsTheMarkerInTheNameAndKeepsTheTitleLayout(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        $realPath = $this->seriesDir . '/DOCUMENTARY-SD/Hoarders (2009) {tvdb-109621}/Season 15/Hoarders (2009) - S15E10 - Episode.en.srt';

        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, 'subs');

        $result = $trashPathProvider->getTrashVariantFile($realPath, $realPath, 'ORIGINAL', TrashFolder::of('MoveToTrash'));

        $this->assertTrue($result->isSuccess());
        $this->assertSame(
            str_replace('\\', '/', $this->trashDir . '/MoveToTrash/Hoarders (2009) {tvdb-109621}/Season 15/Hoarders (2009) - S15E10 - Episode.en.ORIGINAL.srt.trashed'),
            str_replace('\\', '/', $result->getValue()),
        );
    }

    /**
     * A run that stopped after it copied a subtitle's original into the trash and before it
     * changed the subtitle leaves that copy, and the next run takes it as its own rather than
     * make a second one. A copy whose time or bytes differ is never taken for it.
     */
    public function testAnIdenticalCopyAlreadyInTheTrashIsReusedAndNoOtherIs(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        $realPath = $this->seriesDir . '/DOCUMENTARY-SD/Hoarders (2009) {tvdb-109621}/Season 15/Hoarders (2009) - S15E10 - Episode.en.srt';
        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, "1\n00:00:01,000 --> 00:00:02,000\nsubs\n");
        touch($realPath, 1_700_000_000);
        $folder = TrashFolder::of('FixSubtitleFiles');

        $first = $trashPathProvider->getTrashVariantFileReusing($realPath, $realPath, 'ORIGINAL', $folder)->getValue();
        $this->assertFalse($first->alreadyThere);
        copy($realPath, $first->path);
        touch($first->path, 1_700_000_000);

        $again = $trashPathProvider->getTrashVariantFileReusing($realPath, $realPath, 'ORIGINAL', $folder)->getValue();
        $this->assertSame($first->path, $again->path);
        $this->assertTrue($again->alreadyThere);

        touch($realPath, 1_700_000_060);
        $newer = $trashPathProvider->getTrashVariantFileReusing($realPath, $realPath, 'ORIGINAL', $folder)->getValue();
        $this->assertFalse($newer->alreadyThere);
        $this->assertStringEndsWith('.ORIGINAL_1.srt.trashed', str_replace('\\', '/', $newer->path));

        file_put_contents($realPath, "1\n00:00:01,000 --> 00:00:02,000\nsubz\n");
        touch($realPath, 1_700_000_000);
        $otherBytes = $trashPathProvider->getTrashVariantFileReusing($realPath, $realPath, 'ORIGINAL', $folder)->getValue();
        $this->assertFalse($otherBytes->alreadyThere);
        $this->assertSame($newer->path, $otherBytes->path);
    }

    /**
     * Two subtitles of one show in two folders of a library, such as an SD and an HD copy made
     * with their times kept, share one name in the trash. The copy the first one left there is
     * never taken as the second one's, although it holds the same bytes with the same time,
     * because its record names the first file, and a restore of either one then finds its own.
     */
    public function testAnIdenticalCopyOfAnotherFileIsNeverReused(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        $folder = TrashFolder::of('FixSubtitleFiles');
        $copies = [];
        foreach (['DOCUMENTARY-SD', 'DOCUMENTARY-HD'] as $category) {
            $realPath = $this->seriesDir . '/' . $category . '/Hoarders (2009) {tvdb-109621}/Season 15/Hoarders (2009) - S15E10 - Episode.en.srt';
            mkdir(dirname($realPath), 0777, true);
            file_put_contents($realPath, "1\n00:00:01,000 --> 00:00:02,000\nsubs\n");
            touch($realPath, 1_700_000_000);
            $destination = $trashPathProvider->getTrashVariantFileReusing($realPath, $realPath, 'ORIGINAL', $folder)->getValue();
            $this->assertFalse($destination->alreadyThere, 'The copy of ' . $category . ' is a copy of its own.');
            copy($realPath, $destination->path);
            touch($destination->path, 1_700_000_000);
            $copies[] = $destination->path;
        }

        $this->assertNotSame($copies[0], $copies[1]);
    }

    /**
     * The three copies one SubCleaner run can produce must stay distinguishable in a file
     * manager. Uniquification alone would have made them `… (1).srt` and `… (2).srt`.
     */
    public function testEachVariantOfTheSameFileGetsItsOwnName(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        $realPath = $this->seriesDir . '/DOCUMENTARY-SD/Hoarders (2009) {tvdb-109621}/Season 15/Hoarders (2009) - S15E10 - Episode.en.srt';

        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, 'subs');

        $original = $trashPathProvider->getTrashVariantFile($realPath, $realPath, 'ORIGINAL', TrashFolder::of('MoveToTrash'))->getValue();
        $cleaned = $trashPathProvider->getTrashVariantFile($realPath, $realPath, 'CLEANED', TrashFolder::of('MoveToTrash'))->getValue();

        $this->assertStringEndsWith('.ORIGINAL.srt.trashed', str_replace('\\', '/', $original));
        $this->assertStringEndsWith('.CLEANED.srt.trashed', str_replace('\\', '/', $cleaned));
        $this->assertNotSame($original, $cleaned);
    }

    /**
     * THE case the two-argument version got wrong.
     *
     * Most callers back up a file that was EXTRACTED out of the container first, so the
     * path they hold is `{temp_dir}/.{basename}`. Not a library path at all. Deriving the
     * layout from that path finds no title, and the fallback is the whole absolute path,
     * so the backup landed under a mirrored copy of the temp tree inside the trash.
     *
     * The anchor is the media file the backup BELONGS to; the second path is merely where
     * the bytes are right now.
     */
    public function testAnExtractedTempFileIsFiledUnderItsMediaFilesTitle(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        $mediaPath = $this->seriesDir . '/DOCUMENTARY-SD/Hoarders (2009) {tvdb-109621}/Season 15/Hoarders (2009) - S15E10 - Episode.mkv';
        $extracted = $this->tempRoot . '/temp/.Hoarders (2009) - S15E10 - Episode.en.ass';

        mkdir(dirname($mediaPath), 0777, true);
        mkdir(dirname($extracted), 0777, true);
        file_put_contents($mediaPath, 'video');
        file_put_contents($extracted, 'subs');

        $result = $trashPathProvider->getTrashVariantFile($mediaPath, $extracted, 'ORIGINAL', TrashFolder::of('MoveToTrash'));

        $this->assertTrue($result->isSuccess());
        $this->assertSame(
            str_replace('\\', '/', $this->trashDir . '/MoveToTrash/Hoarders (2009) {tvdb-109621}/Season 15/Hoarders (2009) - S15E10 - Episode.en.ORIGINAL.ass.trashed'),
            str_replace('\\', '/', $result->getValue()),
        );
    }

    /**
     * The same bug, in the shape that FAILS rather than merely misfiles.
     *
     * A Windows temp path's first component is a drive letter, and `C:` is not a legal
     * NTFS directory name. So mirroring the absolute path did not just put the backup in
     * the wrong place, it made the destination directory impossible to create and the
     * copy silently produced nothing.
     */
    public function testAWindowsShapedTempPathProducesNoDriveLetterComponent(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        $mediaPath = $this->seriesDir . '/DOCUMENTARY-SD/Hoarders (2009) {tvdb-109621}/Season 15/Hoarders (2009) - S15E10 - Episode.mkv';

        mkdir(dirname($mediaPath), 0777, true);
        file_put_contents($mediaPath, 'video');

        $result = $trashPathProvider->getTrashVariantFile(
            $mediaPath,
            'C:/Users/Example/AppData/Local/Temp/.Hoarders (2009) - S15E10 - Episode.en.ass',
            'ORIGINAL',
            TrashFolder::of('MoveToTrash'),
        );

        $this->assertTrue($result->isSuccess());

        $relative = $trashPathProvider->toTrashRelative($result->getValue());
        $this->assertStringNotContainsString(':', $relative, 'No path component below the trash root may carry a drive letter.');
        $this->assertStringNotContainsString('Temp', $relative, 'The temp tree must not be mirrored into the trash.');
    }

    /**
     * A backup whose bytes ARE the library file (a sidecar rewrite) passes the same path
     * twice, and must keep the layout it has always had.
     */
    public function testASidecarBackupPassesTheSamePathTwiceAndIsUnchanged(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        $realPath = $this->seriesDir . '/DOCUMENTARY-SD/Hoarders (2009) {tvdb-109621}/Season 15/Hoarders (2009) - S15E10 - Episode.en.srt';

        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, 'subs');

        $result = $trashPathProvider->getTrashVariantFile($realPath, $realPath, 'ORIGINAL', TrashFolder::of('MoveToTrash'));

        $this->assertTrue($result->isSuccess());
        $this->assertSame(
            str_replace('\\', '/', $this->trashDir . '/MoveToTrash/Hoarders (2009) {tvdb-109621}/Season 15/Hoarders (2009) - S15E10 - Episode.en.ORIGINAL.srt.trashed'),
            str_replace('\\', '/', $result->getValue()),
        );
    }

    /**
     * The form a run recorded for a backup copy before `task_trash_copies` stored it absolute.
     *
     * A bare basename used to be recorded, which the restore resolver then hunted for
     * with a recursive search. That worked only while the old flat names carried a
     * timestamp; under per-title subfolders two titles can hold the same basename and the
     * search would return whichever it reached first.
     */
    public function testToTrashRelativeStripsTheConfiguredRoot(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');

        $this->assertSame(
            'MoveToTrash/Show (2020)/Show - S01E01.en.ORIGINAL.srt.trashed',
            $trashPathProvider->toTrashRelative(
                $this->trashDir . '/MoveToTrash/Show (2020)/Show - S01E01.en.ORIGINAL.srt.trashed',
            ),
        );
    }

    /**
     * A copy the run takes back is deleted by the entry toTrashRelative() gave it, with the empty
     * folders it leaves below the trash, and the trash root itself stays. A copy gone already counts
     * as taken back, and an entry that names a file outside every trash deletes nothing.
     */
    public function testACopyTakenBackIsDeletedWithTheFoldersItLeavesEmpty(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        $realPath = $this->seriesDir . '/Show (2020)/Season 01/Show - S01E01.mov';
        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, 'video');
        $copy = $trashPathProvider->getTrashVariantFile($realPath, $realPath, 'ORIGINAL', TrashFolder::of('CleanEmbeddedSubtitles'));
        self::assertTrue($copy->isSuccess(), $copy->getMessage());
        file_put_contents($copy->getValue(), 'track');
        $entry = $trashPathProvider->toTrashRelative($copy->getValue());

        self::assertTrue($trashPathProvider->takeBackCopy($entry));

        self::assertFileDoesNotExist($copy->getValue());
        self::assertDirectoryDoesNotExist($this->trashDir . '/CleanEmbeddedSubtitles');
        self::assertDirectoryExists($this->trashDir);
        self::assertTrue($trashPathProvider->takeBackCopy($entry), 'A copy gone already is taken back.');
        self::assertFalse($trashPathProvider->takeBackCopy($realPath), 'A file outside every trash is never deleted.');
        self::assertFileExists($realPath);
    }

    /**
     * A trash whose drive is away holds a copy nobody can see, which is not a copy that is gone, so
     * it is not taken back and its record stays for the day the drive is back.
     */
    public function testACopyInATrashThatDoesNotAnswerIsNotTakenBack(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        $entry = 'CleanEmbeddedSubtitles/Show (2020)/Show.ORIGINAL.srt.trashed';
        rename($this->trashDir, $this->trashDir . '-away');

        self::assertFalse($trashPathProvider->takeBackCopy($entry));

        rename($this->trashDir . '-away', $this->trashDir);
        self::assertTrue($trashPathProvider->takeBackCopy($entry), 'The trash answers and holds no such copy, as after a person deleted or restored it.');
    }

    /** An entry that climbs out of the trash, or names a link, deletes nothing, whatever it leads to. */
    public function testAnEntryThatLeavesTheTrashOrNamesALinkDeletesNothing(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        mkdir($this->trashDir . '/CleanEmbeddedSubtitles', 0777, true);
        $outside = dirname($this->trashDir) . '/kept-outside.srt';
        file_put_contents($outside, 'a library file');

        foreach (['CleanEmbeddedSubtitles/../../kept-outside.srt', $this->trashDir . '/../kept-outside.srt', $outside, 'kept-outside.srt', ''] as $entry) {
            self::assertFalse($trashPathProvider->takeBackCopy($entry), $entry);
        }
        $link = $this->trashDir . '/CleanEmbeddedSubtitles/link.srt.trashed';
        if (@symlink($outside, $link)) {
            self::assertFalse($trashPathProvider->takeBackCopy('CleanEmbeddedSubtitles/link.srt.trashed'));
            self::assertTrue(is_link($link), 'The link is a person\'s, so it stays too.');
            unlink($link);
        }

        self::assertFileExists($outside);
        unlink($outside);
    }

    /** A copy the disk will not delete is still in the trash, so it is not taken back. */
    public function testACopyTheDiskWillNotDeleteIsNotTakenBack(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        $folder = $this->trashDir . '/CleanEmbeddedSubtitles';
        mkdir($folder, 0777, true);
        $copy = $folder . '/Show.ORIGINAL.srt.trashed';
        file_put_contents($copy, 'track');
        $windows = PHP_OS_FAMILY === 'Windows';
        // Windows refuses to delete a read-only file, and Linux a file in a folder it cannot write.
        chmod($windows ? $copy : $folder, $windows ? 0444 : 0555);

        try {
            if (!$windows && is_writable($folder)) {
                self::markTestSkipped('The user running the tests may write any folder.');
            }
            self::assertFalse($trashPathProvider->takeBackCopy('CleanEmbeddedSubtitles/Show.ORIGINAL.srt.trashed'));
            self::assertFileExists($copy);
        } finally {
            chmod($windows ? $copy : $folder, 0777);
        }
    }

    /** Only the folders a copy leaves empty go, so a folder that holds another file stays with it. */
    public function testAFolderThatHoldsAnotherFileStaysWhenACopyIsTakenBack(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        $title = $this->trashDir . '/CleanEmbeddedSubtitles/Show (2020)';
        mkdir($title . '/Season 01', 0777, true);
        file_put_contents($title . '/Season 01/a.ORIGINAL.srt.trashed', 'track');
        file_put_contents($title . '/other.srt.trashed', 'another run\'s');

        self::assertNotNull($this->moves);
        $copy = $title . '/Season 01/a.ORIGINAL.srt.trashed';
        self::assertTrue($this->moves->owe($copy, '/tmp/a.srt', '/tv/Show (2020)/Season 01/a.mkv')->isSuccess());
        self::assertTrue($this->moves->owe($title . '/other.srt.trashed', '/tmp/b.srt', '/tv/Show (2020)/Season 01/b.mkv')->isSuccess());

        self::assertTrue($trashPathProvider->takeBackCopy('CleanEmbeddedSubtitles/Show (2020)/Season 01/a.ORIGINAL.srt.trashed'));

        self::assertDirectoryDoesNotExist($title . '/Season 01');
        self::assertSame([$title . '/other.srt.trashed'], array_keys($this->moves->owed), 'The record of the copy goes with it.');
        self::assertFileExists($title . '/other.srt.trashed');
    }

    /** A path outside the trash root is returned untouched rather than mangled. */
    public function testToTrashRelativeLeavesAForeignPathAlone(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        $foreign = $this->seriesDir . '/Show (2020)/Show - S01E01.en.srt';

        $this->assertSame($foreign, $trashPathProvider->toTrashRelative($foreign));
    }

    public function testBlankTrashUsesTheLibraryRoot(): void
    {
        $this->trashDir = '';
        $provider = $this->createTrashPathProvider('move_to_trash');
        $result = $provider->getTrashFile($this->placeFile('/TV/Show/a.mkv'), TrashFolder::of('MoveToTrash'));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($this->seriesDir . '/.trash/MoveToTrash/Show/a.mkv.trashed', $result->getValue());
    }

    /**
     * A file in no library, with no trash directory set, lands under its own name in its
     * folder's `.trash`. An absolute POSIX path once matched the empty title path's "/"
     * prefix, so it landed under a mirror of its whole absolute path instead.
     */
    public function testAFileInNoLibraryLandsUnderItsOwnNameInTheDefaultTrash(): void
    {
        $this->trashDir = '';
        $provider = $this->createTrashPathProvider('move_to_trash', processName: 'SplitMultiEpisode');
        $folder = $this->tempRoot . '/Loose';
        mkdir($folder);
        $file = $folder . '/Show S01E01-E02.mkv';
        file_put_contents($file, 'bytes');

        self::assertSame('Show S01E01-E02.mkv', $provider->getTrashRelativePath($file));
        $result = $provider->planTrashFile($file, TrashFolder::of('SplitMultiEpisode'));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($folder . '/.trash/SplitMultiEpisode/Show S01E01-E02.mkv.trashed', $result->getValue());
    }

    /**
     * An empty library folder is what an unmounted share leaves behind, so no `.trash` is
     * created in it, and the refusal says why. Nothing is created anywhere.
     */
    public function testAnEmptyLibraryFolderGainsNoTrashFolder(): void
    {
        $this->trashDir = '';
        $provider = $this->createTrashPathProvider('move_to_trash');

        $result = $provider->getTrashFile($this->seriesDir . '/TV/Show/a.mkv', TrashFolder::of('MoveToTrash'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('is empty, which is how an unmounted drive looks', $result->getMessage());
        self::assertSame([], array_values(array_diff((array) scandir($this->seriesDir), ['.', '..'])));
        self::assertSame('', $provider->unavailableReason($this->seriesDir . '/TV/Show/a.mkv'), 'asking creates and refuses nothing');
    }

    /**
     * A configured trash directory the boot probe could not write is the disabled state with
     * a different sentence, and it reaches every caller through the path they already handle.
     *
     * Both entry points are asserted, because a backup copy and a trashed file go to the same
     * directory and a gate on only one of them would let a task keep its "kept a copy" claim
     * while the copy went nowhere.
     */
    public function testAnUnwritableTrashDirectoryRefusesBothDestinations(): void
    {
        $provider = $this->createTrashPathProvider(
            'move_to_trash',
            FixedDirectoryWriteAccess::refusing([$this->trashDir => 'Permission denied']),
        );
        $realPath = $this->seriesDir . '/TV-MAIN-SD/Show/Season 01/Show - S01E01.en.srt';

        foreach ([
            $provider->getTrashFile($realPath, TrashFolder::of('MoveToTrash')),
            $provider->getTrashVariantFile($realPath, $realPath, 'ORIGINAL', TrashFolder::of('MoveToTrash')),
        ] as $result) {
            $this->assertTrue($result->isFailure());
            $this->assertStringContainsString('cannot be written', $result->getMessage());
            $this->assertStringContainsString('Permission denied', $result->getMessage());
            $this->assertStringContainsString(SettingsPath::Trash->value, $result->getMessage());
        }
    }

    /** A refusal the probe found no reason for still names the directory and the setting. */
    public function testAnUnwritableTrashDirectoryWithNoDetailStillSaysWhereToGo(): void
    {
        $provider = $this->createTrashPathProvider(
            'move_to_trash',
            FixedDirectoryWriteAccess::refusing([$this->trashDir => '']),
        );

        $result = $provider->getTrashFile($this->seriesDir . '/Show/Season 01/Show - S01E01.mkv', TrashFolder::of('MoveToTrash'));

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString($this->trashDir, $result->getMessage());
        $this->assertStringContainsString(SettingsPath::Trash->value, $result->getMessage());
    }

    public function testGetTrashFileAppendsNumericSuffixWhenTargetAlreadyExists(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('move_to_trash');
        $realPath = $this->seriesDir . '/TV-MAIN-SD/Show/Season 01/Show - S01E01.en.force.srt';
        $existingTrashPath = $this->trashDir . '/MoveToTrash/Show/Season 01/Show - S01E01.en.force.srt.trashed';

        mkdir(dirname($realPath), 0777, true);
        mkdir(dirname($existingTrashPath), 0777, true);
        file_put_contents($realPath, 'subtitle');
        file_put_contents($existingTrashPath, 'existing');

        $trashPathResult = $trashPathProvider->getTrashFile($realPath, TrashFolder::of('MoveToTrash'));

        $this->assertTrue($trashPathResult->isSuccess());
        $this->assertSame(
            str_replace('\\', '/', $this->trashDir . '/MoveToTrash/Show/Season 01/Show - S01E01.en.force_1.srt.trashed'),
            str_replace('\\', '/', $trashPathResult->getValue()),
        );
    }

    /**
     * A trash directory of nothing but spaces is not a configured one. The value comes
     * from a settings field a human types into, and untrimmed it passes the `=== ''` test
     * and starts building paths under a directory literally named "   ".
     */
    public function testWhitespaceTrashUsesTheLibraryRoot(): void
    {
        $this->trashDir = '   ';
        $provider = $this->createTrashPathProvider('sub_cleaner');
        $realPath = $this->placeFile('/TV/Show/a.srt');
        $result = $provider->getTrashVariantFile($realPath, $realPath, 'ORIGINAL', TrashFolder::of('MoveToTrash'));
        self::assertTrue($result->isSuccess());
        self::assertSame($this->seriesDir . '/.trash/MoveToTrash/Show/a.ORIGINAL.srt.trashed', $result->getValue());
    }

    /**
     * A trailing separator on the configured directory, which a path typed into a
     * settings field routinely carries. Must not produce a doubled one, on either the
     * plain path or the variant path.
     */
    public function testATrailingSeparatorOnTheConfiguredDirectoryIsNotDoubled(): void
    {
        $configured = $this->trashDir;
        $this->trashDir = $configured . '/';
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');

        $realPath = $this->seriesDir . '/TV-MAIN-SD/Show/Season 01/Show - S01E01.en.srt';
        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, 'subs');

        $this->assertSame(
            str_replace('\\', '/', $configured . '/MoveToTrash/Show/Season 01/Show - S01E01.en.srt.trashed'),
            str_replace('\\', '/', $trashPathProvider->getTrashFile($realPath, TrashFolder::of('MoveToTrash'))->getValue()),
        );
        $this->assertSame(
            str_replace('\\', '/', $configured . '/MoveToTrash/Show/Season 01/Show - S01E01.en.ORIGINAL.srt.trashed'),
            str_replace('\\', '/', $trashPathProvider->getTrashVariantFile($realPath, $realPath, 'ORIGINAL', TrashFolder::of('MoveToTrash'))->getValue()),
        );
    }

    /**
     * A move whose caller names no task is refused and builds nothing, because its file would
     * otherwise land at the top of the trash in a folder named after its title, beside the task
     * folders. Outside a batch run the run's own name is empty, which is how a web request or a
     * system task that passed no name of its own used to reach the top of the trash.
     */
    public function testAMoveThatNamesNoTaskIsRefusedAndBuildsNothing(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('tabularr', processName: '');

        $realPath = $this->seriesDir . '/TV-MAIN-SD/Show (2019)/Season 01/Show - S01E01.en.srt';
        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, 'subs');

        foreach ([TrashFolder::ofTheRun(), TrashFolder::of(''), TrashFolder::of('../Show'), TrashFolder::of('a/b')] as $folder) {
            self::assertTrue($trashPathProvider->getTrashFile($realPath, $folder)->isFailure(), $folder->name);
            self::assertTrue($trashPathProvider->planTrashFile($realPath, $folder)->isFailure(), $folder->name);
            self::assertTrue($trashPathProvider->getTrashVariantFile($realPath, $realPath, 'ORIGINAL', $folder)->isFailure(), $folder->name);
        }
        self::assertSame([], $this->moves->owed ?? [], 'A refused move is recorded as owed.');
        self::assertSame([], glob($this->trashDir . '/*') ?: [], 'A refused move built a folder in the trash.');
    }

    /** A named move outside a batch run lands under its task's folder, whatever the run is called. */
    public function testAMoveOutsideABatchRunLandsUnderTheFolderItNames(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('tabularr', processName: '');

        $realPath = $this->seriesDir . '/TV-MAIN-SD/Show (2019)/Season 01/Show - S01E01.en.srt';
        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, 'subs');
        $folder = TrashFolder::of(\App\Tasks\User\Manage\SplitMultiEpisodeFile::class);

        $this->assertSame(
            str_replace('\\', '/', $this->trashDir . '/SplitMultiEpisodeFile/Show (2019)/Season 01/Show - S01E01.en.srt.trashed'),
            str_replace('\\', '/', $trashPathProvider->getTrashFile($realPath, $folder)->getValue()),
        );
        $this->assertSame(
            str_replace('\\', '/', $this->trashDir . '/SplitMultiEpisodeFile/Show (2019)/Season 01/Show - S01E01.en.REJECTED.srt.trashed'),
            str_replace('\\', '/', $trashPathProvider->getTrashVariantFile($realPath, $realPath, 'REJECTED', $folder)->getValue()),
        );
    }

    /**
     * Every public method that builds a trash path takes a required {@see TrashFolder}, so a
     * caller cannot build one without naming its task. A new public method fails this test until
     * it either takes a folder or is listed here as one that builds no path.
     */
    public function testEveryMethodThatBuildsATrashPathRequiresATaskFolder(): void
    {
        $buildsNoPath = ['__construct', 'unavailableReason', 'decidingFolder', 'prepareFolder', 'forgetMove', 'toTrashRelative', 'getTrashRelativePath', 'takeBackCopy'];
        $classes = [TrashPathProvider::class => $buildsNoPath, \App\Library\Cleanup\TrashFileMover::class => ['__construct', 'refusalFor', 'refusalBeforeMove', 'moveToTrash', 'removeFolders', 'putBack']];
        foreach ($classes as $class => $allowed) {
            foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if (in_array($method->getName(), $allowed, true)) {
                    continue;
                }
                $required = array_filter(
                    $method->getParameters(),
                    static fn(\ReflectionParameter $p): bool => !$p->isOptional() && (string) $p->getType() === TrashFolder::class,
                );
                self::assertNotSame([], $required, $class . '::' . $method->getName() . ' builds a trash path without a required TrashFolder.');
            }
        }
    }

    /**
     * ...and the same for the relative form, whose root is trimmed AND rtrimmed before it
     * is compared: a configured "  {trash}/  " must still strip cleanly, or every ledger
     * row records an absolute path and restore cannot find the file.
     */
    public function testToTrashRelativeToleratesAPaddedConfiguredRoot(): void
    {
        $configured = $this->trashDir;
        $this->trashDir = '  ' . $configured . '/  ';
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');

        $this->assertSame(
            'MoveToTrash/Show (2020)/Show - S01E01.en.ORIGINAL.srt.trashed',
            $trashPathProvider->toTrashRelative($configured . '/MoveToTrash/Show (2020)/Show - S01E01.en.ORIGINAL.srt.trashed'),
        );
    }

    /**
     * A sibling directory whose name merely starts with the trash root's is not inside it.
     * Compared without the separator, `{trash}-old/x` records as `-old/x`. A relative path
     * that restore would resolve back inside the real trash root.
     */
    public function testToTrashRelativeRefusesASiblingThatMerelySharesThePrefix(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        $sibling = $this->trashDir . '-old/MoveToTrash/Show - S01E01.en.srt.trashed';

        $this->assertSame($sibling, $trashPathProvider->toTrashRelative($sibling));
    }

    /**
     * The destination's parent directory is created before the path is handed back. The
     * caller's next move is a `rename()` into it, which fails on a missing directory.
     */
    public function testTheDestinationsParentDirectoryIsCreated(): void
    {
        $realPath = $this->seriesDir . '/TV-MAIN-SD/Show/Season 01/Show - S01E01.en.srt';
        $expectedParent = $this->trashDir . '/MoveToTrash/Show/Season 01';

        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        $this->assertDirectoryDoesNotExist($expectedParent);

        $this->assertTrue($trashPathProvider->getTrashFile($realPath, TrashFolder::of('MoveToTrash'))->isSuccess());
        $this->assertDirectoryExists($expectedParent, 'the caller renames into this directory next');

        // The variant path builds its own destination and must do the same.
        $this->deleteDirectory($this->trashDir . '/MoveToTrash');
        $this->assertDirectoryDoesNotExist($expectedParent);

        $this->assertTrue($trashPathProvider->getTrashVariantFile($realPath, $realPath, 'ORIGINAL', TrashFolder::of('MoveToTrash'))->isSuccess());
        $this->assertDirectoryExists($expectedParent);
    }

    /** Each destination it hands out is recorded as owed before the caller moves a byte (S3). */
    public function testEveryDestinationIsRecordedBeforeTheMove(): void
    {
        $realPath = $this->seriesDir . '/TV-MAIN-SD/Show/Season 01/Show - S01E01.mkv';
        $sidecar = $this->seriesDir . '/TV-MAIN-SD/Show/Season 01/Show - S01E01.en.srt';
        $provider = $this->createTrashPathProvider('move_to_trash');

        $moved = $provider->getTrashFile($realPath, TrashFolder::of('MoveToTrash'), new \App\Library\Files\TrashRecordHint(mediaFileId: 4))->getValue();
        $backup = $provider->getTrashVariantFile($realPath, '/tmp/.extracted-1.srt', 'ORIGINAL', TrashFolder::of('MoveToTrash'))->getValue();
        $cleaned = $provider->getTrashVariantFile($sidecar, $sidecar, 'CLEANED', TrashFolder::of('MoveToTrash'))->getValue();

        self::assertNotNull($this->moves);
        $owed = $this->moves->owed;
        self::assertSame([$moved, $backup, $cleaned], array_keys($owed));
        self::assertSame([$realPath, $realPath, 4], [$owed[$moved]['source'], $owed[$moved]['anchor'], $owed[$moved]['hint']?->mediaFileId]);
        self::assertSame(['/tmp/.extracted-1.srt', $realPath, 'original_subtitle'], [$owed[$backup]['source'], $owed[$backup]['anchor'], $owed[$backup]['hint']?->role]);
        self::assertSame('cleaned_subtitle', $owed[$cleaned]['hint']?->role);

        $provider->forgetMove($moved);
        self::assertArrayNotHasKey($moved, $this->moves->owed);
    }

    /**
     * A copy kept in the trash asks the trash disk for its room before a folder is made for it or
     * the copy is recorded, so a disk without the room keeps no empty title folder, no library
     * `.trash` folder, and no record of a copy that never came, as Check Actual Subtitle Language's
     * refused copy of a flagged track kept an empty CheckSubtitleLanguages/Golf (2008) folder.
     */
    public function testACopyTheTrashHasNoRoomForMakesNoFolderAndNoRecord(): void
    {
        $realPath = $this->seriesDir . '/TV-MAIN-SD/Show/Season 01/Show - S01E01.en.srt';
        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, str_repeat('x', 4096));
        $copy = \App\Core\Files\OutputRoom::trashCopyOf($realPath);

        $configuredTrash = $this->trashDir;
        foreach ([[$configuredTrash, $configuredTrash . '/CheckSubtitleLanguages'], ['', $this->seriesDir . '/.trash']] as [$trash, $folder]) {
            $this->trashDir = $trash;
            $this->moves = null;
            $provider = $this->createTrashPathProvider('check_subtitle_languages', fileTransfer: \Tests\Support\FileTransferFactory::sameDeviceWithFreeSpace(100.0));
            foreach ([
                $provider->getTrashVariantFile($realPath, $realPath, 'ORIGINAL', TrashFolder::of('CheckSubtitleLanguages'), null, $copy),
                $provider->getTrashVariantFileReusing($realPath, $realPath, 'ORIGINAL', TrashFolder::of('CheckSubtitleLanguages'), null, $copy),
            ] as $refused) {
                self::assertTrue($refused->isFailure());
                self::assertStringContainsString('that Tabularr keeps in the trash needs, so it was not written.', $refused->getMessage());
            }
            self::assertDirectoryDoesNotExist($folder);
            self::assertNotNull($this->moves);
            self::assertSame([], $this->moves->owed);

            $roomy = $this->createTrashPathProvider('check_subtitle_languages', fileTransfer: \Tests\Support\FileTransferFactory::sameDeviceWithFreeSpace(1e9));
            self::assertTrue($roomy->getTrashVariantFile($realPath, $realPath, 'ORIGINAL', TrashFolder::of('CheckSubtitleLanguages'), null, $copy)->isSuccess());
            self::assertDirectoryExists($folder);
        }
    }

    /** A move whose record cannot be written is refused, and leaves no folder behind. */
    public function testAMoveThatCannotBeRecordedIsRefusedAndLeavesNoFolder(): void
    {
        $realPath = $this->seriesDir . '/TV-MAIN-SD/Show/Season 01/Show - S01E01.mkv';
        $this->moves = new \Tests\Support\RecordedTrashMoves();
        $this->moves->failWith = 'database is locked';

        $result = $this->createTrashPathProvider('move_to_trash')->getTrashFile($realPath, TrashFolder::of('MoveToTrash'));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not record the move to the trash before it, so the file stays where it is.', $result->getMessage());
        self::assertDirectoryDoesNotExist($this->trashDir . '/MoveToTrash/Show');
    }

    /**
     * A trash folder that cannot be created names itself and the refusal, and carries the reason
     * the installer keeps a task's output for.
     */
    public function testARefusedTrashFolderIsNamedWithItsReason(): void
    {
        $realPath = $this->seriesDir . '/TV-MAIN-SD/Show/Season 01/Show - S01E01.mkv';
        mkdir($this->trashDir . '/MoveToTrash', 0777, true);
        file_put_contents($this->trashDir . '/MoveToTrash/Show', 'a file where the title folder goes');

        $result = $this->createTrashPathProvider('move_to_trash')->getTrashFile($realPath, TrashFolder::of('MoveToTrash'));

        $this->assertTrue($result->isFailure());
        $this->assertSame(TrashFailure::FolderRefused, $result->getFailureReason());
        $this->assertSame(
            'Could not create the trash folder ' . $this->trashDir . '/MoveToTrash/Show/Season 01, because the system refused it.',
            str_replace('\\', '/', $result->getMessage()),
        );
    }

    /**
     * The marker is upper-cased and stripped to `A-Z0-9_`. It is a fixed vocabulary chosen
     * by the caller, and the trash directory is something a human reads: `.ORIGINAL.srt`
     * beside `.CLEANED.srt`, never `.original-v2.srt`.
     */
    public function testTheVariantMarkerIsUpperCasedAndStripped(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        $realPath = $this->seriesDir . '/TV-MAIN-SD/Show/Season 01/Show - S01E01.en.srt';

        $result = $trashPathProvider->getTrashVariantFile($realPath, $realPath, 'original-v2', TrashFolder::of('MoveToTrash'));

        $this->assertTrue($result->isSuccess());
        $this->assertStringEndsWith('.en.ORIGINALV2.srt.trashed', str_replace('\\', '/', $result->getValue()));

        // Nothing left after stripping is a refusal, not an empty marker. And the refusal
        // names the marker it was handed, which is the only clue the caller passed junk.
        $empty = $trashPathProvider->getTrashVariantFile($realPath, $realPath, '---', TrashFolder::of('MoveToTrash'));
        $this->assertTrue($empty->isFailure());
        $this->assertSame('A trash variant marker cannot be empty: ---', $empty->getMessage());
    }

    /**
     * The relative form, asserted directly. It decides the layout under the trash root for
     * every trashed file and every backup, and was only ever observed through the joined
     * path. Where a leading separator or a prefix that matched mid-segment is invisible.
     *
     * A path in no library falls back to its own absolute path with the leading separator
     * stripped, so the trash never gains a directory named after a drive letter or an
     * empty root segment.
     */
    public function testGetTrashRelativePathIsTitleRelativeInsideALibraryAndAbsoluteOutsideOne(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');

        $this->assertSame(
            'Show (2020)/Season 01/Show - S01E01.en.srt',
            $trashPathProvider->getTrashRelativePath($this->seriesDir . '/TV-MAIN-SD/Show (2020)/Season 01/Show - S01E01.en.srt'),
        );

        $outside = '/elsewhere/entirely/loose.srt';
        $this->assertSame('elsewhere/entirely/loose.srt', $trashPathProvider->getTrashRelativePath($outside));

        // A Windows drive keeps its letter as a folder name, because a colon is no part of a
        // name there, and a share keeps its server and share.
        $this->assertSame('D/Extracted/Movie.en.mka', $trashPathProvider->getTrashRelativePath('D:/Extracted/Movie.en.mka'));
        $this->assertSame('nas/media/Movie.en.mka', $trashPathProvider->getTrashRelativePath('//nas/media/Movie.en.mka'));
    }

    /**
     * @return Config&Stub
     */
    private function createConfigMock(string $scriptName): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($this->trashDir);
        $config->method('getScriptName')->willReturn($scriptName);
        // Empty map → resolveForMatch is a plain canonical normalize (test paths
        // are already Unix), and mapServerToClient is the identity.
        $config->method('getMountMap')->willReturn(new MountMap([]));

        return $config;
    }

    private function createMountMapResolver(Config $config): MountMapResolver
    {
        return new MountMapResolver($config, self::createStub(LoggerInterface::class));
    }

    /**
     * A work folder file keeps its layout below the work folder, as a library file does
     * below its library. A loose file there is its own title and lands under its own name
     * rather than under its absolute path, which on Windows begins with a drive letter no
     * trash directory can hold.
     */
    public function testAWorkFolderFileKeepsAFolderRelativeLayout(): void
    {
        $trashPathProvider = $this->createTrashPathProvider('sub_cleaner');
        $downloads = $this->tempRoot . '/Downloads';

        $this->assertSame(
            'Show.S01.1080p/Subs/Show.S01E01.en.srt',
            $trashPathProvider->getTrashRelativePath($downloads . '/Show.S01.1080p/Subs/Show.S01E01.en.srt'),
        );
        $this->assertSame('loose.en.srt', $trashPathProvider->getTrashRelativePath($downloads . '/loose.en.srt'));

        $variant = $trashPathProvider->getTrashVariantFile($downloads . '/loose.en.srt', $downloads . '/loose.en.srt', 'original', TrashFolder::of('MoveToTrash'));
        $this->assertTrue($variant->isSuccess(), $variant->getMessage());
        $this->assertSame(
            str_replace('\\', '/', $this->trashDir . '/MoveToTrash/loose.en.ORIGINAL.srt.trashed'),
            str_replace('\\', '/', $variant->getValue()),
        );
    }

    /** A library, and a work folder beside it at `Downloads`. */
    private function createLibraryRegistry(): LibraryRegistry
    {
        return FixedLibraryRegistry::of([
            new Library('media', 'Media', '', [
                new LibraryPath(str_replace('\\', '/', $this->seriesDir), 'series', 2, null, false),
                new LibraryPath(str_replace('\\', '/', $this->musicDir), 'music', 2, null, false),
            ]),
            new Library('downloads', 'Downloads', '', [
                new LibraryPath(str_replace('\\', '/', $this->tempRoot . '/Downloads'), 'unknown', 1, null, false),
            ], LibraryKind::WorkFolder),
        ]);
    }

    private function createTrashPathProvider(
        string                $scriptName,
        ?DirectoryWriteAccess $directoryWriteAccess = null,
        string                $processName = 'MoveToTrash',
        ?\App\Core\Files\FileTransfer $fileTransfer = null,
    ): TrashPathProvider {
        $runtimeContext = new RuntimeProcessContext();
        $runtimeContext->setMainProcessName($processName);

        $config = $this->createConfigMock($scriptName);
        $titlePathResolver = new TitlePathResolver($this->createLibraryRegistry(), $this->createMountMapResolver($config));

        return new TrashPathProvider(
            \Tests\Support\TrashLocationsFactory::forConfig($config, $this->createLibraryRegistry(), $directoryWriteAccess),
            $runtimeContext,
            $titlePathResolver,
            new \App\Library\Paths\MediaTypeClassifier($this->createLibraryRegistry()),
            new UniquePathBuilder(),
            $fileTransfer ?? \Tests\Support\FileTransferFactory::sameDeviceMakingFoldersWith($this->containedDirectoryMaker()),
            self::createStub(\App\Core\Process\CommandRunner::class),
            new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)),
            $this->moves ??= new \Tests\Support\RecordedTrashMoves(),
            HostPlatform::Linux,
        );
    }

    /** Refuses directory creation outside this test's fixture tree. */
    private function containedDirectoryMaker(): DirectoryMaker
    {
        return new DirectoryMaker(function (string $directory): bool {
            self::assertTrue(PathNormalizer::isDescendantOrSelf($directory, $this->tempRoot));

            return @mkdir($directory, 0777, true);
        });
    }

    private function deleteDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = scandir($path);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $current = $path . '/' . $item;
            if (is_dir($current)) {
                $this->deleteDirectory($current);
                continue;
            }

            @unlink($current);
        }

        @rmdir($path);
    }
    public function testOnlyNewDefaultFoldersOnWindowsAreHiddenAndFailureIsANotice(): void
    {
        $this->trashDir = '';
        $this->seriesDir .= "'100%! &";
        mkdir($this->seriesDir);
        $logger = new \Tests\Support\Logging\SpyLogger();
        $runner = $this->createMock(\App\Core\Process\CommandRunner::class);
        $runner->expects(self::once())->method('run')->willReturnCallback(function (\App\Core\Process\CommandLine $command): \App\Core\Models\Result {
            $argv = $command->argv();
            self::assertSame(['powershell.exe', '-NoProfile', '-NonInteractive', '-EncodedCommand'], array_slice($argv, 0, 4));
            $script = mb_convert_encoding((string) base64_decode($argv[4], true), 'UTF-8', 'UTF-16LE');
            self::assertSame('$path = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String(\''
                . base64_encode(str_replace('/', '\\', $this->seriesDir . '/.trash'))
                . '\')); & attrib +h $path; exit $LASTEXITCODE', $script);
            return \App\Core\Models\Result::commandFailure('Access denied');
        });
        $config = $this->createConfigMock('web');
        $provider = new TrashPathProvider(
            \Tests\Support\TrashLocationsFactory::forConfig($config, $this->createLibraryRegistry()),
            new RuntimeProcessContext(),
            new TitlePathResolver($this->createLibraryRegistry(), $this->createMountMapResolver($config)),
            new \App\Library\Paths\MediaTypeClassifier($this->createLibraryRegistry()),
            new UniquePathBuilder(),
            \Tests\Support\FileTransferFactory::sameDeviceMakingFoldersWith($this->containedDirectoryMaker()),
            $runner,
            new \App\Core\Utils\ResultHandler($logger),
            new \Tests\Support\RecordedTrashMoves(),
            HostPlatform::Windows,
        );
        foreach (['a.mkv', 'b.mkv'] as $name) {
            $result = $provider->getTrashFile($this->placeFile('/TV/Show/' . $name), TrashFolder::of('MoveToTrash'));
            self::assertTrue($result->isSuccess(), $result->getMessage());
        }
        self::assertNotEmpty($logger->messagesAt(\App\Core\Models\LogLevel::Notice));
        self::assertSame([], $logger->messagesAt(\App\Core\Models\LogLevel::Error));
    }

    public function testLinuxCreatesTheDefaultFolderWithoutAttrib(): void
    {
        $this->trashDir = '';
        $result = $this->createTrashPathProvider('web', processName: '')->getTrashFile($this->placeFile('/TV/Show/a.mkv'), TrashFolder::of('MoveToTrash'));
        self::assertTrue($result->isSuccess());
        self::assertSame($this->seriesDir . '/.trash/MoveToTrash/Show/a.mkv.trashed', $result->getValue());
    }

    /**
     * A Mac takes the POSIX side of the hiding branch, as it did when the branch read
     * `PHP_OS_FAMILY !== 'Windows'`, so it creates the default folder and runs no attrib.
     */
    public function testMacOsCreatesTheDefaultFolderWithoutAttrib(): void
    {
        $this->trashDir = '';
        $runner = $this->createMock(\App\Core\Process\CommandRunner::class);
        $runner->expects(self::never())->method('run');
        $config = $this->createConfigMock('web');
        $provider = new TrashPathProvider(
            \Tests\Support\TrashLocationsFactory::forConfig($config, $this->createLibraryRegistry()),
            new RuntimeProcessContext(),
            new TitlePathResolver($this->createLibraryRegistry(), $this->createMountMapResolver($config)),
            new \App\Library\Paths\MediaTypeClassifier($this->createLibraryRegistry()),
            new UniquePathBuilder(),
            \Tests\Support\FileTransferFactory::sameDeviceMakingFoldersWith($this->containedDirectoryMaker()),
            $runner,
            new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)),
            new \Tests\Support\RecordedTrashMoves(),
            HostPlatform::fromFamily('Darwin'),
        );

        $result = $provider->getTrashFile($this->placeFile('/TV/Show/a.mkv'), TrashFolder::of('MoveToTrash'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($this->seriesDir . '/.trash/MoveToTrash/Show/a.mkv.trashed', $result->getValue());
    }

    /** Writes a file under the library, which is what makes the library folder non-empty. */
    private function placeFile(string $relative): string
    {
        $path = $this->seriesDir . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'bytes');

        return $path;
    }
}
