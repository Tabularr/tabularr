<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaProcessing\Subtitles\Inventory\InventoryVideoRow;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidence;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidenceKind;
use App\MediaProcessing\Subtitles\Inventory\MatchOutcome;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameTags;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoMatch;
use PHPUnit\Framework\TestCase;

final class SubtitleInventoryFactoryTest extends TestCase
{
    private SubtitleInventoryFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new SubtitleInventoryFactory();
    }

    public function testAnExternalSourceTakesItsLanguageAndFlagsFromTheName(): void
    {
        $source = $this->external();

        self::assertSame(SubtitleOrigin::External, $source->origin);
        self::assertSame('Show - S01E04.en.forced.srt', $source->fileName);
        self::assertSame('.en.forced.srt', $source->nameSuffix);
        self::assertSame('en', $source->language);
        self::assertSame('en', $source->languageCode);
        self::assertTrue($source->forced);
        self::assertSame(SubtitleFormat::Srt, $source->format);
        self::assertSame('srt', $source->formatName);
        self::assertNull($source->fingerprint);
        self::assertNull($source->cueCount);
        self::assertNull($source->uniqueId);
        self::assertSame(55, $source->subtitleFileId);
        self::assertSame(MatchEvidenceKind::ExactStem, $source->evidence?->kind);
    }

    public function testAnEmbeddedSourceIsDatedByItsVideo(): void
    {
        $source = $this->embedded();

        self::assertSame(SubtitleOrigin::Embedded, $source->origin);
        self::assertSame('/tv/Show/Show - S01E04.mkv', $source->path);
        self::assertSame('', $source->fileName);
        self::assertSame('9876', $source->uniqueId);
        self::assertSame(3, $source->streamOrder);
        self::assertSame('English SDH', $source->title);
        self::assertTrue($source->hearingImpaired);
        self::assertFalse($source->forced);
        self::assertSame(600, $source->cueCount);
        self::assertTrue($source->fingerprint?->equals(new SourceFingerprint(1000, 50)));
        self::assertNull($source->evidence);
        self::assertNull($source->subtitleFileId);
    }

    public function testWithDetailsKeepsTheIdentityAndFlags(): void
    {
        $source = $this->external();

        $detailed = $this->factory->withDetails($source, new SourceFingerprint(42, 7), 614);

        self::assertSame($source->key(), $detailed->key());
        self::assertSame(614, $detailed->cueCount);
        self::assertTrue($detailed->fingerprint?->equals(new SourceFingerprint(42, 7)));
        self::assertSame($source->evidence, $detailed->evidence);
        self::assertSame($source->nameSuffix, $detailed->nameSuffix);
        self::assertTrue($detailed->forced);
        self::assertSame(55, $detailed->subtitleFileId);
    }

    public function testAVideoIsDatedByItsRow(): void
    {
        $row = new InventoryVideoRow(4, '/tv/Show/Show - S01E04.mkv', 'Show - S01E04.mkv', 1000, 50, 'Show');
        $embedded = $this->embedded();

        $video = $this->factory->video($row, [[1, 4]], 'The Tide Table', 3094.0, [$embedded]);

        self::assertSame(4, $video->videoId);
        self::assertSame('Show', $video->titleName);
        self::assertSame('The Tide Table', $video->entryTitle);
        self::assertSame(3094.0, $video->runtimeSeconds);
        self::assertTrue($video->fingerprint->equals(new SourceFingerprint(1000, 50)));
        self::assertSame([$embedded], $video->sources);
    }

    public function testAnUnmatchedFileKeepsItsMatch(): void
    {
        $tags = new SubtitleNameTags('srt', '', '', false, false, false, false);
        $match = VideoMatch::unmatched(MatchOutcome::NoEvidence, 'No episode number in the name.');

        $file = $this->factory->unmatched('/tv/Show/subs_final.srt', $tags, $match, 9);

        self::assertSame('/tv/Show/subs_final.srt', $file->path);
        self::assertSame($match, $file->match);
        self::assertSame($tags, $file->tags);
        self::assertSame(9, $file->subtitleFileId);
    }

    private function external(): SubtitleSource
    {
        return $this->factory->external(
            videoId: 4,
            path: '/tv/Show/Show - S01E04.en.forced.srt',
            nameSuffix: '.en.forced.srt',
            tags: new SubtitleNameTags('srt', 'en', 'en', true, false, false, false),
            evidence: new MatchEvidence(MatchEvidenceKind::ExactStem),
            subtitleFileId: 55,
        );
    }

    private function embedded(): SubtitleSource
    {
        return $this->factory->embedded(
            videoId: 4,
            videoPath: '/tv/Show/Show - S01E04.mkv',
            uniqueId: '9876',
            streamOrder: 3,
            title: 'English SDH',
            language: 'en',
            languageCode: 'en',
            flags: ['forced' => false, 'hearingImpaired' => true, 'commentary' => false, 'default' => false],
            format: SubtitleFormat::Srt,
            formatName: 'UTF-8',
            cueCount: 600,
            videoFingerprint: new SourceFingerprint(1000, 50),
        );
    }
}
