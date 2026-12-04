<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Config\SettingsRegistry;

/**
 * One subtitle a video has, external or embedded, as every layer of the subtitle manager
 * names it.
 *
 * An external source is the video's id plus the subtitle's path, dated by the subtitle file.
 * An embedded one is the video's id plus the track's `unique_id`, with `stream_order` when
 * the track has none, dated by the video. An external source's fingerprint and cue count are
 * null until {@see ExternalSubtitleReader} reads the file, because the inventory reads no
 * file. `hearingImpaired` also reads a track's title, while `hearingImpairedFlag` is only
 * what the file marks: the name's tag, or the track's flag as MediaInfo reports it, which it
 * does for Matroska from 26.05. `visualImpaired` and `original` are an embedded track's own
 * flags, and an external file has neither. {@see SubtitleInventoryFactory} builds both kinds.
 * See docs/SUBTITLE_MANAGER.md "Sources and identity".
 */
final readonly class SubtitleSource
{
    public function __construct(
        public SubtitleOrigin $origin,
        public int $videoId,
        public string $path,
        public string $fileName,
        public string $nameSuffix,
        public ?string $uniqueId,
        public ?int $streamOrder,
        public string $title,
        public string $language,
        public string $languageCode,
        public bool $forced,
        public bool $hearingImpaired,
        public bool $commentary,
        public bool $default,
        public SubtitleFormat $format,
        public string $formatName,
        public ?int $cueCount,
        public ?SourceFingerprint $fingerprint,
        public ?MatchEvidence $evidence,
        public ?int $subtitleFileId,
        public bool $hearingImpairedFlag = false,
        public bool $visualImpaired = false,
        public bool $original = false,
    ) {}

    /**
     * The identity every layer names this source by, stable across requests.
     *
     * `external:12:/tv/Show/S01E01.en.srt`, `embedded:12:uid:9876` or `embedded:12:order:3`.
     */
    public function key(): string
    {
        if ($this->origin === SubtitleOrigin::External) {
            return 'external:' . $this->videoId . ':' . $this->path;
        }

        return $this->uniqueId !== null
            ? 'embedded:' . $this->videoId . ':uid:' . $this->uniqueId
            : 'embedded:' . $this->videoId . ':order:' . ($this->streamOrder ?? -1);
    }

    public function isExternal(): bool
    {
        return $this->origin === SubtitleOrigin::External;
    }

    public function isImageBased(): bool
    {
        return $this->format->isImageBased();
    }

    /**
     * Whether the source holds too few cues for the video's runtime, a hint that it is
     * forced. False when the cue count or the runtime is unknown.
     */
    public function hasFewCues(?float $runtimeSeconds): bool
    {
        if ($this->cueCount === null || $runtimeSeconds === null || $runtimeSeconds <= 0.0) {
            return false;
        }

        return $this->cueCount / ($runtimeSeconds / 60.0) < SettingsRegistry::SUBTITLE_FEW_CUES_PER_MINUTE;
    }
}
