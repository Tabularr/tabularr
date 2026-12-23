<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Core\Files\FileTransfer;
use App\Core\Files\LongNameMode;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarFolderListing;
use App\Library\Rename\SidecarMove;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\Library\OwedSidecarMovesFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins which files are a video's sidecars and how they follow the video's new name. */
final class SidecarFilesTest extends TestCase
{
    use \Tests\Support\Library\FinishesStoppedRenames;
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string, list<string>, list<string>}> */
    public static function folders(): iterable
    {
        yield 'each separator' => ['Movie.mkv', ['Movie.en.srt', 'Movie-poster.jpg', 'Movie_thumb.jpg', 'Movie fanart.jpg'], ['Movie.en.srt', 'Movie-poster.jpg', 'Movie_thumb.jpg', 'Movie fanart.jpg']];
        yield 'no separator' => ['Movie.mkv', ['Movies.nfo', 'Movie2.srt'], []];
        yield 'a separator alone' => ['Movie.mkv', ['Movie.', 'Movie-'], []];
        yield 'another video' => ['Movie.mkv', ['Movie 2.mkv', 'Movie.sample.mp4'], []];
        yield 'a longer stem of another video' => ['Movie.mkv', ['Movie 2.mkv', 'Movie 2.en.srt', 'Movie.en.srt'], ['Movie.en.srt']];
        yield 'the same stem as another video' => ['Movie.mkv', ['Movie.mp4', 'Movie.en.srt'], []];
        yield 'another case' => ['Movie.mkv', ['movie.en.srt'], []];
        yield 'a subtitle row' => ['Movie.en.srt', ['Movie.en.srt.bak'], []];
        yield 'the video itself' => ['Movie.mkv', ['Movie.mkv', 'Movie.nfo'], ['Movie.nfo']];
        // A disc image is an episode or movie file to the media managers, so it has sidecars of its
        // own and is never the sidecar of a video.
        yield 'a disc image' => ['Movie.iso', ['Movie.iso', 'Movie.en.srt', 'Movie.nfo'], ['Movie.en.srt', 'Movie.nfo']];
        yield 'a raw disc image' => ['Movie.img', ['Movie.en.srt'], ['Movie.en.srt']];
        yield 'a disc image of the same stem as the video' => ['Movie.mkv', ['Movie.iso', 'Movie.en.srt'], []];
        yield 'a disc image of a longer stem' => ['Movie.mkv', ['Movie 2.iso', 'Movie 2.en.srt', 'Movie.en.srt'], ['Movie.en.srt']];
    }

    /**
     * @param list<string> $folder
     * @param list<string> $expected
     */
    #[DataProvider('folders')]
    public function testASidecarIsTheStemASeparatorAndMoreText(string $video, array $folder, array $expected): void
    {
        self::assertSame($expected, SidecarFiles::sidecarNames($video, $folder));
    }

    /**
     * In a folder that ignores letter case, as on NTFS, a sidecar named like the video in other
     * letters is the video's, and a longer name of another video still keeps its own in any case,
     * while a folder that tells case apart keeps them apart. On lab guest 1488, 767 saw
     * "zodiac alone (2007).nfo" stay beside "ZODIAC ALONE (2007).MKV" when the video went to the trash.
     */
    public function testASidecarInOtherLettersIsTheVideosWhereTheFolderIgnoresCase(): void
    {
        $folder = ['zodiac alone (2007).nfo', 'Zodiac Alone (2007).en.SRT', 'zodiac alone (2007) 2.mkv', 'ZODIAC ALONE (2007) 2.nfo', 'ZODIAC ALONE (2007).MKV'];

        self::assertSame(['zodiac alone (2007).nfo', 'Zodiac Alone (2007).en.SRT'], SidecarFiles::sidecarNames('ZODIAC ALONE (2007).MKV', $folder, ignoreCase: true));
        self::assertSame(['ZODIAC ALONE (2007) 2.nfo'], SidecarFiles::sidecarNames('ZODIAC ALONE (2007).MKV', $folder), 'A folder that tells case apart compares bytes, where only the capitals match.');
        self::assertSame(['ZODIAC ALONE (2007) 2.nfo'], SidecarFiles::sidecarNames('zodiac alone (2007) 2.mkv', $folder, ignoreCase: true));
    }

    /** A sidecar in other letters takes the video's new name and keeps its own remainder. */
    public function testASidecarInOtherLettersTakesTheNewStem(): void
    {
        self::assertSame('Zodiac Alone (2007).en.srt', SidecarFiles::targetName('zodiac alone (2007).en.srt', 'ZODIAC ALONE (2007).MKV', 'Zodiac Alone (2007).mkv'));
        self::assertSame('Élite (2018).nfo', SidecarFiles::targetName('ÉLITE (2018).nfo', 'élite (2018).mkv', 'Élite (2018).mkv'));
    }

    /**
     * On a disk that ignores case a rename of the video takes a sidecar in other letters along, and
     * a run leaves it out as a file of its own. Read on the disk the tests run on, so it runs only
     * where that disk ignores case, as NTFS does.
     */
    public function testARenameTakesASidecarInOtherLettersOnADiskThatIgnoresCase(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-case');
        foreach (['ZODIAC ALONE (2007).MKV', 'zodiac alone (2007).nfo', 'zodiac alone (2007).en.srt'] as $name) {
            file_put_contents($dir . '/' . $name, $name);
        }
        if (!\App\Core\Files\FolderCase::ignoresCase($dir, ['ZODIAC ALONE (2007).MKV'])) {
            self::markTestSkipped('The disk the tests run on tells letter case apart.');
        }
        $sidecars = new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy(), OwedSidecarMovesFactory::repository());

        $plan = $sidecars->plan($dir . '/ZODIAC ALONE (2007).MKV', 'Zodiac Alone (2007).mkv');

        self::assertTrue($plan->isSuccess());
        $moves = array_combine(array_map(static fn(SidecarMove $move): string => basename($move->oldPath), $plan->getValue()), array_map(static fn(SidecarMove $move): string => basename($move->newPath), $plan->getValue()));
        ksort($moves);
        self::assertSame(['zodiac alone (2007).en.srt' => 'Zodiac Alone (2007).en.srt', 'zodiac alone (2007).nfo' => 'Zodiac Alone (2007).nfo'], $moves);
        self::assertSame([$dir . '/ZODIAC ALONE (2007).MKV'], SidecarFiles::withoutSidecars([$dir . '/ZODIAC ALONE (2007).MKV', $dir . '/zodiac alone (2007).nfo', $dir . '/zodiac alone (2007).en.srt']));
    }

    /**
     * The cases the preview's sidecarTarget() runs too.
     *
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function targetVectors(): iterable
    {
        /** @var list<array{name: string, sidecar: string, video: string, newVideo: string, expected: string}> $vectors */
        $vectors = json_decode((string) file_get_contents(__DIR__ . '/../../../Fixtures/sidecar-target-vectors.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($vectors as $vector) {
            yield $vector['name'] => [$vector['sidecar'], $vector['video'], $vector['newVideo'], $vector['expected']];
        }
    }

    #[DataProvider('targetVectors')]
    public function testASidecarTakesTheNewStemAndKeepsItsRemainder(string $sidecar, string $video, string $newVideo, string $expected): void
    {
        self::assertSame($expected, SidecarFiles::targetName($sidecar, $video, $newVideo));
    }

    public function testAVideoIsAVideoExtension(): void
    {
        self::assertTrue(SidecarFiles::isVideo('Movie.MKV'));
        self::assertFalse(SidecarFiles::isVideo('Movie.en.srt'));
        self::assertFalse(SidecarFiles::isVideo('Movie.flac'));
        self::assertFalse(SidecarFiles::isVideo('.mkv'));
    }

    /** @return iterable<string, array{string}> */
    public static function separators(): iterable
    {
        yield 'forward slash' => ['/'];
        // On Linux and macOS a backslash is part of a name.
        if (DIRECTORY_SEPARATOR === '\\') {
            yield 'backslash' => ['\\'];
        }
    }

    /** Renaming a video keeps sidecar suffixes and leaves other directory entries unchanged. */
    #[DataProvider('separators')]
    public function testSidecarsKeepTheirSuffixAndContents(string $separator): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files') . '/Movies with spaces 日本語';
        mkdir($dir);
        file_put_contents($dir . '/Old title 日本語.en.srt', 'English captions');
        file_put_contents($dir . '/Old title 日本語.poster.jpg', 'poster bytes');
        file_put_contents($dir . '/Other title.en.srt', 'other captions');
        file_put_contents($dir . '/Old title 日本語 extended.mkv', 'installed video');
        mkdir($dir . '/Old title 日本語.folder');
        $input = str_replace('/', $separator, $dir . '/Old title 日本語.mkv');
        $destination = str_replace('/', $separator, $dir) . DIRECTORY_SEPARATOR . 'Old title 日本語 extended.mkv';

        $moved = $this->sidecars()->renameWith($input, $destination);

        self::assertTrue($moved->isSuccess());
        self::assertCount(2, $moved->getValue());
        self::assertSame([
            'Old title 日本語 extended.en.srt' => 'English captions',
            'Old title 日本語 extended.mkv' => 'installed video',
            'Old title 日本語 extended.poster.jpg' => 'poster bytes',
            'Old title 日本語.folder' => 'directory',
            'Other title.en.srt' => 'other captions',
        ], $this->contents($dir));
    }

    /**
     * A run of a task that renames or moves videos takes no sidecar as a file of its own,
     * whether or not the run holds its video, because the video's rename takes it along.
     */
    public function testARunLeavesOutEverySidecarOfAVideoInItsFolder(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-items');
        $season = $dir . '/Show/Season 01';
        mkdir($season, 0o777, true);
        foreach (['Show - S01E01.mkv', 'Show - S01E01.nfo', 'Show - S01E01.en.srt', 'Show - S01E01-thumb.jpg', 'Show - S01E02.mkv', 'Show - S01E02.nfo', 'season.nfo', 'Show - S01E03.nfo'] as $name) {
            file_put_contents($season . '/' . $name, $name);
        }
        $paths = array_map(static fn(string $name): string => $season . '/' . $name, ['Show - S01E01.mkv', 'Show - S01E01.nfo', 'Show - S01E01.en.srt', 'Show - S01E01-thumb.jpg', 'Show - S01E02.nfo', 'season.nfo', 'Show - S01E03.nfo']);

        self::assertSame(
            [$season . '/Show - S01E01.mkv', $season . '/season.nfo', $season . '/Show - S01E03.nfo'],
            SidecarFiles::withoutSidecars($paths),
            'The sidecars of S01E01 follow it, the .nfo of S01E02 follows the video the run left out, and a file with no video stays.',
        );
    }

    /** A sidecar that a longer video name or a second video of its name claims belongs to neither shorter video. */
    public function testARunReadsWhichVideoOwnsASidecarFromTheFolderOnDisk(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-items');
        foreach (['Movie.mkv', 'Movie 2.mkv', 'Movie 2.en.srt', 'Film.mkv', 'Film.mp4', 'Film.nfo'] as $name) {
            file_put_contents($dir . '/' . $name, $name);
        }

        self::assertSame(
            [$dir . '/Movie.mkv', $dir . '/Film.nfo'],
            SidecarFiles::withoutSidecars([$dir . '/Movie.mkv', $dir . '/Movie 2.en.srt', $dir . '/Film.nfo']),
            'Movie 2.en.srt follows Movie 2.mkv, which the run left out. Film.nfo has two videos of its name, so neither takes it along.',
        );
    }

    /**
     * A run that asks a buffer at a time lists a folder once for every buffer that holds its files,
     * so a buffer after the folder's video went keeps the answer of the first, and the run keeps
     * only the folders its sorted listing is still inside.
     */
    public function testBuffersShareTheFoldersTheyListedAndKeepOnlyTheOpenOnes(): void
    {
        $dir = str_replace('\\', '/', $this->createTemporaryDirectory('sidecar-buffers'));
        mkdir($dir . '/A');
        mkdir($dir . '/B');
        foreach (['A/Movie.mkv', 'A/Movie.en.srt', 'A/Movie.fr.srt', 'B/Film.mkv'] as $name) {
            file_put_contents($dir . '/' . $name, $name);
        }
        $listed = [];

        self::assertSame([$dir . '/A/Movie.mkv'], SidecarFiles::withoutSidecars([$dir . '/A/Movie.mkv', $dir . '/A/Movie.en.srt'], $listed));
        unlink($dir . '/A/Movie.mkv');
        self::assertSame([], SidecarFiles::withoutSidecars([$dir . '/A/Movie.fr.srt'], $listed), 'The folder is read once for the run.');
        self::assertSame([$dir . '/A/Movie.fr.srt'], SidecarFiles::withoutSidecars([$dir . '/A/Movie.fr.srt']), 'A call that keeps nothing reads the folder again.');
        self::assertSame([$dir . '/A'], array_keys(SidecarFiles::keepFoldersAbove($listed, $dir . '/A/Movie.fr.srt')));
        self::assertSame([], SidecarFiles::keepFoldersAbove($listed, $dir . '/B/Film.mkv'), 'A folder the listing left goes.');
    }

    /**
     * The files in a video's `.trickplay` folder and in its folder in `Subs` go with the folder when
     * the video is renamed, so a run that renames videos never takes them as files of their own.
     * A folder that two videos of one name share stays with both, so its files stay in the run.
     */
    public function testTheFilesInAVideosOwnFoldersAreLeftOutAsItsSidecars(): void
    {
        $dir = $this->season([
            'Show.S01E02.mkv', 'Show.S01E02.trickplay/320 - 10x10/0.jpg', 'Subs/Show.S01E02/2_English.srt',
            'Film.mkv', 'Film.mp4', 'Film.trickplay/0.jpg', 'Notes.trickplay/0.jpg', 'Subs/Other/1.srt',
        ]);

        self::assertSame(
            [$dir . '/Show.S01E02.mkv', $dir . '/Film.trickplay/0.jpg', $dir . '/Notes.trickplay/0.jpg', $dir . '/Subs/Other/1.srt'],
            SidecarFiles::withoutSidecars([
                $dir . '/Show.S01E02.mkv', $dir . '/Show.S01E02.trickplay/320 - 10x10/0.jpg', $dir . '/Subs/Show.S01E02/2_English.srt',
                $dir . '/Film.trickplay/0.jpg', $dir . '/Notes.trickplay/0.jpg', $dir . '/Subs/Other/1.srt',
            ]),
            'Show.S01E02 takes the files of its folders along. Film has two videos of its name, and Notes and Other have none.',
        );
    }

    /**
     * A report names a sidecar by its file name, and a folder in `Subs` with `Subs/` before it,
     * because that folder has exactly the video's name and would read as the video otherwise.
     */
    public function testAReportNamesAFolderInSubsWithItsSubsFolder(): void
    {
        self::assertSame('Show.S01E02.en.srt', SidecarFiles::shownName(new SidecarMove('/tv/Show.S01E01.en.srt', '/tv/Show.S01E02.en.srt')));
        self::assertSame('Show.S01E02.trickplay', SidecarFiles::shownName(new SidecarMove('/tv/Show.S01E01.trickplay', '/tv/Show.S01E02.trickplay', true)));
        self::assertSame('Subs/Show.S01E02', SidecarFiles::shownName(new SidecarMove('/tv/Subs/Show.S01E01', '/tv/Subs/Show.S01E02', true)));
        self::assertSame('subs/Show.S01E01', SidecarFiles::shownName(new SidecarMove('/tv/subs/Show.S01E01', '/tv/subs/Show.S01E02', true), old: true));
    }

    /** A folder that cannot be listed keeps every path, because nothing is left out on a guess. */
    public function testAFolderThatCannotBeListedKeepsItsPaths(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-items');

        self::assertSame([$dir . '/gone/Movie.nfo'], SidecarFiles::withoutSidecars([$dir . '/gone/Movie.nfo']));
    }

    /**
     * Compares the run's rule with the slow answer that asks every video on disk for its
     * sidecars, over made-up folders whose names share stems and separators.
     */
    public function testTheRunAgreesWithAskingEveryVideoForItsSidecars(): void
    {
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937(20261130));
        $stems = ['A', 'A 2', 'A-2', 'A.2', 'A_b', 'B', 'B.en', 'C'];
        $tails = ['.mkv', '.mp4', '.nfo', '.en.srt', '-thumb.jpg', '.en.forced.srt', ' fanart.jpg', '.txt'];
        for ($round = 0; $round < 40; $round++) {
            $dir = $this->createTemporaryDirectory('sidecar-items');
            $names = [];
            foreach (self::pairs($stems, $tails) as [$stem, $tail]) {
                // About one name in five, so each folder holds a different mix.
                if ($random->getInt(0, 4) === 0) {
                    $names[] = $stem . $tail;
                    file_put_contents($dir . '/' . $stem . $tail, 'x');
                }
            }
            $listed = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
            $paths = array_map(static fn(string $name): string => $dir . '/' . $name, $names);

            $expected = array_values(array_filter($paths, static function (string $path) use ($listed): bool {
                foreach ($listed as $video) {
                    if (in_array(basename($path), SidecarFiles::sidecarNames($video, $listed), true)) {
                        return false;
                    }
                }

                return true;
            }));

            self::assertSame($expected, SidecarFiles::withoutSidecars($paths), 'Round ' . $round . ': ' . implode(', ', $names));
        }
    }

    /**
     * @param list<string> $stems
     * @param list<string> $tails
     * @return list<array{string, string}>
     */
    private static function pairs(array $stems, array $tails): array
    {
        $pairs = [];
        foreach ($stems as $stem) {
            foreach ($tails as $tail) {
                $pairs[] = [$stem, $tail];
            }
        }

        return $pairs;
    }

    public function testAnotherVideoWithALongerNameKeepsItsOwnFiles(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files');
        file_put_contents($dir . '/Movie.mkv', 'video');
        file_put_contents($dir . '/Movie 2.mkv', 'second video');
        file_put_contents($dir . '/Movie 2.en.srt', 'second captions');
        file_put_contents($dir . '/Movie.en.srt', 'captions');

        $planned = $this->sidecars()->plan($dir . '/Movie.mkv', 'Film.mkv');

        self::assertTrue($planned->isSuccess());
        self::assertEquals([new SidecarMove($dir . '/Movie.en.srt', $dir . '/Film.en.srt')], $planned->getValue());
    }

    public function testAHeldFileStays(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files');
        file_put_contents($dir . '/Movie.mkv', 'video');
        file_put_contents($dir . '/Movie.en.srt', 'captions');
        file_put_contents($dir . '/Movie.nfo', 'info');

        $planned = $this->sidecars()->plan($dir . '/Movie.mkv', 'Film.mkv', SidecarFiles::heldKeys([$dir . '/Movie.en.srt']));

        self::assertTrue($planned->isSuccess());
        self::assertEquals([new SidecarMove($dir . '/Movie.nfo', $dir . '/Film.nfo')], $planned->getValue());
    }

    /** A run lists a folder for its first video and plans every later video there from that listing. */
    public function testAListingReadsAFolderOnceForEveryVideoInIt(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files') . '/listed';
        mkdir($dir);
        file_put_contents($dir . '/Movie.mkv', 'video');
        file_put_contents($dir . '/Other.mkv', 'other video');
        file_put_contents($dir . '/Other.nfo', 'info');
        $listing = new SidecarFolderListing();
        self::assertTrue($this->sidecars()->plan($dir . '/Movie.mkv', 'Film.mkv', [], $listing)->isSuccess());
        rename($dir, $dir . '-gone');

        $planned = $this->sidecars()->plan($dir . '/Other.mkv', 'Second.mkv', [], $listing);

        self::assertTrue($planned->isSuccess(), $planned->getMessage());
        self::assertEquals([new SidecarMove($dir . '/Other.nfo', $dir . '/Second.nfo')], $planned->getValue());
    }

    /** A move the run reports reaches the next plan in the same folder. */
    public function testAListingPlansFromTheNamesTheRunMoved(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files');
        file_put_contents($dir . '/Movie.mkv', 'video');
        file_put_contents($dir . '/Movie.en.srt', 'captions');
        $listing = new SidecarFolderListing();
        $planned = $this->sidecars()->plan($dir . '/Movie.mkv', 'Film.mkv', [], $listing);
        self::assertTrue($planned->isSuccess());
        rename($dir . '/Movie.mkv', $dir . '/Film.mkv');
        $listing->moved($dir . '/Movie.mkv', $dir . '/Film.mkv');
        foreach ($this->sidecars()->move($planned->getValue()) as $move) {
            $listing->moved($move->oldPath, $move->newPath);
        }

        $replanned = $this->sidecars()->plan($dir . '/Film.mkv', 'Final.mkv', [], $listing);

        self::assertTrue($replanned->isSuccess());
        self::assertEquals([new SidecarMove($dir . '/Film.en.srt', $dir . '/Final.en.srt')], $replanned->getValue());
    }

    /** Keeping the source stem leaves every sidecar in place. */
    public function testAnUnchangedStemDoesNotRenameSidecars(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files');
        file_put_contents($dir . '/Movie.en.srt', 'captions');
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->expects($this->never())->method('rename');

        $moved = (new SidecarFiles($transfer, new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy(), OwedSidecarMovesFactory::repository()))
            ->renameWith($dir . '/Movie.avi', $dir . '/Movie.mkv');

        self::assertTrue($moved->isSuccess());
        self::assertSame([], $moved->getValue());
    }

    /** A sidecar whose new name would pass 255 bytes stays, and the ones that fit still move. */
    public function testASidecarPastTheNameLimitStaysAndTheOthersMove(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files');
        file_put_contents($dir . '/Movie.srt', 'plain');
        file_put_contents($dir . '/Movie.en.forced.srt', 'forced');
        $newStem = str_repeat('n', 250);

        $moved = FileTransferFactory::sidecarFiles()->renameWith($dir . '/Movie.mkv', $dir . '/' . $newStem . '.mkv');

        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        self::assertEquals([new SidecarMove($dir . '/Movie.srt', $dir . '/' . $newStem . '.srt')], $moved->getValue());
        self::assertFileExists($dir . '/Movie.en.forced.srt');
        self::assertFileExists($dir . '/' . $newStem . '.srt');
    }

    /**
     * The sidecar moves are written down before the video moves, so a run that ends between the
     * two leaves them for the next run, and only those that would move are written: one whose
     * new name is taken stays, as the rename leaves it. The row goes once they moved.
     */
    public function testTheSidecarsThatWouldFollowAreWrittenDownBeforeTheVideoMoves(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files');
        foreach (['Movie.mkv', 'Movie.en.srt', 'Movie.nfo', 'Film.nfo'] as $name) {
            file_put_contents($dir . '/' . $name, $name);
        }
        $owed = new OwedSidecarMovesFactory();
        $sidecars = new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy(), $owed->repository);

        $written = $sidecars->writeDown($dir . '/Movie.mkv', $dir . '/Film.mkv');

        self::assertTrue($written->isSuccess(), $written->getMessage());
        $rows = $owed->repository->all()->getValue();
        self::assertCount(1, $rows);
        self::assertSame([$dir . '/Movie.mkv', $dir . '/Film.mkv'], [$rows[0]->videoPath, $rows[0]->newVideoPath]);
        self::assertEquals([new SidecarMove($dir . '/Movie.en.srt', $dir . '/Film.en.srt')], $rows[0]->moves);
        $sidecars->settle($written->getValue());
        self::assertSame(0, $owed->count());
    }

    /**
     * A sidecar whose rename failed after the video moved, as one another program holds open on
     * Windows does, keeps its row for the next run of a task that writes files, which moves it
     * beside the video, and a row whose sidecars all followed goes.
     */
    public function testASidecarThatCouldNotFollowTheVideoIsLeftToTheNextRun(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files');
        foreach (['Movie.mkv', 'Movie.en.srt', 'Movie.nfo'] as $name) {
            file_put_contents($dir . '/' . $name, $name);
        }
        $owed = new OwedSidecarMovesFactory();
        $logger = self::createStub(LoggerInterface::class);
        $held = $dir . '/Movie.en.srt';
        $refusing = $this->createStub(FileTransfer::class);
        $refusing->method('rename')->willReturnCallback(static fn(string $from, string $to): Result => $from === $held
            ? Result::fileSystemFailure('The file is in use by another program.')
            : FileTransferFactory::sameDevice()->rename($from, $to));
        $refusing->method('sameFileUnderAnotherCase')->willReturn(false);
        $sidecars = new SidecarFiles($refusing, new ResultHandler($logger), FixedLongNameConfig::policy(), $owed->repository);
        $written = $sidecars->writeDown($dir . '/Movie.mkv', $dir . '/Film.mkv');
        self::assertTrue(rename($dir . '/Movie.mkv', $dir . '/Film.mkv'));
        self::assertTrue($sidecars->renameWith($dir . '/Movie.mkv', $dir . '/Film.mkv')->isSuccess());

        $sidecars->followed($written->getValue());

        self::assertFileExists($dir . '/Film.nfo');
        self::assertFileExists($held, 'the held subtitle kept its name');
        self::assertSame(1, $owed->count(), 'its move waits for the next run');
        self::assertSame(2, self::followed(self::stoppedRenames($owed->repository)->finish()));
        self::assertFileExists($dir . '/Film.en.srt');
        self::assertSame(0, $owed->count());
    }

    public function testARowWhoseSidecarsAllFollowedGoes(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files');
        foreach (['Movie.mkv', 'Movie.en.srt'] as $name) {
            file_put_contents($dir . '/' . $name, $name);
        }
        $owed = new OwedSidecarMovesFactory();
        $sidecars = new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy(), $owed->repository);
        $written = $sidecars->writeDown($dir . '/Movie.mkv', $dir . '/Film.mkv');
        self::assertTrue(rename($dir . '/Movie.mkv', $dir . '/Film.mkv'));
        self::assertTrue($sidecars->renameWith($dir . '/Movie.mkv', $dir . '/Film.mkv')->isSuccess());

        $sidecars->followed($written->getValue());

        self::assertSame(0, $owed->count());
    }

    /** A video that keeps its path, or has no sidecar, writes nothing down, so a run of many files writes no row for them. */
    public function testAVideoThatLeavesNoSidecarBehindWritesNothing(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files');
        file_put_contents($dir . '/Movie.mkv', 'video');
        file_put_contents($dir . '/Movie.en.srt', 'captions');
        file_put_contents($dir . '/Alone.mkv', 'video');
        $owed = new OwedSidecarMovesFactory();
        $sidecars = new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy(), $owed->repository);

        $same = $sidecars->writeDown($dir . '/Movie.mkv', $dir . '/Movie.mkv');
        $none = $sidecars->writeDown($dir . '/Alone.mkv', $dir . '/Lonely.mkv');
        $empty = $sidecars->writeDownMoves($dir . '/Movie.mkv', $dir . '/Film.mkv', []);

        self::assertSame([0, 0, 0, 0], [$same->getValue(), $none->getValue(), $empty->getValue(), $owed->count()]);
    }

    /** A rename task's own mode decides for its sidecars too, so Fit Windows Paths checks their paths. */
    public function testTheOverrideDecidesWhetherASidecarPathIsChecked(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files');
        file_put_contents($dir . '/Movie.en.srt', 'captions');
        $newStem = 'Movie ' . str_repeat('n', 40);
        $sidecars = new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy('fit_file_names', 64), OwedSidecarMovesFactory::repository());

        $checked = $sidecars->renameWith($dir . '/Movie.mkv', $dir . '/' . $newStem . '.mkv', LongNameMode::FitWindowsPaths);
        self::assertSame([], $checked->getValue());
        self::assertFileExists($dir . '/Movie.en.srt');

        $unchecked = $sidecars->renameWith($dir . '/Movie.mkv', $dir . '/' . $newStem . '.mkv');
        self::assertCount(1, $unchecked->getValue());
        self::assertFileExists($dir . '/' . $newStem . '.en.srt');
    }

    /** The suffixes a video's sidecars carry beyond its stem, which the shortener leaves room for. */
    public function testSidecarSuffixesListWhatFollowsTheStem(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files');
        file_put_contents($dir . '/Movie.mkv', 'video');
        file_put_contents($dir . '/Movie.en.forced.srt', 'forced');
        file_put_contents($dir . '/Movie.nfo', 'info');
        file_put_contents($dir . '/Other.srt', 'other');

        $suffixes = SidecarFiles::sidecarSuffixes($dir . '/Movie.mkv');
        self::assertNotNull($suffixes);
        sort($suffixes);

        self::assertSame(['.en.forced.srt', '.nfo'], $suffixes);
        self::assertNull(SidecarFiles::sidecarSuffixes($dir . '/Track 01.flac'));
        self::assertSame([], SidecarFiles::sidecarSuffixes($dir . '/missing/Movie.mkv'));
    }

    /** An old folder the move removed, as Sonarr removes a season folder it empties, has no sidecars and no warning. */
    public function testAnOldFolderThatNoLongerExistsHasNoSidecars(): void
    {
        $root = $this->createTemporaryDirectory('sidecar-files');
        mkdir($root . '/Season 01');
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->expects($this->never())->method('rename');

        $moved = (new SidecarFiles($transfer, new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy(), OwedSidecarMovesFactory::repository()))
            ->renameWith($root . '/Season 1/Show - S01E05.mkv', $root . '/Season 01/Show - S01E05.mkv');

        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        self::assertSame([], $moved->getValue());
        self::assertSame(LogLevel::Debug, $moved->getLogLevel());
    }

    /** An old folder that exists but cannot be listed fails with its path at warning level before any transfer. */
    public function testAnOldFolderThatCannotBeListedWarnsWithItsPath(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files') . '/unlistable';
        file_put_contents($dir, 'a file where the folder should be');
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->expects($this->never())->method('rename');

        $moved = (new SidecarFiles($transfer, new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy(), OwedSidecarMovesFactory::repository()))
            ->renameWith($dir . '/Movie.mkv', $dir . '/Renamed.mkv');

        self::assertTrue($moved->isFailure());
        self::assertSame(LogLevel::Warning, $moved->getLogLevel());
        self::assertStringContainsString('unlistable', $moved->getMessage());
    }

    /** A file that is not a video has no sidecars, so its folder is never listed and a missing one is no failure. */
    public function testANonVideoPlansNoMovesWithoutListingItsFolder(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files') . '/missing';

        $planned = (new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy(), OwedSidecarMovesFactory::repository()))
            ->plan($dir . '/Track 01.flac', 'Track 02.flac');

        self::assertTrue($planned->isSuccess(), $planned->getMessage());
        self::assertSame([], $planned->getValue());
    }

    /** A failed sidecar is left out of the moves that landed while the others continue. */
    public function testAFailedRenameIsLeftOutAndTheNextSidecarContinues(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files');
        file_put_contents($dir . '/Movie.en.srt', 'captions');
        file_put_contents($dir . '/Movie.poster.jpg', 'poster');
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->expects($this->exactly(2))->method('rename')->willReturnCallback(
            static fn(string $source, string $destination): Result => str_ends_with($source, '.srt')
                ? Result::fileSystemFailure('Permission denied') : Result::success(),
        );

        $moved = (new SidecarFiles($transfer, new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy(), OwedSidecarMovesFactory::repository()))
            ->renameWith($dir . '/Movie.mkv', $dir . '/Renamed.mkv');

        self::assertTrue($moved->isSuccess());
        self::assertEquals([new SidecarMove($dir . '/Movie.poster.jpg', $dir . '/Renamed.poster.jpg')], $moved->getValue());
    }

    public function testATakenNameKeepsItsSidecar(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files');
        file_put_contents($dir . '/Movie.en.srt', 'captions');
        file_put_contents($dir . '/Renamed.en.srt', 'other captions');
        file_put_contents($dir . '/Movie.nfo', 'info');

        $moved = $this->sidecars()->renameWith($dir . '/Movie.mkv', $dir . '/Renamed.mkv');

        self::assertTrue($moved->isSuccess());
        self::assertEquals([new SidecarMove($dir . '/Movie.nfo', $dir . '/Renamed.nfo')], $moved->getValue());
        self::assertSame('captions', file_get_contents($dir . '/Movie.en.srt'));
        self::assertSame('other captions', file_get_contents($dir . '/Renamed.en.srt'));
    }

    /**
     * A dry run names the sidecars before anything moves, so what it names must be what the
     * rename then moves: a taken name and a name past the limit stay out of both, and the
     * folder is untouched until the rename.
     */
    public function testTheSidecarsARenameWouldMoveAreTheOnesItMoves(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files');
        file_put_contents($dir . '/Movie.en.srt', 'captions');
        file_put_contents($dir . '/Renamed.en.srt', 'other captions');
        file_put_contents($dir . '/Movie.nfo', 'info');
        file_put_contents($dir . '/Movie-poster.jpg', 'picture');
        file_put_contents($dir . '/Movie.' . str_repeat('x', 245) . '.srt', 'past the limit');
        $before = $this->contents($dir);

        $planned = $this->sidecars()->wouldRenameWith($dir . '/Movie.mkv', $dir . '/Renamed.mkv');

        self::assertTrue($planned->isSuccess(), $planned->getMessage());
        self::assertSame($before, $this->contents($dir));
        self::assertEqualsCanonicalizing(['Renamed.nfo', 'Renamed-poster.jpg'], array_map(static fn(SidecarMove $move): string => basename($move->newPath), $planned->getValue()));
        self::assertEquals($planned->getValue(), $this->sidecars()->renameWith($dir . '/Movie.mkv', $dir . '/Renamed.mkv')->getValue());
    }

    /** A dry run of a video whose folder is gone names no sidecar, as the rename moves none. */
    public function testADryRunOfAFolderThatIsGoneNamesNoSidecar(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-files');

        $planned = $this->sidecars()->wouldRenameWith($dir . '/Gone/Movie.mkv', $dir . '/Gone/Renamed.mkv');

        self::assertTrue($planned->isSuccess());
        self::assertSame([], $planned->getValue());
    }

    public function testInstalledDestinationBeforeSidecarsDoesNotStopTheRename(): void
    {
        $dir = $this->createTemporaryDirectory('sidecar-destination');
        file_put_contents($dir . '/Aardvark.mkv', 'installed video');
        file_put_contents($dir . '/Movie.en.srt', 'captions');

        self::assertTrue($this->sidecars()->renameWith($dir . '/Movie.mkv', $dir . DIRECTORY_SEPARATOR . 'Aardvark.mkv')->isSuccess());

        self::assertSame('installed video', file_get_contents($dir . '/Aardvark.mkv'));
        self::assertSame('captions', file_get_contents($dir . '/Aardvark.en.srt'));
        self::assertFileDoesNotExist($dir . '/Movie.en.srt');
    }

    private function sidecars(): SidecarFiles
    {
        return new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy(), OwedSidecarMovesFactory::repository());
    }

    /** @return array<string, string|false> */
    private function contents(string $dir): array
    {
        $contents = [];
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $contents[$name] = is_dir($dir . '/' . $name) ? 'directory' : file_get_contents($dir . '/' . $name);
        }
        return $contents;
    }

    public function testAVideosOwnFoldersFollowItToItsNewNameAndFolder(): void
    {
        $dir = $this->season(['Show.S01E02.mkv', 'Show.S01E02.trickplay/0.jpg', 'subs/Show.S01E02/2_English.srt', 'subs/Show.S01E03/2_English.srt', 'subs/loose.srt', 'Show.S01E02 extras/x.txt', 'Show.S01E020.trickplay/0.jpg']);
        mkdir(dirname($dir) . '/Season 02/SUBS', 0o777, true);

        $moves = $this->folderSidecars()->folderMoves($dir . '/Show.S01E02.mkv', dirname($dir) . '/Season 02/Show.S02E05.mkv');

        self::assertEquals([
            new SidecarMove($dir . '/Show.S01E02.trickplay', dirname($dir) . '/Season 02/Show.S02E05.trickplay', true),
            new SidecarMove($dir . '/subs/Show.S01E02', dirname($dir) . '/Season 02/SUBS/Show.S02E05', true),
        ], $moves, 'The Subs folder of the season it goes to keeps its spelling.');
        self::assertSame($dir . '/subs', SidecarFiles::subsFolderOf($moves[1]));
        self::assertNull(SidecarFiles::subsFolderOf($moves[0]));
        rename($moves[0]->oldPath, $moves[0]->newPath);
        self::assertSame([$dir . '/Show.S01E02.trickplay/0.jpg' => $moves[0]->newPath . '/0.jpg'], SidecarFiles::filesOf($moves[0]));
    }

    public function testAFolderAnotherVideoOfTheNameSharesStays(): void
    {
        $dir = $this->season(['Show.S01E02.mkv', 'Show.S01E02.mp4', 'Show.S01E02.trickplay/0.jpg', 'Subs/Show.S01E02/1.srt']);

        self::assertSame([], $this->folderSidecars()->folderMoves($dir . '/Show.S01E02.mkv', $dir . '/Show.S01E03.mkv'));
        unlink($dir . '/Show.S01E02.mp4');
        self::assertSame([], $this->folderSidecars()->folderMoves($dir . '/Show.S01E02.mkv', $dir . '/Show.S01E03.mkv', isShared: true), 'Another one shared it when the run began.');
        self::assertCount(2, $this->folderSidecars()->folderMoves($dir . '/Show.S01E02.mkv', $dir . '/Show.S01E03.mkv'));
        self::assertSame([], $this->folderSidecars()->folderMoves($dir . '/Show.S01E02.srt', $dir . '/Show.S01E03.srt'), 'A subtitle has no folders.');
    }

    public function testAFolderLeftForAVideoIsFound(): void
    {
        $dir = $this->season(['Show.S01E02.trickplay/0.jpg', 'Subs/Show.S01E03/1.srt', 'Show.S01E04.mkv']);

        self::assertSame($dir . '/Show.S01E02.trickplay', SidecarFiles::leftFolder($dir . '/Show.S01E02.mkv'));
        self::assertSame($dir . '/Subs/Show.S01E03', SidecarFiles::leftFolder($dir . '/Show.S01E03.mkv'));
        self::assertNull(SidecarFiles::leftFolder($dir . '/Show.S01E04.mkv'));
        self::assertTrue(SidecarFiles::isOwnFolder($dir . '/Show.S01E02.mkv', $dir . '/Show.S01E02.trickplay'));
        self::assertFalse(SidecarFiles::isOwnFolder($dir . '/Show.S01E02.mkv', $dir . '/Subs'));
    }

    /**
     * The files of the Jellyfin `.trickplay` folder named exactly after a video are listed, in each
     * of its resolution folders, while a folder named after another video and a subtitle's name
     * list nothing.
     */
    public function testTheTrickplayFilesAreThoseOfTheFolderNamedExactlyAfterTheVideo(): void
    {
        $dir = $this->season(['Show.S01E02.mkv', 'Show.S01E02.trickplay/320 - 10x10/0.jpg', 'Show.S01E02.trickplay/320 - 10x10/1.jpg', 'Show.S01E02.trickplay/640 - 10x10/0.jpg', 'Show.S01E02 extra.trickplay/0.jpg', 'Show.S01E020.trickplay/0.jpg']);

        self::assertSame([
            $dir . '/Show.S01E02.trickplay/320 - 10x10/0.jpg',
            $dir . '/Show.S01E02.trickplay/320 - 10x10/1.jpg',
            $dir . '/Show.S01E02.trickplay/640 - 10x10/0.jpg',
        ], SidecarFiles::trickplayFiles($dir . '/Show.S01E02.mkv'));
        self::assertSame([], SidecarFiles::trickplayFiles($dir . '/Show.S01E02.srt'));
        self::assertSame([], SidecarFiles::trickplayFiles($dir . '/Show.S01E03.mkv'));
    }

    /**
     * A rename that writes its sidecars down and renames them after the video takes the video's
     * `.trickplay` folder and its folder in `Subs` along, as Rename Files to Episode Order does, so
     * Shorten Long Paths for Windows, Rename from MediaInfo, Replace Special Characters, Rename Files in
     * Media Manager, and the installs of a new version leave no folder at the old name.
     */
    public function testAVideosOwnFoldersFollowEveryRenameThatWritesItsSidecarsDown(): void
    {
        $dir = $this->season(['Show.S01E02.mkv', 'Show.S01E02.en.srt', 'Show.S01E02.trickplay/320 - 10x10/0.jpg', 'Subs/Show.S01E02/2_English.srt']);
        $owed = new OwedSidecarMovesFactory();
        $sidecars = new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy(), $owed->repository);
        $old = $dir . '/Show.S01E02.mkv';
        $new = $dir . '/Show.S01E02 Pilot.mkv';

        $planned = $sidecars->wouldRenameWith($old, $new);
        $written = $sidecars->writeDown($old, $new);
        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertEquals([
            new SidecarMove($dir . '/Show.S01E02.en.srt', $dir . '/Show.S01E02 Pilot.en.srt'),
            new SidecarMove($dir . '/Show.S01E02.trickplay', $dir . '/Show.S01E02 Pilot.trickplay', true),
            new SidecarMove($dir . '/Subs/Show.S01E02', $dir . '/Subs/Show.S01E02 Pilot', true),
        ], $owed->repository->all()->getValue()[0]->moves, 'The folders are written down with the files.');
        self::assertEquals($owed->repository->all()->getValue()[0]->moves, $planned->getValue(), 'A dry run names the same moves.');
        self::assertTrue(rename($old, $new));

        $moved = $sidecars->renameWith($old, $new);
        $sidecars->followed($written->getValue());

        self::assertCount(3, $moved->getValue());
        self::assertFileExists($dir . '/Show.S01E02 Pilot.trickplay/320 - 10x10/0.jpg');
        self::assertFileExists($dir . '/Subs/Show.S01E02 Pilot/2_English.srt');
        self::assertDirectoryDoesNotExist($dir . '/Show.S01E02.trickplay');
        self::assertDirectoryDoesNotExist($dir . '/Subs/Show.S01E02');
        self::assertSame(0, $owed->count());
    }

    /**
     * A video that keeps its stem, as one installed with another extension or one whose own name
     * stays while its sidecars' endings are cleaned, keeps its folders where they are.
     */
    public function testAVideoThatKeepsItsStemKeepsItsFolders(): void
    {
        $dir = $this->season(['Show.S01E02.mkv', 'Show.S01E02.trickplay/0.jpg', 'Subs/Show.S01E02/1.srt']);

        self::assertSame([], $this->folderSidecars()->wouldRenameWith($dir . '/Show.S01E02.mkv', $dir . '/Show.S01E02.mp4')->getValue());
        self::assertSame([], $this->folderSidecars()->wouldRenameWith($dir . '/Show.S01E02.mkv', $dir . '/Show.S01E02.mkv')->getValue());
        self::assertSame([], $this->folderSidecars()->folderMoves($dir . '/Show.S01E02.mkv', $dir . '/Show.S01E02.mp4'));
    }

    /**
     * A folder in Subs is named exactly as the video's stem, and Windows keeps no folder name that
     * ends in a dot or a space, so there the folder stays when a cut leaves the stem ending in `...`,
     * while the `.trickplay` folder, whose name ends in its own word, follows. Linux and macOS keep
     * such a name, so there both folders follow.
     */
    public function testAFolderInSubsStaysOnWindowsWhenTheNewStemEndsInADot(): void
    {
        $dir = $this->season(['Show.S01E02 Long Title.mkv', 'Show.S01E02 Long Title.trickplay/0.jpg', 'Subs/Show.S01E02 Long Title/1.srt']);
        $trickplay = new SidecarMove($dir . '/Show.S01E02 Long Title.trickplay', $dir . '/Show.S01E02 Long....trickplay', true);
        $subs = new SidecarMove($dir . '/Subs/Show.S01E02 Long Title', $dir . '/Subs/Show.S01E02 Long...', true);

        self::assertEqualsCanonicalizing(
            HostPlatform::current()->isWindows() ? [$trickplay] : [$trickplay, $subs],
            $this->folderSidecars()->folderMoves($dir . '/Show.S01E02 Long Title.mkv', $dir . '/Show.S01E02 Long....mkv'),
        );
    }

    /**
     * A folder whose rename failed after the video moved keeps the row for the next run, as a
     * file whose rename failed does, so the folder does not stay at a name no video has.
     */
    public function testAFolderThatCouldNotFollowTheVideoIsLeftToTheNextRun(): void
    {
        $dir = $this->season(['Show.S01E02.mkv', 'Show.S01E02.trickplay/0.jpg']);
        $owed = new OwedSidecarMovesFactory();
        $refusing = $this->createStub(FileTransfer::class);
        $refusing->method('renameFolder')->willReturn(Result::fileSystemFailure('The folder is in use by another program.'));
        $refusing->method('sameFileUnderAnotherCase')->willReturn(false);
        $sidecars = new SidecarFiles($refusing, new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy(), $owed->repository);
        $written = $sidecars->writeDown($dir . '/Show.S01E02.mkv', $dir . '/Show.S01E03.mkv');
        self::assertTrue(rename($dir . '/Show.S01E02.mkv', $dir . '/Show.S01E03.mkv'));
        self::assertSame([], $sidecars->renameWith($dir . '/Show.S01E02.mkv', $dir . '/Show.S01E03.mkv')->getValue());

        $sidecars->followed($written->getValue());

        self::assertSame(1, $owed->count(), 'The folder waits for the next run.');
    }

    /**
     * The moves of a row that something else made before the task's own sidecar renames, as Sonarr
     * or Radarr renames the files it knows of with the video, so the task has the library rows of
     * those files follow them. A move still owed and one whose new name nothing holds are not made.
     */
    public function testTheMovesAMediaManagerMadeItselfAreTheOnesAtTheirNewName(): void
    {
        $dir = $this->season(['Show.S01E02.mkv', 'Show.S01E02.en.srt', 'Show.S01E02.nfo', 'Show.S01E02-thumb.jpg', 'Show.S01E02.trickplay/0.jpg']);
        $owed = new OwedSidecarMovesFactory();
        $sidecars = new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy(), $owed->repository);
        $written = $sidecars->writeDown($dir . '/Show.S01E02.mkv', $dir . '/Show.S01E03.mkv');
        foreach (['.mkv', '.en.srt', '-thumb.jpg'] as $ending) {
            rename($dir . '/Show.S01E02' . $ending, $dir . '/Show.S01E03' . $ending);
        }
        unlink($dir . '/Show.S01E02.nfo');

        self::assertEqualsCanonicalizing([
            new SidecarMove($dir . '/Show.S01E02.en.srt', $dir . '/Show.S01E03.en.srt'),
            new SidecarMove($dir . '/Show.S01E02-thumb.jpg', $dir . '/Show.S01E03-thumb.jpg'),
        ], $sidecars->madeElsewhere($written->getValue()));
        self::assertSame([], $sidecars->madeElsewhere(0));
    }

    /**
     * Sonarr renames a subtitle it knows of to a file name of its own format, such as the second English
     * subtitle `.en.2.srt` to `.2.en.srt`, which is not the file name the task wrote down. The folder's
     * listing after the rename finds it by the file itself, so its library row follows it and the run
     * ends with the subtitle under the file name it has. A file that was in the folder before is no such
     * subtitle, and neither is one of two that are alike.
     */
    public function testASubtitleTheMediaManagerGaveAFileNameOfItsOwnIsFoundByTheFile(): void
    {
        $dir = $this->season(['Show.S01E02.mkv', 'Show.S01E02.en.srt', 'Show.S01E02.en.2.srt', 'Show.S01E02.de.srt', 'Show.S01E03.fr.srt']);
        file_put_contents($dir . '/Show.S01E02.en.2.srt', 'the second English subtitle');
        file_put_contents($dir . '/Show.S01E03.fr.srt', 'the second English subtitle');
        $owed = new OwedSidecarMovesFactory();
        $sidecars = new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy(), $owed->repository);
        $written = $sidecars->writeDown($dir . '/Show.S01E02.mkv', $dir . '/Show.S01E03.mkv');
        $files = $sidecars->filesBefore($written->getValue());
        rename($dir . '/Show.S01E02.mkv', $dir . '/Show.S01E03.mkv');
        rename($dir . '/Show.S01E02.en.srt', $dir . '/Show.S01E03.en.srt');
        rename($dir . '/Show.S01E02.en.2.srt', $dir . '/Show.S01E03.2.en.srt');
        unlink($dir . '/Show.S01E02.de.srt');

        self::assertEqualsCanonicalizing([
            new SidecarMove($dir . '/Show.S01E02.en.srt', $dir . '/Show.S01E03.en.srt'),
            new SidecarMove($dir . '/Show.S01E02.en.2.srt', $dir . '/Show.S01E03.2.en.srt'),
        ], $sidecars->madeElsewhere($written->getValue(), $files));
    }

    /**
     * A task that throws after it wrote the moves down releases the row in a `finally`: a video
     * that never moved owes nothing, so the row goes, and a video that moved hands its row to the
     * next run, which moves the sidecars though the worker that threw goes on to other jobs. A row
     * a step already settled, followed, or handed over is left as that step left it.
     */
    public function testARowAThrowLeftOpenIsSettledOrHandedOver(): void
    {
        $dir = $this->season(['Show.S01E02.mkv', 'Show.S01E02.en.srt', 'Show.S01E03.mkv', 'Show.S01E03.en.srt', 'Show.S01E04.mkv', 'Show.S01E04.en.srt']);
        $owed = new OwedSidecarMovesFactory();
        $sidecars = new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy(), $owed->repository);

        $stayed = $sidecars->writeDown($dir . '/Show.S01E02.mkv', $dir . '/Show.S01E12.mkv')->getValue();
        $sidecars->release($stayed);
        self::assertSame(0, $owed->count(), 'The video never moved, so nothing is owed.');

        $moved = $sidecars->writeDown($dir . '/Show.S01E03.mkv', $dir . '/Show.S01E13.mkv')->getValue();
        rename($dir . '/Show.S01E03.mkv', $dir . '/Show.S01E13.mkv');
        $sidecars->release($moved);
        self::assertTrue($owed->repository->find($moved)->getValue()?->mayStillMove(), 'The video moved, so the next run moves the sidecars.');

        $settled = $sidecars->writeDown($dir . '/Show.S01E04.mkv', $dir . '/Show.S01E14.mkv')->getValue();
        $sidecars->handOver($settled);
        $sidecars->release($settled);
        self::assertTrue($owed->repository->find($settled)->getValue()?->mayStillMove(), 'A row a step handed over stays handed over.');
        $sidecars->settle($settled);
        $sidecars->release($settled);
        self::assertNull($owed->repository->find($settled)->getValue());

        $waiting = $sidecars->writeDown($dir . '/Show.S01E02.mkv', $dir . '/Show.S01E22.mkv')->getValue();
        $sidecars->release($waiting, mayStillMove: true);
        self::assertTrue($owed->repository->find($waiting)->getValue()?->mayStillMove(), 'A media manager may still move the video.');
    }

    private function folderSidecars(): SidecarFiles
    {
        return new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler(self::createStub(LoggerInterface::class)), FixedLongNameConfig::policy(), OwedSidecarMovesFactory::repository());
    }

    /** @param list<string> $files */
    private function season(array $files): string
    {
        $dir = str_replace('\\', '/', $this->createTemporaryDirectory('sidecar-folders')) . '/Season 01';
        foreach ($files as $file) {
            if (!is_dir(dirname($dir . '/' . $file))) {
                mkdir(dirname($dir . '/' . $file), 0o777, true);
            }
            file_put_contents($dir . '/' . $file, 'x');
        }

        return $dir;
    }

    /**
     * A folder that ignores letter case can pair a sidecar whose spelling of the video's name has
     * another length in bytes, as an accent written as a mark of its own has, so the ending starts
     * where that spelling ends.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('spellingsOfAnotherLength')]
    public function testASidecarSpelledAtAnotherLengthKeepsItsWholeEnding(string $video, string $sidecar): void
    {
        self::assertSame('New (2002).en.srt', SidecarFiles::targetName($sidecar, $video, 'New (2002).mkv'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function spellingsOfAnotherLength(): iterable
    {
        $composed = "Am\u{E9}lie \u{DC}ber (2001)";
        $decomposed = "Ame\u{301}lie U\u{308}ber (2001)";
        yield 'a decomposed subtitle of a composed video' => [$composed . '.mkv', $decomposed . '.en.srt'];
        yield 'a composed subtitle of a decomposed video' => [$decomposed . '.mkv', $composed . '.en.srt'];
        yield 'a capital letter of more bytes' => ["Stra\u{DF}e (2001).mkv", "STRA\u{1E9E}E (2001).en.srt"];
        yield 'another letter case of one length' => ['Movie (2001).mkv', 'MOVIE (2001).en.srt'];
    }
}
