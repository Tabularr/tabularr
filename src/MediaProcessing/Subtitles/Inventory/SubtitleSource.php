<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Config\SettingsRegistry;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoText;

/**
 * One subtitle a video has, external or embedded, as every layer of the subtitle manager
 * names it.
 *
 * An external source is the video's id plus the subtitle's path, dated by the subtitle file.
 * An embedded one is the video's id plus the track's `unique_id`, with `stream_order` when
 * the track has none, dated by the video. An external source's fingerprint and cue count are
 * null until {@see ExternalSubtitleReader} reads the file, because the inventory reads no file
 * but a VobSub index. `hearingImpaired` also reads a track's title, while `hearingImpairedFlag` is only
 * what the file marks: the name's tag, or the track's flag as MediaInfo reports it, which it
 * does for Matroska from 26.05. `visualImpaired` and `original` are an embedded track's own
 * flags, and an external file has neither. `language` and `languageCode` are those of a file's
 * name, and `fileLanguages` are the codes a VobSub file with several languages names itself, as
 * {@see VobSubLanguages} reads them, or none. {@see SubtitleInventoryFactory} builds both kinds.
 * A file that waits in Staged Files is an external source whose path is where its bytes are now and
 * whose `stagedId` names its row, and its name is the one Accept gives it. A track a run wrote into a
 * copy of a video that waits in Staged Files is an embedded source whose path is the copy, whose
 * `stagedId` names its row, and whose `stagedTrack` is its place among the copy's subtitle tracks,
 * counted from 0, as {@see WaitingVideoTrack} lists it, with no unique id or stream order, so no
 * track of the library's video is ever taken for it.
 * See docs/SUBTITLE_MANAGER.md "Sources and identity".
 */
final readonly class SubtitleSource
{
    /** @param list<string> $fileLanguages */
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
        public array $fileLanguages = [],
        public ?int $stagedId = null,
        public ?int $stagedTrack = null,
    ) {}

    /**
     * Whether the source waits in Staged Files, as a subtitle file or as a track of a copy of its
     * video, which only the Edit step changes.
     */
    public function isWaiting(): bool
    {
        return $this->stagedId !== null;
    }

    /** Whether the source is a track of a copy of its video that waits in Staged Files. */
    public function isWaitingTrack(): bool
    {
        return $this->stagedId !== null && $this->stagedTrack !== null && $this->origin !== SubtitleOrigin::External;
    }

    /**
     * The code of each language the subtitle is shown and filtered by: those of a VobSub file that
     * holds several, or else the one language of its name or its track, or none.
     *
     * @return list<string>
     */
    public function languageCodes(): array
    {
        return $this->fileLanguages !== [] ? $this->fileLanguages : ($this->languageCode === '' ? [] : [$this->languageCode]);
    }

    /** The names of those languages, as `English` or `English, French`, or an empty text for none. */
    public function languageName(LanguageUtils $languages): string
    {
        return $this->fileLanguages !== []
            ? implode(', ', array_map($languages->displayName(...), $this->fileLanguages))
            : ($this->languageCode === '' ? '' : $languages->displayName($this->language !== '' ? $this->language : $this->languageCode));
    }

    /**
     * What a person knows the subtitle by: the file name of an external file, and for a track inside
     * a video its title, or else its language, with its track number and its format.
     */
    public function displayName(LanguageUtils $languages): string
    {
        if ($this->isExternal()) {
            return $this->fileName;
        }

        return implode(', ', array_filter([
            $this->title !== '' ? $this->title : ($this->languageName($languages) ?: 'No language'),
            $this->streamOrder === null ? '' : 'Track ' . $this->streamOrder,
            $this->format->label(),
        ]));
    }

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
        if ($this->stagedId !== null && $this->stagedTrack !== null) {
            return WaitingVideoTrack::keyOf($this->videoId, $this->stagedId, $this->stagedTrack);
        }

        return $this->uniqueId !== null
            ? 'embedded:' . $this->videoId . ':uid:' . $this->uniqueId
            : 'embedded:' . $this->videoId . ':order:' . ($this->streamOrder ?? -1);
    }

    /** The part of {@see key()} that names a track within its video: `uid:9876`, or `order:3` for a track with no UID. */
    public static function trackKey(MediaInfoText $track): string
    {
        $uid = self::uidOf($track);

        return $uid !== null ? 'uid:' . $uid : 'order:' . ($track->streamOrder ?? -1);
    }

    public static function uidOf(MediaInfoText $track): ?string
    {
        $uid = trim((string) $track->uniqueId);

        return $uid === '' ? null : $uid;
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
