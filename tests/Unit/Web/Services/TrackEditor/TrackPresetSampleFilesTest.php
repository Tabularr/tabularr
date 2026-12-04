<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\Web\Models\GeneralSearchResult;
use App\Web\Repositories\GeneralSearchRepository;
use App\Web\Repositories\TrackPresetSampleFileRepository;
use App\Web\Services\TrackEditor\TrackPresetSampleFiles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;

/**
 * The files the result panel can show: the remembered sample file, a picked one, the hits of a
 * library search, and the files of Edit tracks.
 */
#[AllowMockObjectsWithoutExpectations]
final class TrackPresetSampleFilesTest extends TestCase
{
    private const string PATH = '/media/Series/Black Cat (2005)/Season 01/Black Cat - S01E01.mkv';

    private TrackPresetSampleFileRepository&Stub $sampleFileRepository;
    private GeneralSearchRepository&Stub $generalSearchRepository;
    private MediaFileRepository&Stub $mediaFileRepository;
    private AppSettingsRepository&MockObject $appSettingsRepository;
    private Config&Stub $config;

    protected function setUp(): void
    {
        $this->sampleFileRepository = self::createStub(TrackPresetSampleFileRepository::class);
        $this->generalSearchRepository = self::createStub(GeneralSearchRepository::class);
        $this->mediaFileRepository = self::createStub(MediaFileRepository::class);
        $this->appSettingsRepository = $this->createMock(AppSettingsRepository::class);
        $this->config = self::createStub(Config::class);
    }

    public function testTheSettingKeyIsDeclaredWithNoFileByDefault(): void
    {
        self::assertSame('', SettingsRegistry::defaultFor(TrackPresetSampleFiles::SETTING_KEY));
    }

    public function testTheRememberedPathResolvesToItsFile(): void
    {
        $this->config->method('settingString')->willReturn(self::PATH);
        $this->sampleFileRepository->method('fileAtPath')->willReturn(['id' => 42, 'path' => self::PATH]);

        self::assertSame(['id' => 42, 'name' => 'Black Cat - S01E01.mkv'], $this->files()->remembered());
    }

    public function testNothingIsRememberedWhenTheSettingIsBlankOrTheFileNoLongerQualifies(): void
    {
        $this->config->method('settingString')->willReturnOnConsecutiveCalls('', self::PATH);
        $this->sampleFileRepository->method('fileAtPath')->willReturn(null);

        self::assertNull($this->files()->remembered());
        self::assertNull($this->files()->remembered());
    }

    /** The path is stored rather than the id, so a restored library still finds the file. */
    public function testAPickedFileIsRememberedByItsPath(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(
            FileLookup::found(new MediaFile(42, 10, 1, self::PATH, 'Black Cat - S01E01.mkv', 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'ja')),
        );
        $this->sampleFileRepository->method('fileAtPath')->willReturn(['id' => 42, 'path' => self::PATH]);
        $this->appSettingsRepository->expects(self::once())->method('upsertRaw')
            ->with(TrackPresetSampleFiles::SETTING_KEY, self::PATH)
            ->willReturn(Result::successWithBool(true));

        self::assertSame(['id' => 42, 'name' => 'Black Cat - S01E01.mkv'], $this->files()->remember(42));
    }

    public function testAPickThatDoesNotQualifyIsNotRemembered(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $this->appSettingsRepository->expects(self::never())->method('upsertRaw');

        self::assertNull($this->files()->remember(42));
    }

    public function testASearchHitStandsForItsFirstFileAndHitsWithoutOneAreLeftOut(): void
    {
        $this->generalSearchRepository->method('search')->willReturn(Result::successWithArray(['items' => [
            $this->hit('series', 7, 70, 'Black Cat', 2005),
            $this->hit('episode', 8, 80, 'The Solitary Cat'),
            $this->hit('movie', 9, 90, 'Black Cat, White Cat', 1998),
        ], 'has_more' => false, 'stopped' => false, 'close_search' => false]));
        $this->sampleFileRepository->method('firstFileOfTitle')->willReturnCallback(
            static fn(int $titleId): ?array => $titleId === 70 ? ['id' => 42, 'path' => self::PATH] : null,
        );
        $this->sampleFileRepository->method('firstFileOfEntry')->willReturn(['id' => 42, 'path' => self::PATH]);

        self::assertSame(
            [['id' => 42, 'name' => 'Black Cat - S01E01.mkv', 'title' => 'Black Cat (2005)']],
            $this->files()->search('  black cat '),
            'The episode hit names the same file as the series and is shown once.',
        );
    }

    /** A misspelled search takes the close matches, and one that found a title does not. */
    public function testASearchThatFindsNothingTakesTheCloseMatches(): void
    {
        $found = [];
        $this->generalSearchRepository->method('search')->willReturnCallback(static function () use (&$found): Result {
            return Result::successWithArray(['items' => $found, 'has_more' => false, 'stopped' => false, 'close_search' => true]);
        });
        $this->generalSearchRepository->method('searchClose')->willReturn(Result::successWithArray(['items' => [$this->hit('series', 7, 70, 'Black Cat', 2005)]]));
        $this->sampleFileRepository->method('firstFileOfTitle')->willReturnCallback(
            static fn(int $id): array => ['id' => $id, 'path' => "/m/{$id}.mkv"],
        );

        self::assertSame([70], array_column($this->files()->search('blakc cat'), 'id'));

        $found = [$this->hit('series', 8, 80, 'Blakc Catalog')];
        self::assertSame([80], array_column($this->files()->search('blakc cat'), 'id'));
    }

    public function testABlankSearchFindsNothing(): void
    {
        self::assertSame([], $this->files()->search('  '));
    }

    /** Missing and duplicate hits must not hide the distinct files that follow them. */
    public function testSearchContinuesThroughMissingAndDuplicateHitsOfEveryType(): void
    {
        $this->generalSearchRepository->method('search')->willReturn(Result::successWithArray(['items' => [
            $this->hit('movie', 1, 10, 'Missing'),
            $this->hit('series', 2, 20, 'Series'),
            $this->hit('episode', 3, 20, 'Duplicate'),
            $this->hit('movie', 4, 40, 'Film'),
            $this->hit('episode', 5, 50, 'Episode'),
        ], 'has_more' => false, 'stopped' => false, 'close_search' => false]));
        $this->sampleFileRepository->method('firstFileOfTitle')->willReturnCallback(
            static fn(int $id): ?array => match ($id) {
                20 => ['id' => 200, 'path' => '/m/series.mkv'],
                40 => ['id' => 400, 'path' => '/m/film.mkv'],
                default => null,
            },
        );
        $this->sampleFileRepository->method('firstFileOfEntry')->willReturnCallback(
            static fn(int $id): array => $id === 3 ? ['id' => 200, 'path' => '/m/series.mkv'] : ['id' => 500, 'path' => '/m/episode.mkv'],
        );

        self::assertSame([
            ['id' => 200, 'name' => 'series.mkv', 'title' => 'Series'],
            ['id' => 400, 'name' => 'film.mkv', 'title' => 'Film'],
            ['id' => 500, 'name' => 'episode.mkv', 'title' => 'Episode'],
        ], $this->files()->search('series'));
    }

    public function testTheFilesOfEditTracksKeepTheirOrderAndDropTheOnesNoLongerLive(): void
    {
        $this->mediaFileRepository->method('findLiveFilePathsByIds')->willReturn(Result::successWithArray([3 => '/m/b.mkv', 1 => '/m/a.mkv']));

        self::assertSame(
            [['id' => 3, 'name' => 'b.mkv'], ['id' => 1, 'name' => 'a.mkv']],
            $this->files()->files([3, 2, 1]),
        );
    }

    private function hit(string $type, int $entityId, int $titleId, string $title, ?int $year = null): GeneralSearchResult
    {
        return new GeneralSearchResult(
            entityType: $type,
            entityId: $entityId,
            mediaTitleId: $titleId,
            title: $title,
            parentTitle: '',
            artist: '',
            titlePath: '',
            releaseYear: $year,
            tvdbId: null,
            tmdbId: null,
            imdbId: null,
            volumeNumber: null,
            entryNumber: null,
        );
    }

    private function files(): TrackPresetSampleFiles
    {
        return new TrackPresetSampleFiles(
            $this->sampleFileRepository,
            $this->generalSearchRepository,
            $this->mediaFileRepository,
            $this->appSettingsRepository,
            $this->config,
            self::createStub(ResultHandler::class),
        );
    }
}
