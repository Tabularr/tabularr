<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Facts;

use App\MediaProcessing\Subtitles\Facts\SubtitleReferenceTrack;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidence;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidenceKind;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameTags;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Facts/SubtitleReferenceTrack.php
 *
 * Only a text track inside the video can judge another subtitle, so no subtitle file beside the
 * video can become a reference, and no code can make one without asking {@see SubtitleReferenceTrack::of()}.
 */
final class SubtitleReferenceTrackTest extends TestCase
{
    public function testATextTrackInsideTheVideoIsOne(): void
    {
        $reference = SubtitleReferenceTrack::of(self::track(SubtitleFormat::Srt));

        self::assertNotNull($reference);
        self::assertSame('track:text:uid:77', $reference->key());
        self::assertTrue((new ReflectionClass(SubtitleReferenceTrack::class))->getConstructor()?->isPrivate(), 'of() is the only way to make one.');
    }

    #[DataProvider('subtitlesThatJudgeNoOther')]
    public function testNoOtherSubtitleIsOne(SubtitleSource $source): void
    {
        self::assertNull(SubtitleReferenceTrack::of($source));
    }

    /** @return iterable<string, array{SubtitleSource}> */
    public static function subtitlesThatJudgeNoOther(): iterable
    {
        foreach (['srt', 'ass', 'vtt', 'sup'] as $extension) {
            yield 'a .' . $extension . ' file beside the video' => [(new SubtitleInventoryFactory())->external(
                7,
                '/tv/Show/S01E01.en.' . $extension,
                '.en.' . $extension,
                new SubtitleNameTags($extension, 'en', 'en', false, false, false, false),
                new MatchEvidence(MatchEvidenceKind::ExactStem),
                41,
            )];
        }
        yield 'a PGS track' => [self::track(SubtitleFormat::Pgs)];
        yield 'a commentary track' => [self::track(SubtitleFormat::Srt, true)];
    }

    private static function track(SubtitleFormat $format, bool $commentary = false): SubtitleSource
    {
        return (new SubtitleInventoryFactory())->embedded(
            7,
            '/tv/Show/S01E01.mkv',
            '77',
            2,
            '',
            'eng',
            'en',
            ['forced' => false, 'hearingImpaired' => false, 'commentary' => $commentary, 'default' => false],
            $format,
            $format->value,
            400,
            new SourceFingerprint(1, 1),
        );
    }
}
