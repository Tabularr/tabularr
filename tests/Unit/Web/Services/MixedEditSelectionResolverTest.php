<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\SettingsRegistry;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Paths\TitlePathResolver;
use App\Web\Http\Request;
use App\Web\Services\EditFileLimit;
use App\Web\Services\MixedEditSelectionResolver;
use PHPUnit\Framework\TestCase;

final class MixedEditSelectionResolverTest extends TestCase
{
    /** Invalid ids and blank folders do not consume the selection limit. */
    public function testCleansInputsAndAcceptsTheExactLimit(): void
    {
        $files = $this->createMock(MediaFileScopeRepository::class);
        $files->expects(self::once())->method('streamLiveFilesByIds')->with([1], self::isCallable())
            ->willReturnCallback(self::visiting([1 => '/media/Show/a.mkv']));
        $files->expects(self::once())->method('streamLiveFilesByFolderPaths')
            ->with(['/media/Show'], self::isCallable())
            ->willReturnCallback(static function (array $folders, callable $onFile): bool {
                self::assertTrue($onFile(2, '/media/Show/b.mkv'));
                return true;
            });
        $titles = $this->createMock(TitlePathResolver::class);
        $titles->expects(self::once())->method('isTitleOrBelowPath')->with('/media/Show')->willReturn(true);
        $result = (new MixedEditSelectionResolver($files, $titles))->resolve(
            new Request('GET', '/edit', [
                'file_ids' => ['bad', null, '0', '-1', '1'],
                'folder_paths' => [' ', ' /media/Show ', '/media/Show'],
            ]),
            'Edit Tracks',
            EditFileLimit::anyFiles(2),
        );
        self::assertTrue($result->isSuccess());
        self::assertSame([1, 2], $result->getValue());
    }

    /** Explicit selections at the limit succeed without expanding subtitle folders. */
    public function testScalarFileInputAtTheLimit(): void
    {
        $files = $this->createMock(MediaFileScopeRepository::class);
        $files->expects(self::once())->method('streamLiveFilesByIds')->with([7], self::isCallable())
            ->willReturnCallback(self::visiting([7 => '/media/Show/a.mkv']));
        $files->expects(self::never())->method('streamLiveFilesByFolderPaths');
        $result = (new MixedEditSelectionResolver($files, self::createStub(TitlePathResolver::class)))->resolve(
            new Request('GET', '/edit', ['file_ids' => '7']),
            'Edit Tracks',
            EditFileLimit::trackFiles(1),
        );
        self::assertTrue($result->isSuccess());
        self::assertSame([7], $result->getValue());
    }

    /** A failed stream remains a database failure at either expansion boundary. */
    public function testFailedStreamsDoNotReturnPartialSelections(): void
    {
        $files = self::createStub(MediaFileScopeRepository::class);
        $files->method('streamLiveFilesByIds')->willReturn(false);
        $files->method('streamLiveFilesByFolderPaths')->willReturn(false);
        $resolver = new MixedEditSelectionResolver($files, self::createStub(TitlePathResolver::class));
        foreach ([false, true] as $subtitles) {
            $result = $resolver->resolve(new Request('GET', '/edit', ['file_ids' => [1]]), 'Edit', EditFileLimit::anyFiles(10), $subtitles);
            self::assertTrue($result->isDatabaseFailure());
            self::assertSame('The selected files could not be read.', $result->getMessage());
        }
        $folderRead = self::createStub(MediaFileScopeRepository::class);
        $folderRead->method('streamLiveFilesByFolderPaths')->willReturn(false);
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('isTitleOrBelowPath')->willReturn(true);
        $result = (new MixedEditSelectionResolver($folderRead, $titles))
            ->resolve(new Request('GET', '/edit', ['folder_paths' => ['/media/Show']]), 'Edit', EditFileLimit::anyFiles(10));
        self::assertTrue($result->isDatabaseFailure());
        self::assertSame('The selected folders could not be read.', $result->getMessage());
    }

    /** Subtitle expansion recognizes uppercase extensions and preserves callback continuation. */
    public function testUppercaseSubtitleAndScalarFolderInputsExpand(): void
    {
        $files = $this->createMock(MediaFileScopeRepository::class);
        $files->expects(self::once())->method('streamLiveFilesByIds')
            ->willReturnCallback(static function (array $ids, callable $onFile): bool {
                self::assertTrue($onFile(9, '/media/Show/EPISODE.SRT'));
                return true;
            });
        $files->expects(self::once())->method('streamLiveFilesByFolderPaths')
            ->with(['/media/Show'], self::isCallable())
            ->willReturnCallback(static function (array $folders, callable $onFile): bool {
                $continued = $onFile(7, '/media/Show/Episode.mkv');
                self::assertIsBool($continued);
                return $continued;
            });
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('isTitleOrBelowPath')->willReturn(true);
        $result = (new MixedEditSelectionResolver($files, $titles))->resolve(
            new Request('GET', '/edit', ['file_ids' => [9], 'folder_paths' => '/media/Show']),
            'Edit',
            EditFileLimit::anyFiles(1),
            true,
        );
        self::assertTrue($result->isSuccess());
        self::assertSame([7], $result->getValue());
    }

    public function testCombinesExplicitFilesAndFolderFilesOnce(): void
    {
        $files = $this->createMock(MediaFileScopeRepository::class);
        $titles = $this->createMock(TitlePathResolver::class);
        $titles->expects($this->exactly(2))->method('isTitleOrBelowPath')->willReturn(true);
        $files->expects($this->once())->method('streamLiveFilesByIds')->with([1, 2], self::isCallable())
            ->willReturnCallback(self::visiting([1 => '/media/Show/x.mkv', 2 => '/media/Show/Season 01/a.mkv']));
        $files->expects($this->once())->method('streamLiveFilesByFolderPaths')
            ->with(['/media/Show', '/media/Show/Season 01'], self::isCallable())
            ->willReturnCallback(static function (array $folders, callable $onFile): bool {
                $onFile(2, '/media/Show/Season 01/a.mkv');
                $onFile(3, '/media/Show/Season 01/b.mkv');
                $onFile(3, '/media/Show/Season 01/b.mkv');

                return true;
            });

        $result = (new MixedEditSelectionResolver($files, $titles))->resolve(
            new Request('GET', '/edit', [
                'file_ids' => ['1', '2', '1'],
                'folder_paths' => ['/media/Show', '/media/Show/Season 01'],
            ]),
            'Edit Tracks',
            EditFileLimit::trackFiles(),
        );

        self::assertTrue($result->isSuccess());
        self::assertSame([1, 2, 3], $result->getValue());
    }

    /** A folder whose files resolve to nothing is refused with the reason, so no dialog opens on zero files. */
    public function testAFolderWithNoFileInTheLibraryIsRefusedWithItsReason(): void
    {
        $files = $this->createMock(MediaFileScopeRepository::class);
        $files->expects(self::once())->method('streamLiveFilesByFolderPaths')->with(['/media/Show/Extras'], self::isCallable())->willReturn(true);
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('isTitleOrBelowPath')->willReturn(true);

        $result = (new MixedEditSelectionResolver($files, $titles))->resolve(
            new Request('GET', '/edit', ['folder_paths' => ['/media/Show/Extras']]),
            'Edit Tracks',
            EditFileLimit::trackFiles(),
        );

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame('No file in this selection is in the library, so Edit Tracks has nothing to edit.', $result->getMessage());
    }

    public function testRejectsAFolderOutsideATitle(): void
    {
        $files = $this->createMock(MediaFileScopeRepository::class);
        $files->method('streamLiveFilesByIds')->willReturnCallback(self::visiting([1 => '/media/a.mkv']));
        $files->expects($this->never())->method('streamLiveFilesByFolderPaths');
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('isTitleOrBelowPath')->willReturn(false);

        $result = (new MixedEditSelectionResolver($files, $titles))->resolve(
            new Request('GET', '/edit', ['file_ids' => ['1'], 'folder_paths' => ['/media']]),
            'Edit Tracks',
            EditFileLimit::trackFiles(),
        );

        self::assertTrue($result->isInvalidArgumentFailure());
    }

    public function testSubtitleFilesAddTheirContainingFolderToTheScope(): void
    {
        $files = $this->createMock(MediaFileScopeRepository::class);
        $titles = $this->createMock(TitlePathResolver::class);
        $titles->expects($this->exactly(2))->method('isTitleOrBelowPath')->willReturn(true);
        $files->expects($this->once())->method('streamLiveFilesByIds')
            ->with([7, 9], self::isCallable())
            ->willReturnCallback(static function (array $ids, callable $onFile): bool {
                $onFile(7, '/media/Other/Episode.mkv');
                $onFile(9, '/media/Other/Episode.en.srt');

                return true;
            });
        $files->expects($this->once())->method('streamLiveFilesByFolderPaths')
            ->with(['/media/Show', '/media/Other'], self::isCallable())
            ->willReturnCallback(static function (array $folders, callable $onFile): bool {
                $onFile(2, '/media/Show/episode.mkv');
                $onFile(3, '/media/Other/Episode.mkv');

                return true;
            });

        $result = (new MixedEditSelectionResolver($files, $titles))->resolve(
            new Request('GET', '/edit', [
                'file_ids' => ['7', '9'],
                'folder_paths' => ['/media/Show'],
            ]),
            'Edit Subtitles',
            EditFileLimit::videoFiles(1_000),
            true,
        );

        self::assertTrue($result->isSuccess());
        self::assertSame([7, 2, 3], $result->getValue());
    }

    public function testRejectsTheCombinedSelectionPastTheLimit(): void
    {
        $files = $this->createMock(MediaFileScopeRepository::class);
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('isTitleOrBelowPath')->willReturn(true);
        $files->method('streamLiveFilesByIds')->willReturnCallback(self::visiting([1 => '/media/Show/x.mkv']));
        $files->expects($this->once())->method('streamLiveFilesByFolderPaths')
            ->willReturnCallback(static function (array $folders, callable $onFile): bool {
                self::assertTrue($onFile(2, '/media/Show/a.mkv'));
                self::assertFalse($onFile(3, '/media/Show/b.mkv'));

                return true;
            });

        $result = (new MixedEditSelectionResolver($files, $titles))->resolve(
            new Request('GET', '/edit', ['file_ids' => ['1'], 'folder_paths' => ['/media/Show']]),
            'Release Info',
            EditFileLimit::anyFiles(2),
        );

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame('Release Info opens at most 2 files at once, and this selection holds more than 2. Select fewer files or folders, such as one season folder of a show.', $result->getMessage());
    }

    /**
     * Edit Tracks counts the files whose tracks it shows. A folder adds its videos alone, so the
     * subtitles, artwork, and NFO file beside the episodes are neither listed nor counted, and an
     * AVI is listed with its Convert to MKV note but does not count.
     */
    public function testEditTracksCountsOnlyTheFilesWhoseTracksItShows(): void
    {
        $files = $this->createMock(MediaFileScopeRepository::class);
        $files->expects(self::once())->method('streamLiveFilesByFolderPaths')
            ->willReturnCallback(static function (array $folders, callable $onFile): bool {
                foreach ([2 => 'a.mkv', 3 => 'a.en.srt', 4 => 'poster.jpg', 5 => 'tvshow.nfo', 6 => 'b.MP4', 7 => 'c.avi', 8 => 'd.ass'] as $id => $name) {
                    self::assertTrue($onFile($id, '/media/Show/' . $name), $name);
                }

                return true;
            });
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('isTitleOrBelowPath')->willReturn(true);

        $result = (new MixedEditSelectionResolver($files, $titles))->resolve(
            new Request('GET', '/edit', ['folder_paths' => ['/media/Show']]),
            'Edit Tracks',
            EditFileLimit::trackFiles(2),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([2, 6, 7], $result->getValue());
    }

    /** One track file past the limit refuses the selection, and the message says what it counts. */
    public function testEditTracksRefusesOneTrackFilePastTheLimitAndSaysWhatItCounts(): void
    {
        $files = $this->createMock(MediaFileScopeRepository::class);
        $files->expects(self::once())->method('streamLiveFilesByFolderPaths')
            ->willReturnCallback(static function (array $folders, callable $onFile): bool {
                self::assertTrue($onFile(2, '/media/Show/a.mkv'));
                self::assertTrue($onFile(3, '/media/Show/a.en.srt'));
                self::assertTrue($onFile(4, '/media/Show/b.m4v'));
                self::assertFalse($onFile(5, '/media/Show/c.mkv'));

                return true;
            });
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('isTitleOrBelowPath')->willReturn(true);

        $result = (new MixedEditSelectionResolver($files, $titles))->resolve(
            new Request('GET', '/edit', ['folder_paths' => ['/media/Show']]),
            'Edit Tracks',
            EditFileLimit::trackFiles(2),
        );

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame(
            'Edit Tracks opens at most 2 MKV, MP4, and M4V files at once, and this selection holds more than 2. Select fewer files or folders, such as one season folder of a show.',
            $result->getMessage(),
        );
    }

    /**
     * Files selected by themselves are held to the same limit as the files of a folder, and a
     * selection of more ids than the limit is counted in the database before any path is read,
     * because a selection of the whole Media table took over 2 seconds to read path by path.
     */
    public function testSelectedFilesAloneAreHeldToTheLimit(): void
    {
        $files = $this->createMock(MediaFileScopeRepository::class);
        $files->expects(self::once())->method('firstIdsWithExtension')->with([1, 2, 3], ['mkv', 'mp4', 'm4v'], 3)->willReturn([1, 2, 3]);
        $files->expects(self::never())->method('streamLiveFilesByIds');
        $files->expects(self::never())->method('streamLiveFilesByFolderPaths');

        $result = (new MixedEditSelectionResolver($files, self::createStub(TitlePathResolver::class)))->resolve(
            new Request('GET', '/edit', ['file_ids' => ['1', '2', '3']]),
            'Edit Tracks',
            EditFileLimit::trackFiles(2),
        );

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringStartsWith('Edit Tracks opens at most 2 MKV, MP4, and M4V files at once', $result->getMessage());
    }

    /** A selected file without tracks is listed, because the person chose it, but does not count. */
    public function testSelectedFilesWithoutTracksAreListedButDoNotCount(): void
    {
        $files = $this->createMock(MediaFileScopeRepository::class);
        $files->expects(self::once())->method('firstIdsWithExtension')->with([1, 2, 3, 4], ['mkv', 'mp4', 'm4v'], 3)->willReturn([1, 3]);
        $files->expects(self::once())->method('streamLiveFilesByIds')
            ->willReturnCallback(self::visiting([1 => '/m/S/a.mkv', 2 => '/m/S/a.srt', 3 => '/m/S/b.mkv', 4 => '/m/S/cover.jpg']));
        $files->method('streamLiveFilesByFolderPaths')->willReturn(true);

        $result = (new MixedEditSelectionResolver($files, self::createStub(TitlePathResolver::class)))->resolve(
            new Request('GET', '/edit', ['file_ids' => ['1', '2', '3', '4']]),
            'Edit Tracks',
            EditFileLimit::trackFiles(2),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([1, 2, 3, 4], $result->getValue());
    }

    /** Edit Subtitles counts the videos and not the subtitle files beside them, and lists both. */
    public function testEditSubtitlesCountsVideosAndNotTheSubtitlesBesideThem(): void
    {
        $files = $this->createMock(MediaFileScopeRepository::class);
        $files->expects(self::once())->method('streamLiveFilesByFolderPaths')
            ->willReturnCallback(static function (array $folders, callable $onFile): bool {
                foreach ([2 => 'a.mkv', 3 => 'a.en.srt', 4 => 'b.avi', 5 => 'b.en.srt'] as $id => $name) {
                    self::assertTrue($onFile($id, '/media/Show/' . $name), $name);
                }

                return true;
            });
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('isTitleOrBelowPath')->willReturn(true);

        $result = (new MixedEditSelectionResolver($files, $titles))->resolve(
            new Request('GET', '/edit', ['folder_paths' => ['/media/Show']]),
            'Edit Subtitles',
            EditFileLimit::videoFiles(2),
            true,
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([2, 3, 4, 5], $result->getValue());
    }

    /**
     * The Edit Tracks dialog opens as many files as the edits it launches may cover, so a whole
     * long series, such as the 1,417 episodes of a show, opens in one dialog.
     */
    public function testTheEditTracksDialogOpensAsManyFilesAsItsEditsMayCover(): void
    {
        self::assertSame(2_000, EditFileLimit::trackFiles()->max);
        self::assertSame(SettingsRegistry::TRACK_EDIT_LAUNCH_MAX_FILES, EditFileLimit::trackFiles()->max);
    }

    /**
     * A stand-in for a repository stream that visits each file of the list, as the repository
     * hands every live row it reads to the callback.
     *
     * @param array<int, string> $files File paths by id.
     * @return \Closure(array<mixed>, callable): bool
     */
    private static function visiting(array $files): \Closure
    {
        return static function (array $ids, callable $onFile) use ($files): bool {
            foreach ($files as $id => $path) {
                $onFile($id, $path);
            }

            return true;
        };
    }
}
