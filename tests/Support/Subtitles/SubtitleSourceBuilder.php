<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\MediaProcessing\Subtitles\Inventory\MatchEvidence;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidenceKind;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameTags;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;

/**
 * Builds the subtitle sources the subtitle manager's tests read, through the real
 * {@see SubtitleInventoryFactory}, so a test names only what it is about.
 */
final class SubtitleSourceBuilder
{
    /**
     * An external file, named after its video unless the evidence says it was matched otherwise.
     *
     * @param list<string> $fileLanguages
     */
    public static function external(
        int $videoId,
        string $path,
        string $language = 'en',
        MatchEvidenceKind $evidence = MatchEvidenceKind::ExactStem,
        bool $forced = false,
        array $fileLanguages = [],
    ): SubtitleSource {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $followsVideo = $evidence === MatchEvidenceKind::ExactStem;

        return (new SubtitleInventoryFactory())->external(
            videoId: $videoId,
            path: $path,
            nameSuffix: $followsVideo ? '.' . ($language !== '' ? $language . '.' : '') . $extension : basename($path),
            tags: new SubtitleNameTags($extension, $language, $language, $forced, false, false, false),
            evidence: new MatchEvidence($evidence, $followsVideo ? '' : 'S01E04'),
            fileLanguages: $fileLanguages,
        );
    }

    /** A track inside the video at `$videoPath`. */
    public static function embedded(
        int $videoId,
        string $videoPath,
        SubtitleFormat $format = SubtitleFormat::Srt,
        string $language = 'en',
        ?int $cueCount = 600,
        string $uniqueId = '111',
        int $streamOrder = 2,
        string $title = 'English',
        bool $forced = false,
        bool $default = false,
        bool $hearingImpaired = false,
        bool $hearingImpairedFlag = false,
    ): SubtitleSource {
        return (new SubtitleInventoryFactory())->embedded(
            videoId: $videoId,
            videoPath: $videoPath,
            uniqueId: $uniqueId,
            streamOrder: $streamOrder,
            title: $title,
            language: $language,
            languageCode: $language,
            flags: ['forced' => $forced, 'default' => $default, 'hearingImpaired' => $hearingImpaired || $hearingImpairedFlag, 'commentary' => false, 'hearingImpairedFlag' => $hearingImpairedFlag],
            format: $format,
            formatName: $format->label(),
            cueCount: $cueCount,
            videoFingerprint: new SourceFingerprint(1000, 1_700_000_000),
        );
    }
}
