<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Export;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Connections\Tmdb\TmdbModule;
use App\Connections\Tvdb\TvdbModule;
use App\Core\Files\FileTransfer;
use App\Core\Models\Result;
use App\Library\Artwork\ArtworkExportOptions;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Metadata\ExportArtwork;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Artwork\ArtworkTest;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\TitleTagPolicyFixture;

/** Exercises the title task through real source resolution and disposable library files. */
final class ExportArtworkTest extends ArtworkTest
{
    public function testSchemaAndDefaults(): void
    {
        $definition = (new TaskRegistry())->forClass(ExportArtwork::class);
        self::assertNotNull($definition);
        self::assertSame('Write Artwork Files', $definition->getLabel());
        self::assertSame('write-artwork-files', $definition->handle());
        self::assertSame('metadata', $definition->getCategory());
        self::assertSame('fa-file-image', $definition->getIcon());
        self::assertTrue($definition->writesFiles());
        self::assertFalse($definition->mutatesFiles());
        self::assertSame(TaskResultProfile::Metadata, $definition->getResultProfile());
        self::assertSame(BatchMode::TITLE, $this->task()->getDefaultBatchMode());
        self::assertSame([
            'export_poster' => true, 'export_fanart' => false, 'export_banner' => false,
            'export_clearlogo' => false, 'export_square_art' => false, 'export_season_posters' => false,
            'artwork_source' => 'automatic', 'save_location' => 'title_folder', 'existing_files' => 'skip',
            'poster_name' => 'poster', 'album_cover_name' => 'cover', 'fanart_name' => 'fanart',
            'banner_name' => 'banner', 'clearlogo_name' => 'clearlogo', 'square_art_name' => 'squareArt',
            'season_poster_name' => 'Season{season:00}',
        ], $definition->getDefaultOptions());
        $schema = ExportArtwork::taskOptionsSchema();
        self::assertSame($schema, $definition->getOptionsSchema());
        self::assertSame(array_keys(ExportArtwork::DEFAULTS), array_column($schema, 'key'));
        self::assertCount(16, $schema);
        $fields = array_column($schema, null, 'key');
        self::assertSame(['Artwork', 'Source and Location', 'File Names'], array_values(array_unique(array_column($schema, 'heading'))));
        self::assertSame('checkbox', $fields['export_poster']['type']);
        self::assertSame('select', $fields['artwork_source']['type']);
        foreach (['poster_name', 'album_cover_name', 'fanart_name', 'banner_name', 'clearlogo_name', 'square_art_name', 'season_poster_name'] as $key) {
            self::assertTrue($fields[$key]['folded'] ?? false);
            self::assertSame('text', $fields[$key]['type']);
        }
        self::assertSame([
            ['value' => 'automatic', 'label' => 'Automatic'],
            ['value' => 'plex', 'label' => 'Plex', 'connections' => ['plex']],
            ['value' => 'jellyfin', 'label' => 'Jellyfin', 'connections' => ['jellyfin']],
            ['value' => 'emby', 'label' => 'Emby', 'connections' => ['emby']],
            ['value' => MetadataSource::SERVARR, 'label' => 'Media Manager', 'connections' => ['radarr', 'sonarr', 'lidarr']],
            ['value' => TvdbModule::TYPE, 'label' => 'TVDB', 'connections' => [TvdbModule::TYPE]],
            ['value' => TmdbModule::TYPE, 'label' => 'TMDB', 'connections' => [TmdbModule::TYPE]],
        ], $fields['artwork_source']['options'] ?? []);
        self::assertTrue($this->task()->prepareDiscovery()->isSuccess());
    }

    public function testPosterIsTheOnlyDefaultAndTheOutputBelongsToTheFirstFile(): void
    {
        $this->seedTitle();
        $this->link('plex', name: 'Living room');
        $a = $this->video('Part1.mkv');
        $b = $this->video('Part2.mkv', 2);
        [$first, $second] = $this->runTitle([$a, $b]);
        // The task reports by title, so each file of the title carries the export's outcome and
        // its summary, and the first holds the images the export wrote, which every other file
        // records by name, because a changed file needs evidence.
        self::assertTrue($first->changed);
        self::assertTrue($second->changed);
        self::assertSame(
            array_map(static fn(OutputFile $output): string => basename($output->path), $first->outputs),
            array_map(static fn(MetadataChangeFact $fact): string => $fact->detail, $second->metadataChanges),
        );
        self::assertSame($first->report?->summary, $second->report?->summary);
        self::assertSame([], $second->report?->details);
        self::assertCount(1, $first->outputs);
        self::assertSame(OutputKind::AddIndependent, $first->outputs[0]->kind);
        self::assertSame($this->title . '/poster.png', $first->outputs[0]->path);
        self::assertSame([], $second->outputs);
        self::assertSame(base64_decode(self::PNG), file_get_contents($this->title . '/poster.png'));
        self::assertCount(1, $this->requests);
        self::assertStringContainsString('Wrote poster.png from Living room, 1 × 1,', $this->report($first));
        self::assertStringNotContainsString('background', $this->report($first));
    }

    /**
     * A title whose only match is one TMDB found by searching its name writes no image, asks no
     * source for one, and says on every file that the match must be confirmed first and where.
     */
    public function testATitleMatchedOnlyBySearchWritesNoImage(): void
    {
        $this->seedTitle();
        $this->link('plex', name: 'Living room');
        $this->searchMatchHolds = new \Tests\Support\MetadataProvider\FixedSearchMatchHolds([1 => ['TMDB']]);
        $a = $this->video('Part1.mkv');
        $b = $this->video('Part2.mkv', 2);

        [$first, $second] = $this->runTitle([$a, $b]);

        foreach ([$first, $second] as $outcome) {
            self::assertFalse($outcome->changed);
            self::assertSame('The title\'s TMDB match must be confirmed first', $outcome->report?->summary);
            self::assertSame(\App\MetadataProvider\SearchMatchHolds::CONFIRM_WHERE, ($outcome->report->details[0] ?? null)?->text);
            self::assertSame([], $outcome->outputs);
        }
        self::assertFileDoesNotExist($this->title . '/poster.png');
        self::assertSame([], $this->requests);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function optionalKinds(): iterable
    {
        yield 'background' => ['export_fanart', 'fanart', 'art'];
        yield 'banner' => ['export_banner', 'banner', 'banner'];
        yield 'clear logo' => ['export_clearlogo', 'clearlogo', 'clearLogo'];
        yield 'square art' => ['export_square_art', 'squareArt', 'squareArt'];
    }

    #[DataProvider('optionalKinds')]
    public function testEachArtworkSwitchChangesTheExport(string $key, string $name, string $route): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['export_poster' => false, $key => true]);
        [$outcome] = $this->runTitle([$this->video()]);
        self::assertSame([$this->title . '/' . $name . '.png'], array_column($outcome->outputs, 'path'));
        self::assertStringEndsWith('/' . $route, $this->requests[0]);
        self::assertFileDoesNotExist($this->title . '/poster.png');
    }

    public function testTurningOffEveryKindLeavesTheTitleUnchanged(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['export_poster' => false]);
        [$outcome] = $this->runTitle([$this->video()]);
        self::assertFalse($outcome->changed);
        self::assertSame([], $this->requests);
        self::assertSame('No artwork files changed', $outcome->report?->summary);
    }

    /** @return iterable<string, array{string, string}> */
    public static function customNames(): iterable
    {
        yield 'poster' => ['poster_name', 'poster'];
        yield 'background' => ['fanart_name', 'fanart'];
        yield 'banner' => ['banner_name', 'banner'];
        yield 'clear logo' => ['clearlogo_name', 'clearlogo'];
        yield 'square' => ['square_art_name', 'square_art'];
    }

    #[DataProvider('customNames')]
    public function testEachNameOptionChangesTheWrittenFilename(string $nameKey, string $kindKey): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['export_poster' => false, 'export_' . $kindKey => true, $nameKey => 'CustomName']);
        [$outcome] = $this->runTitle([$this->video()]);
        self::assertSame($this->title . '/CustomName.png', $outcome->outputs[0]->path);
        self::assertTrue($outcome->changed);
    }

    public function testBesideFileModeWritesOneSetPerVideoAndIgnoresCompanions(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['save_location' => 'beside_file', 'export_fanart' => true, 'fanart_name' => 'background']);
        [$outcome] = $this->runTitle([$this->video('Movie part 1.mkv'), $this->video('Movie part 2.mp4', 2), $this->video('Movie.srt', 3)]);
        self::assertSame(['Movie part 1.png', 'Movie part 2.png', 'Movie part 1-background.png', 'Movie part 2-background.png'], array_map(static fn($output): string => basename($output->path), $outcome->outputs));
        self::assertCount(2, $this->requests);
    }

    public function testAMovieAtTitleDepthAutomaticallyUsesBesideFileNames(): void
    {
        $path = $this->root . '/Flat Movie.mkv';
        file_put_contents($path, 'video');
        $this->title = $path;
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['export_fanart' => true]);
        [$outcome] = $this->runTitle([new TaskRunFile($path)]);
        self::assertFileExists($this->root . '/Flat Movie.png');
        self::assertFileExists($this->root . '/Flat Movie-fanart.png');
        self::assertSame([OutputKind::Add, OutputKind::Add], array_column($outcome->outputs, 'kind'));
        self::assertStringContainsString('no title folder of its own', $this->report($outcome));
    }

    public function testSeriesWithBesideFileModeUsesTheTitleFolder(): void
    {
        $this->seedTitle(MediaKind::Series);
        $this->link('plex');
        $this->options->initialize(['save_location' => 'beside_file']);
        [$outcome] = $this->runTitle([$this->video('Season 01/E01.mkv')]);
        self::assertSame($this->title . '/poster.png', $outcome->outputs[0]->path);
        self::assertFileDoesNotExist($this->title . '/Season 01/E01.png');
    }

    public function testAnAlbumUsesTheAlbumCoverNameAndIgnoresAllOtherKinds(): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->link('lidarr');
        $this->options->initialize(['export_fanart' => true, 'export_banner' => true, 'export_clearlogo' => true, 'export_square_art' => true, 'export_season_posters' => true, 'album_cover_name' => 'folder', 'save_location' => 'beside_file']);
        [$outcome] = $this->runTitle([$this->video('Track.flac')]);
        self::assertSame($this->title . '/folder.png', $outcome->outputs[0]->path);
        self::assertCount(1, $outcome->outputs);
        self::assertSame(['http://lidarr.test/api/v1/MediaCover/Album/50/cover.jpg'], $this->requests);
        self::assertStringNotContainsString('season', strtolower($this->report($outcome)));
        self::assertStringNotContainsString('banner', $this->report($outcome));
    }

    public function testAMissingAlbumCoverIsNamedAsOne(): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->link('lidarr');
        $this->options->initialize(['artwork_source' => MetadataSource::SERVARR]);
        $this->response = static fn(string $url): array => self::http(404);
        [$outcome] = $this->runTitle([$this->video('Track.flac')]);
        self::assertFalse($outcome->changed);
        self::assertStringContainsString('Media manager has no album cover', $this->report($outcome));
    }

    public function testSkipKeepsAnExistingPngBeforeFetchingAJpeg(): void
    {
        $this->seedTitle();
        $this->link('plex');
        file_put_contents($this->title . '/poster.png', 'old');
        [$outcome] = $this->runTitle([$this->video()]);
        self::assertFalse($outcome->changed);
        self::assertSame([], $this->requests);
        self::assertSame('old', file_get_contents($this->title . '/poster.png'));
        self::assertStringContainsString('Kept the existing poster.png', $this->report($outcome));
    }

    public function testReplaceTrashesTheImageOfTheSameName(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['existing_files' => 'replace']);
        file_put_contents($this->title . '/poster.png', 'old');
        $video = $this->video();
        [$outcome] = $this->runTitle([$video]);
        self::assertTrue($outcome->changed);
        self::assertStringContainsString('Replaced poster.png from Plex', $this->report($outcome));
        self::assertSame(base64_decode(self::PNG), file_get_contents($this->title . '/poster.png'));
        self::assertSame('old', file_get_contents($this->root . '/trash/poster.png.trashed'));
        // The new image holds the path, so nothing declares the path consumed, and the item records the copy.
        self::assertSame([OutputKind::AddIndependent], array_column($outcome->outputs, 'kind'));
        self::assertSame([[
            'role' => 'replaced', 'filename' => $this->root . '/trash/poster.png.trashed', 'track' => null,
            'original_path' => $this->title . '/poster.png', 'track_info' => null,
        ]], $video->getItemDataValue('__trash_files'));
    }

    /** A policy keeps the image Replace would trash, and the report names it. */
    public function testAProtectedImageIsKept(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['existing_files' => 'replace']);
        file_put_contents($this->title . '/poster.png', 'old');
        $fixture = new TitleTagPolicyFixture();
        $fixture->protect($this->title . '/poster.png', 'protect_destructive');
        $this->titleTagPolicies = $fixture->service;

        [$outcome] = $this->runTitle([$this->video()]);

        self::assertFalse($outcome->changed);
        self::assertSame('old', file_get_contents($this->title . '/poster.png'));
        self::assertStringContainsString('Kept the existing poster.png, protected by the safety policy "Keep it"', $this->report($outcome));
    }

    public function testReplaceWithAnotherExtensionTrashesThePreviousFile(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['existing_files' => 'replace']);
        file_put_contents($this->title . '/poster.jpg', 'old');
        [$outcome] = $this->runTitle([$this->video()]);
        self::assertTrue($outcome->changed);
        self::assertFileDoesNotExist($this->title . '/poster.jpg');
        self::assertSame('old', file_get_contents($this->root . '/trash/poster.jpg.trashed'));
        self::assertSame([OutputKind::AddIndependent, OutputKind::TrashConsumed], array_column($outcome->outputs, 'kind'));
        self::assertSame($this->root . '/trash/poster.jpg.trashed', $outcome->outputs[1]->trashPath);
        self::assertStringContainsString('Replaced poster.jpg with poster.png from Plex', $this->report($outcome));
    }

    /** @return iterable<string, array{bool}> */
    public static function equalBytes(): iterable
    {
        yield 'equal' => [true];
        yield 'different' => [false];
    }

    #[DataProvider('equalBytes')]
    public function testReplaceWhenDifferentComparesBytes(bool $equal): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['existing_files' => 'different']);
        file_put_contents($this->title . '/poster.png', $equal ? base64_decode(self::PNG) : 'old');
        [$outcome] = $this->runTitle([$this->video()]);
        self::assertSame(!$equal, $outcome->changed);
        self::assertSame($equal ? [] : [$this->title . '/poster.png'], array_column($outcome->outputs, 'path'));
        self::assertStringContainsString($equal ? 'because it is the same image' : 'Replaced poster.png', $this->report($outcome));
    }

    public function testTrashFailureLeavesTheOldFileAndWritesNothing(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['existing_files' => 'replace']);
        file_put_contents($this->title . '/poster.jpg', 'old');
        [$outcome] = $this->runTitle([$this->video()], trashFailure: true);
        self::assertTrue($outcome->isFailed());
        self::assertFalse($outcome->changed);
        self::assertSame([], $outcome->outputs);
        self::assertSame('old', file_get_contents($this->title . '/poster.jpg'));
        self::assertFileDoesNotExist($this->title . '/poster.png');
        self::assertStringContainsString('Trash unavailable', $this->report($outcome));
    }

    public function testWriteFailureFailsTheTitleAndKeepsTheCause(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->method('createDirectory')->willReturn(Result::successWithArray([]));
        $transfer->expects(self::once())->method('writeFile')->willReturn(Result::fileSystemFailure('Disk is full'));
        [$outcome] = $this->runTitle([$this->video()], transfer: $transfer);
        self::assertTrue($outcome->isFailed());
        self::assertStringContainsString('Disk is full', $this->report($outcome));
        self::assertSame([], $outcome->outputs);
    }

    /** A folder that cannot be written keeps its image, and the result says what the system refused. */
    public function testAFolderThatCannotBeWrittenKeepsItsImageAndSaysWhy(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['existing_files' => 'replace']);
        file_put_contents($this->title . '/poster.jpg', 'old');
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->method('createDirectory')->willReturn(Result::fileSystemFailure('Could not create the work folder, because the system refused it: Permission denied.'));
        $transfer->expects(self::never())->method('writeFile');
        $transfer->expects(self::never())->method('move');
        [$outcome] = $this->runTitle([$this->video()], transfer: $transfer);
        self::assertTrue($outcome->isFailed());
        self::assertSame('old', file_get_contents($this->title . '/poster.jpg'));
        self::assertStringContainsString('Could not write poster.png: Could not create the work folder, because the system refused it: Permission denied', $this->report($outcome));
    }

    /** Replace writes the new image first, so a failed write leaves the old one at its name. */
    public function testAFailedWriteLeavesTheImageItWouldReplace(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['existing_files' => 'replace']);
        file_put_contents($this->title . '/poster.jpg', 'old');
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->method('createDirectory')->willReturn(Result::successWithArray([]));
        $transfer->expects(self::once())->method('writeFile')->willReturn(Result::fileSystemFailure('Disk is full'));
        $transfer->expects(self::never())->method('move');
        $transfer->expects(self::never())->method('rename');
        [$outcome] = $this->runTitle([$this->video()], transfer: $transfer);
        self::assertTrue($outcome->isFailed());
        self::assertSame('old', file_get_contents($this->title . '/poster.jpg'));
        self::assertStringContainsString('Disk is full', $this->report($outcome));
    }

    /** A new image that cannot be moved into place puts the trashed one back at its name. */
    public function testAFailedInstallPutsTheTrashedImageBack(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['existing_files' => 'replace']);
        file_put_contents($this->title . '/poster.jpg', 'old');
        $moves = [];
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->method('createDirectory')->willReturn(Result::successWithArray([]));
        $transfer->method('writeFile')->willReturn(Result::successWithArray([]));
        $transfer->expects(self::exactly(2))->method('move')->willReturnCallback(
            static function (string $from, string $to) use (&$moves): Result {
                $moves[] = [basename($from), basename($to)];
                return Result::successWithArray([]);
            },
        );
        $transfer->expects(self::once())->method('rename')->willReturn(Result::fileSystemFailure('Rename refused'));
        [$outcome] = $this->runTitle([$this->video()], transfer: $transfer);
        self::assertTrue($outcome->isFailed());
        self::assertSame('poster.jpg', $moves[0][0], 'the old image goes to the trash');
        self::assertSame(['poster.jpg', $moves[0][1]], [$moves[1][1], $moves[1][0]], 'and comes back from it');
        self::assertStringContainsString('Rename refused', $this->report($outcome));
    }

    /** A trash move that fails leaves the old image at its name, and the new one is never moved in. */
    public function testATrashMoveFailureNeverInstallsTheNewArtwork(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['existing_files' => 'replace']);
        file_put_contents($this->title . '/poster.jpg', 'old');
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->method('createDirectory')->willReturn(Result::successWithArray([]));
        $transfer->expects(self::once())->method('writeFile')->willReturn(Result::successWithArray([]));
        $transfer->expects(self::once())->method('move')->willReturn(Result::fileSystemFailure('Move refused'));
        $transfer->expects(self::never())->method('rename');
        [$outcome] = $this->runTitle([$this->video()], transfer: $transfer);
        self::assertTrue($outcome->isFailed());
        self::assertSame('old', file_get_contents($this->title . '/poster.jpg'));
        self::assertSame([], $outcome->outputs);
        self::assertStringContainsString('Move refused', $this->report($outcome));
    }

    public function testAJpegExportUsesJpgRegardlessOfTheHeader(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->response = static fn(string $url): array => self::http(200, base64_decode(self::JPEG), 'image/png');
        [$outcome] = $this->runTitle([$this->video()]);
        self::assertSame($this->title . '/poster.jpg', $outcome->outputs[0]->path);
        self::assertSame(base64_decode(self::JPEG), file_get_contents($this->title . '/poster.jpg'));
    }

    public function testLongNameRefusalLeavesExistingArtAndKeepsTheExactArtworkName(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['existing_files' => 'replace']);
        $this->namePolicy = FixedLongNameConfig::policy('fit_windows_paths', 1);
        file_put_contents($this->title . '/poster.jpg', 'old');
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->expects(self::never())->method('createDirectory');
        $transfer->expects(self::never())->method('move');
        $transfer->expects(self::never())->method('writeFile');
        [$outcome] = $this->runTitle([$this->video()], transfer: $transfer);
        self::assertTrue($outcome->isFailed());
        self::assertSame('old', file_get_contents($this->title . '/poster.jpg'));
        self::assertSame([], $outcome->outputs);
        self::assertStringContainsString('The name poster.png cannot be written', $this->report($outcome));
    }

    public function testDryRunWritesAndTrashesNothing(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['existing_files' => 'replace']);
        file_put_contents($this->title . '/poster.jpg', 'old');
        [$outcome] = $this->runTitle([$this->video()], dryRun: true);
        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->changed);
        self::assertSame([], $outcome->outputs);
        self::assertSame('old', file_get_contents($this->title . '/poster.jpg'));
        self::assertFileDoesNotExist($this->title . '/poster.png');
        self::assertDirectoryDoesNotExist($this->root . '/trash');
        self::assertStringContainsString('Would replace poster.jpg with poster.png from Plex', $this->report($outcome));
    }

    public function testAFailedTitleFailsEachOfItsFiles(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['existing_files' => 'replace']);
        file_put_contents($this->title . '/poster.jpg', 'old');
        [$first, $second] = $this->runTitle([$this->video('Part1.mkv'), $this->video('Part2.mkv', 2)], trashFailure: true);
        self::assertTrue($first->isFailed());
        self::assertTrue($second->isFailed());
        self::assertSame('Could not write all the artwork', $second->report?->summary);
    }

    public function testADryRunSaysEachFileOfTheTitleWouldChange(): void
    {
        $this->seedTitle();
        $this->link('plex');
        [$first, $second] = $this->runTitle([$this->video('Part1.mkv'), $this->video('Part2.mkv', 2)], dryRun: true);
        self::assertTrue($first->wouldChange);
        self::assertTrue($second->wouldChange);
        self::assertSame('Would save artwork images', $second->report?->summary);
    }

    public function testDryRunNamesAWriteWhenNoArtworkExists(): void
    {
        $this->seedTitle();
        $this->link('plex');
        [$outcome] = $this->runTitle([$this->video()], dryRun: true);
        self::assertTrue($outcome->wouldChange);
        self::assertFileDoesNotExist($this->title . '/poster.png');
        self::assertStringContainsString('Would write poster.png from Plex', $this->report($outcome));
    }

    public function testBesideFileModeSkipsVideosInExtrasFolders(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['save_location' => 'beside_file']);
        [$outcome] = $this->runTitle([$this->video('Movie.mkv'), $this->video('Featurettes/Making Of.mkv', 2)]);
        self::assertSame([$this->title . '/Movie.png'], array_map(static fn($output): string => $output->path, $outcome->outputs));
        self::assertFileDoesNotExist($this->title . '/Featurettes/Making Of.png');
    }

    public function testBesideFileModeSkipsASuffixExtraAndADiscClipButNotAVersionInAFolder(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->options->initialize(['save_location' => 'beside_file']);
        [$outcome] = $this->runTitle([
            $this->video('Movie.mkv'),
            $this->video('Movie-trailer.mkv', 2),
            $this->video('BDMV/STREAM/00800.m2ts', 3),
            $this->video('4K/Movie.mkv', 4),
        ]);
        self::assertSame(
            [$this->title . '/Movie.png', $this->title . '/4K/Movie.png'],
            array_map(static fn($output): string => $output->path, $outcome->outputs),
        );
    }

    public function testASeriesAtTitleDepthSavesNothing(): void
    {
        $path = $this->root . '/Loose Episode S01E01.mkv';
        file_put_contents($path, 'video');
        $this->title = $path;
        $this->seedTitle(MediaKind::Series);
        $this->link('plex');
        [$outcome] = $this->runTitle([new TaskRunFile($path)]);
        self::assertFalse($outcome->changed);
        self::assertSame([], $this->requests);
        self::assertSame([], $outcome->outputs);
        self::assertStringContainsString('The title has no folder of its own', $this->report($outcome));
    }

    public function testAServarrAuthRetryThatServesTheImageReportsNoError(): void
    {
        $this->seedTitle();
        $this->link('sonarr', name: 'Sonarr');
        $this->response = static fn(string $url): array => str_contains($url, 'apikey=') ? self::http(200, base64_decode(self::PNG)) : self::http(401);
        [$outcome] = $this->runTitle([$this->video()]);
        self::assertTrue($outcome->changed);
        self::assertStringContainsString('Wrote poster.png from Sonarr', $this->report($outcome));
        self::assertStringNotContainsString('HTTP 401', $this->report($outcome));
    }

    public function testMissingArtIsUnchangedWithAnExplanation(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->response = static fn(string $url): array => self::http(404);
        [$outcome] = $this->runTitle([$this->video()]);
        self::assertFalse($outcome->changed);
        self::assertFalse($outcome->isFailed());
        self::assertStringContainsString('No poster on any source', $this->report($outcome));
    }

    public function testANamedSourceNeverFallsBack(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->link('jellyfin', 2);
        $this->options->initialize(['artwork_source' => 'plex', 'export_poster' => false, 'export_clearlogo' => true]);
        $this->response = static fn(string $url): array => str_contains($url, 'plex') ? self::http(404) : self::http(200, base64_decode(self::PNG));
        [$outcome] = $this->runTitle([$this->video()]);
        self::assertFalse($outcome->changed);
        self::assertSame(['http://plex.test/library/metadata/50/clearLogo'], $this->requests);
        self::assertStringContainsString('Plex has no clear logo', $this->report($outcome));
    }

    public function testSourceErrorsAreNamedAndTheNextSourceCanStillWrite(): void
    {
        $this->seedTitle();
        $this->link('plex', name: 'Broken source');
        $this->link('jellyfin', 2, name: 'Backup source');
        $this->response = static fn(string $url): array => str_contains($url, 'plex') ? self::http(503) : self::http(200, base64_decode(self::PNG));
        [$outcome] = $this->runTitle([$this->video()]);
        self::assertTrue($outcome->changed);
        self::assertFalse($outcome->isFailed());
        self::assertStringContainsString('Broken source: Artwork request returned HTTP 503', $this->report($outcome));
        self::assertStringContainsString('Wrote poster.png from Backup source', $this->report($outcome));
    }

    public function testWebpIsReportedAndNotWritten(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->response = static fn(string $url): array => self::http(200, base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEADsD+JaQAA3AAAAAA'), 'image/webp');
        [$outcome] = $this->runTitle([$this->video()]);
        self::assertFalse($outcome->changed);
        self::assertSame([], $outcome->outputs);
        self::assertStringContainsString('WebP from Plex was not written, because Plex cannot read it', $this->report($outcome));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function seasonLocations(): iterable
    {
        yield 'season folder' => ['Season 02/E01.mkv', true];
        yield 'flat season' => ['E01.mkv', false];
    }

    #[DataProvider('seasonLocations')]
    public function testSeasonArtUsesThePrimaryEntryAndRequiresASeasonFolder(string $fileName, bool $inFolder): void
    {
        $this->seedSeason(2);
        $this->options->initialize(['export_poster' => false, 'export_season_posters' => true]);
        [$outcome] = $this->runTitle([$this->video($fileName)]);
        self::assertSame($inFolder, $outcome->changed);
        if ($inFolder) {
            self::assertSame($this->title . '/Season 02/Season02.png', $outcome->outputs[0]->path);
            self::assertSame(['http://plex.test/library/metadata/700/thumb'], $this->requests);
            self::assertStringContainsString('Season 2: Wrote Season02.png from Plex', $this->report($outcome));
        } else {
            self::assertSame([], $this->requests);
            self::assertStringContainsString('only inside a season folder', $this->report($outcome));
        }
    }

    public function testSeasonTemplateAndSpecialsNames(): void
    {
        $this->seedSeason(2);
        $this->options->initialize(['export_poster' => false, 'export_season_posters' => true, 'season_poster_name' => 'S{season}-{season:00}']);
        [$outcome] = $this->runTitle([$this->video('Season 02/E01.mkv')]);
        self::assertSame($this->title . '/Season 02/S2-02.png', $outcome->outputs[0]->path);
        $this->db->exec('UPDATE media_volumes SET number = 0');
        [$special] = $this->runTitle([$this->video('Specials/E01.mkv')]);
        self::assertSame($this->title . '/Specials/season-specials-poster.png', $special->outputs[0]->path);
    }

    public function testMediaManagerReportsThatItHoldsNoSeasonArt(): void
    {
        $this->seedSeason(2);
        $this->options->initialize(['export_poster' => false, 'export_season_posters' => true, 'artwork_source' => MetadataSource::SERVARR]);
        [$outcome] = $this->runTitle([$this->video('Season 02/E01.mkv')]);
        self::assertFalse($outcome->changed);
        self::assertSame([], $this->requests);
        self::assertStringContainsString('Media managers have no season posters', $this->report($outcome));
    }

    public function testSeasonSwitchOffDoesNotReadOrWriteASeasonPoster(): void
    {
        $this->seedSeason(2);
        $this->options->initialize(['export_poster' => false]);
        [$outcome] = $this->runTitle([$this->video('Season 02/E01.mkv')]);
        self::assertSame([], $this->requests);
        self::assertSame([], $outcome->outputs);
    }

    public function testAReusedTaskReadsTheNextRunsOptionsAndClearsThePreviousTitle(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $task = $this->task();
        $first = $this->video();
        $this->begin($task, [$first]);
        $result = $task->processItem($first);
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->changed);
        $this->options->initialize(['export_poster' => false]);
        $this->begin($task, [$first]);
        $result = $task->processItem($first);
        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->changed);
        self::assertSame([], $result->getValue()->outputs);
        $this->begin($task, []);
        $result = $task->processItem($first);
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->isSkipped());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidNames(): iterable
    {
        foreach (['', 'a/b', 'a\\b', 'a:b', 'a*b', 'a?b', 'a"b', 'a<b', 'a>b', 'a|b', "a\x00b", "a\nb", 'name.', 'name ', 'poster.jpg', 'poster.JPEG', 'cover.png', 'poster.tbn', 'poster.webp', 'CON', 'NUL.txt', 'LPT1', 'bad{token}'] as $name) {
            yield 'name-' . bin2hex($name) => [$name];
        }
    }

    #[DataProvider('invalidNames')]
    public function testInvalidNamesAreRefusedWithTheOptionLabel(string $name): void
    {
        $this->options->initialize(['poster_name' => $name]);
        $result = $this->task()->prepareDiscovery();
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Poster Filename', $result->getMessage());
        self::assertSame([], $this->requests);
    }

    public function testSeasonTemplateRefusesUnknownTokensAndFormats(): void
    {
        foreach (['Season{episode}', 'Season{season:000}', '{season:00}/poster'] as $name) {
            self::assertTrue(ArtworkExportOptions::validateName('Season Poster Filename', $name, true)->isFailure());
        }
    }

    public function testEveryDefaultNameIsAccepted(): void
    {
        foreach (ExportArtwork::OPTIONS_SCHEMA as $field) {
            if ($field['type'] !== 'text') {
                continue;
            }
            self::assertTrue(ArtworkExportOptions::validateName($field['label'], ExportArtwork::DEFAULTS[$field['key']], $field['key'] === 'season_poster_name')->isSuccess());
        }
    }

    private function seedSeason(int $number): void
    {
        $this->seedTitle(MediaKind::Series);
        $this->link('plex');
        self::assertTrue($this->db->exec('INSERT INTO media_files (id, media_item_id) VALUES (1, 10)'));
        self::assertTrue($this->db->exec('INSERT INTO media_entry_items VALUES (10, 20, 1)'));
        self::assertTrue($this->db->exec('INSERT INTO media_entries (id, media_volume_id, number) VALUES (20, 30, 1)'));
        $statement = $this->db->prepare('INSERT INTO media_volumes (id, number) VALUES (30, :number)');
        self::assertNotFalse($statement);
        $statement->bindValue(':number', $number, SQLITE3_INTEGER);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $result->finalize();
        $statement->close();
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_volumes (id, media_volume_id, remote_id, connection_id, service) VALUES (1, 30, '700', 1, 'plex')"));
    }

    /**
     * @param list<TaskRunFile> $files
     * @return list<ProcessOutcome>
     */
    private function runTitle(array $files, bool $dryRun = false, ?FileTransfer $transfer = null, bool $trashFailure = false): array
    {
        $task = $this->task($dryRun, $transfer, $trashFailure);
        $prepared = $task->prepareDiscovery();
        self::assertTrue($prepared->isSuccess(), $prepared->getMessage());
        $this->begin($task, $files);
        $outcomes = [];
        foreach ($files as $file) {
            $result = $task->processItem($file);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $outcomes[] = $result->getValue();
        }
        return $outcomes;
    }

    /** @param list<TaskRunFile> $files */
    private function begin(ExportArtwork $task, array $files): void
    {
        new \ReflectionMethod($task, 'beforeBatch')->invoke($task, new BatchContext($files));
    }

    private function report(ProcessOutcome $outcome): string
    {
        self::assertNotNull($outcome->report);
        return $outcome->report->toLogLine();
    }
}
