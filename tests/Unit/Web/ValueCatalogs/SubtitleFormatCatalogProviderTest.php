<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\ValueCatalog;
use App\Web\Repositories\FileExtensionCountRepository;
use App\Web\Repositories\TrackValueCountRepository;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\SubtitleFormatCatalogProvider;
use PHPUnit\Framework\TestCase;

final class SubtitleFormatCatalogProviderTest extends TestCase
{
    public function testTheEntriesAreTheSidecarExtensionsWithTheirFormatNames(): void
    {
        $provider = $this->provider(Result::successWithArray([]), Result::successWithArray([]));
        $entries = array_map(static fn(CatalogEntry $entry): array => [$entry->value, $entry->label], $provider->supplied());

        self::assertSame(ValueCatalog::SubtitleFormat, $provider->catalog());
        self::assertSame(['srt', 'SubRip'], $entries[0]);
        self::assertContains(['sup', 'PGS'], $entries);
    }

    public function testEmbeddedTracksCountUnderTheirResolvedExtensionBesideSidecarFiles(): void
    {
        $provider = $this->provider(
            Result::successWithArray([
                ['codec_id' => 'S_TEXT/ASS', 'format' => 'ASS', 'tracks' => 50],
                ['codec_id' => 'S_HDMV/PGS', 'format' => 'PGS', 'tracks' => 30],
                ['codec_id' => 'S_TEXT/UTF8', 'format' => 'UTF-8', 'tracks' => 20],
                ['codec_id' => '', 'format' => 'EIA-608', 'tracks' => 99],
            ]),
            Result::successWithArray([
                ['extension' => 'mkv', 'files' => 900],
                ['extension' => 'srt', 'files' => 40],
            ]),
        );

        self::assertSame(['srt', 'ass', 'sup'], $provider->library()->getValue());
    }

    public function testTwoPairsResolvingToOneExtensionAddUp(): void
    {
        $provider = $this->provider(
            Result::successWithArray([
                ['codec_id' => 'S_TEXT/ASS', 'format' => 'ASS', 'tracks' => 50],
                ['codec_id' => 'S_HDMV/PGS', 'format' => 'PGS', 'tracks' => 30],
                ['codec_id' => 'S_HDMV/PGS', 'format' => 'PGS', 'tracks' => 25],
            ]),
            Result::successWithArray([]),
        );

        self::assertSame(['sup', 'ass'], $provider->library()->getValue());
    }

    public function testAFailedReadIsTheLibraryResult(): void
    {
        $provider = $this->provider(Result::successWithArray([]), Result::databaseFailure('locked'));

        self::assertTrue($provider->library()->isFailure());
    }

    public function testEqualEmbeddedAndSidecarCountsKeepTheFirstExtensionFirst(): void
    {
        $provider = $this->provider(
            Result::successWithArray([['codec_id' => 'S_TEXT/ASS', 'format' => 'ASS', 'tracks' => 5]]),
            Result::successWithArray([['extension' => 'srt', 'files' => 5]]),
        );

        $result = $provider->library();

        self::assertTrue($result->isSuccess());
        self::assertSame(['ass', 'srt'], $result->getValue());
    }

    public function testOneMoreSidecarFileRanksAheadOfEmbeddedTracks(): void
    {
        $provider = $this->provider(
            Result::successWithArray([['codec_id' => 'S_TEXT/ASS', 'format' => 'ASS', 'tracks' => 5]]),
            Result::successWithArray([['extension' => 'srt', 'files' => 6]]),
        );

        $result = $provider->library();

        self::assertTrue($result->isSuccess());
        self::assertSame(['srt', 'ass'], $result->getValue());
    }

    public function testAnEmbeddedReadFailureReturnsBeforeReadingSidecarFiles(): void
    {
        $failure = Result::databaseFailure('embedded tracks unavailable');
        $tracks = self::createStub(TrackValueCountRepository::class);
        $tracks->method('subtitleCodecs')->willReturn($failure);
        $files = $this->createMock(FileExtensionCountRepository::class);
        $files->expects(self::never())->method('extensions');
        $provider = new SubtitleFormatCatalogProvider($tracks, $files);

        $result = $provider->library();

        self::assertTrue($result->isFailure());
        self::assertSame($failure, $result);
    }

    /**
     * @param Result<list<array{codec_id: string, format: string, tracks: int}>> $codecs
     * @param Result<list<array{extension: string, files: int}>> $files
     */
    private function provider(Result $codecs, Result $files): SubtitleFormatCatalogProvider
    {
        $trackValues = self::createStub(TrackValueCountRepository::class);
        $trackValues->method('subtitleCodecs')->willReturn($codecs);
        $extensions = self::createStub(FileExtensionCountRepository::class);
        $extensions->method('extensions')->willReturn($files);

        return new SubtitleFormatCatalogProvider($trackValues, $extensions);
    }
}
