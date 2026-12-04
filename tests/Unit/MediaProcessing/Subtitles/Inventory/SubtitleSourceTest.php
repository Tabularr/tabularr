<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaProcessing\Subtitles\Inventory\MatchEvidence;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidenceKind;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use PHPUnit\Framework\TestCase;

final class SubtitleSourceTest extends TestCase
{
    public function testAnExternalSourceIsKeyedByItsVideoAndPath(): void
    {
        $source = self::source(SubtitleOrigin::External, path: '/tv/Show/Show.en.srt');

        self::assertTrue($source->isExternal());
        self::assertSame('external:4:/tv/Show/Show.en.srt', $source->key());
    }

    public function testAnEmbeddedSourceIsKeyedByUniqueIdThenStreamOrder(): void
    {
        self::assertSame('embedded:4:uid:9876', self::source(SubtitleOrigin::Embedded, uniqueId: '9876', streamOrder: 3)->key());
        self::assertSame('embedded:4:order:3', self::source(SubtitleOrigin::Embedded, streamOrder: 3)->key());
        self::assertSame('embedded:4:order:-1', self::source(SubtitleOrigin::Embedded)->key());
        self::assertFalse(self::source(SubtitleOrigin::Embedded)->isExternal());
    }

    public function testFewCuesComparesTheRateWithTheRuntime(): void
    {
        $source = self::source(SubtitleOrigin::Embedded, cueCount: 31);

        // 31 cues over 51 minutes is under 3 a minute, and over 5 minutes it is not.
        self::assertTrue($source->hasFewCues(51 * 60.0));
        self::assertFalse($source->hasFewCues(5 * 60.0));
        self::assertFalse($source->hasFewCues(null));
        self::assertFalse($source->hasFewCues(0.0));
        self::assertFalse(self::source(SubtitleOrigin::External)->hasFewCues(3000.0));
    }

    public function testImageBasedFollowsTheFormat(): void
    {
        self::assertTrue(self::source(SubtitleOrigin::Embedded, format: SubtitleFormat::Pgs)->isImageBased());
        self::assertFalse(self::source(SubtitleOrigin::Embedded, format: SubtitleFormat::Ass)->isImageBased());
    }

    private static function source(
        SubtitleOrigin $origin,
        string $path = '/tv/Show/Show.mkv',
        ?string $uniqueId = null,
        ?int $streamOrder = null,
        ?int $cueCount = null,
        SubtitleFormat $format = SubtitleFormat::Srt,
    ): SubtitleSource {
        return new SubtitleSource(
            origin: $origin,
            videoId: 4,
            path: $path,
            fileName: basename($path),
            nameSuffix: '',
            uniqueId: $uniqueId,
            streamOrder: $streamOrder,
            title: '',
            language: 'en',
            languageCode: 'en',
            forced: false,
            hearingImpaired: false,
            commentary: false,
            default: false,
            format: $format,
            formatName: '',
            cueCount: $cueCount,
            fingerprint: new SourceFingerprint(1, 2),
            evidence: $origin === SubtitleOrigin::External ? new MatchEvidence(MatchEvidenceKind::ExactStem) : null,
            subtitleFileId: null,
        );
    }
}
