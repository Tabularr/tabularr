<?php

declare(strict_types=1);

namespace App\MediaInfo\Parsing;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\LateClockLength;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoMusic;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoRecordBuilder;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;

class MediaInfoJsonParser
{
    /**
     * The keys no track stores. The file system dates describe the copy on disk rather than
     * the media, and `@type` and `@typeorder` are MediaInfo's own bookkeeping.
     *
     * @var list<string>
     */
    public const array IGNORE_MISC_FIELDS = [
        'File_Created_Date',
        'File_Created_Date_Local',
        'File_Modified_Date',
        'File_Modified_Date_Local',
        '@type',
        '@typeorder',
    ];

    public function __construct(
        private readonly LoggerInterface    $logger,
        private readonly LanguageUtils      $languageUtils,
        private readonly MusicTagNormalizer $musicTagNormalizer,
    ) {}

    /**
     * @param array<string, mixed> $json
     * @param int $mediaFileId
     * @param int $sourceMtime
     * @param int $sourceSize
     * @return MediaInfoRecord
     */
    public function parse(array $json, int $mediaFileId, int $sourceMtime, int $sourceSize): MediaInfoRecord
    {
        $this->logger->debug('Parsing JSON payload for media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
        $mediainfoRecord = new MediaInfoRecordBuilder();
        $creatingLibraryValue = $json['creatingLibrary'] ?? null;
        $version = $this->toString(is_array($creatingLibraryValue) ? ($creatingLibraryValue['version'] ?? null) : null);
        $mediaValue = $json['media'] ?? null;
        $tracks = is_array($mediaValue) ? ($mediaValue['track'] ?? []) : [];
        if (!is_array($tracks)) {
            $this->logger->debug('JSON payload has no track array for media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            $mediainfoRecord = $mediainfoRecord->build();
            return $mediainfoRecord;
        }

        $streamKindCounters = [
            'Video' => 0,
            'Audio' => 0,
            'Text'  => 0,
        ];

        foreach ($tracks as $track) {
            if (!is_array($track)) {
                continue;
            }
            /** @var array<string, mixed> $track */

            $type = $track['@type'] ?? null;
            if ($type === 'General') {
                // A music satellite row exists only when the file carries music tags, and
                // the normalizer returns null otherwise. Parsed first, because whether the
                // row exists decides whether the routed tag fields may be dropped from
                // `misc`, having landed elsewhere, or must stay on the radar, because
                // nothing else would persist them.
                $music = $this->parseMusic($track, $mediaFileId);
                $mediainfoRecord->setMusic($music);
                $mediainfoRecord->setGeneral($this->parseGeneral($track, $mediaFileId, $sourceMtime, $sourceSize, $version, $music !== null));
                continue;
            }

            if ($type === 'Video') {
                $mediainfoRecord->addVideoTrack($this->parseVideo($track, $mediaFileId, $streamKindCounters['Video']));
                $streamKindCounters['Video']++;
                continue;
            }

            if ($type === 'Audio') {
                $mediainfoRecord->addAudioTrack($this->parseAudio($track, $mediaFileId, $streamKindCounters['Audio']));
                $streamKindCounters['Audio']++;
                continue;
            }

            if ($type === 'Text') {
                $mediainfoRecord->addTextTrack($this->parseText($track, $mediaFileId, $streamKindCounters['Text']));
                $streamKindCounters['Text']++;
            }
        }

        $this->logger->verbose(sprintf(
            'Parsed media_file_id=%d tracks: general=%s video=%d audio=%s text=%s source_mtime=%d source_size=%dB',
            $mediaFileId,
            $mediainfoRecord->general !== null ? 'yes' : 'no',
            count($mediainfoRecord->videoTracks),
            CountFormatter::format(count($mediainfoRecord->audioTracks)),
            CountFormatter::format(count($mediainfoRecord->textTracks)),
            $sourceMtime,
            $sourceSize,
        ), LogCategory::forClass(self::class));

        LateClockLength::apply($mediainfoRecord);
        $mediainfoRecord = $mediainfoRecord->build();
        return $mediainfoRecord;
    }

    /** @param array<string, mixed> $track */
    private function parseGeneral(array $track, int $mediaFileId, int $sourceMtime, int $sourceSize, ?string $version, bool $hasMusicRow): MediaInfoGeneral
    {
        // Acoustic fingerprints are stripped from the stored extra JSON. They are about
        // 3 KB each, so about 1 GB of unqueryable blob across 300k audio files. It is the
        // one field dropped rather than routed; everything else stays in extra or misc,
        // LYRICS included, which is retained without a column. See docs/METADATA_SOURCES.md
        // "Music tags".
        $generalExtra = $this->stripFingerprints(Cast::toStringKeyedArray($track['extra'] ?? [], dropEmptyKeys: true));
        // Routed keys are excluded from `misc` because they land elsewhere, in
        // mediainfo_music_tags columns or the people pipeline, rather than because they are
        // ignored, and only when this file produced a mediainfo_music_tags row. A file with no
        // music signal, such as a movie carrying a lone Composer or Genre tag, persists
        // those fields nowhere else, so they stay in `misc`, because the popularity radar
        // has to see every unrouted field. The acoustic fingerprints are the one
        // unconditional drop.
        $routed = MusicTagNormalizer::TRULY_IGNORED_FIELDS;
        if ($hasMusicRow) {
            $routed = array_merge(
                $routed,
                MusicTagNormalizer::ROUTED_TO_MUSIC_FIELDS,
                MusicTagNormalizer::ROUTED_TO_PEOPLE_FIELDS,
            );
        }
        $general = MediaInfoGeneral::fromMediaInfoTrack(
            $track,
            $mediaFileId,
            $sourceMtime,
            $sourceSize,
            $version,
            $generalExtra,
            [],
        );
        // Every key a column holds, `MediainfoVersion`, and `extra`, which is stored whole.
        $mapped = [...self::landedKeys($general, $track, MediaInfoFieldNames::GENERAL), 'MediainfoVersion', 'extra'];

        return $general->withMisc($this->extractMisc($track, $mapped, $routed));
    }

    /**
     * Builds the music satellite row from the General track's top level and its extra map,
     * or null when no music tags are present.
     *
     * @param array<string, mixed> $track
     */
    private function parseMusic(array $track, int $mediaFileId): ?MediaInfoMusic
    {
        return $this->musicTagNormalizer->normalize($track, Cast::toStringKeyedArray($track['extra'] ?? [], dropEmptyKeys: true), $mediaFileId);
    }

    /**
     * Removes acoustic-fingerprint keys from an extra map, matched case-insensitively.
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function stripFingerprints(array $extra): array
    {
        foreach (array_keys($extra) as $key) {
            if (in_array(strtolower($key), MusicTagNormalizer::FINGERPRINT_EXTRA_KEYS, true)) {
                unset($extra[$key]);
            }
        }

        return $extra;
    }

    /** @param array<string, mixed> $track */
    private function parseVideo(array $track, int $mediaFileId, int $streamKindOrder): MediaInfoVideo
    {
        [$language, $normalized] = $this->parseLanguage($track['Language'] ?? null);
        $videoExtra = Cast::toStringKeyedArray($track['extra'] ?? [], dropEmptyKeys: true);
        $video = MediaInfoVideo::fromMediaInfoTrack(
            $track,
            $mediaFileId,
            $streamKindOrder,
            $language,
            $normalized,
            $videoExtra,
            [],
        );
        $mapped = [...self::landedKeys($video, $track, MediaInfoFieldNames::VIDEO), 'extra'];

        return $video->withMisc($this->extractMisc($track, $mapped));
    }

    /** @param array<string, mixed> $track */
    private function parseAudio(array $track, int $mediaFileId, int $streamKindOrder): MediaInfoAudio
    {
        // Derive bit_rate_mode
        $bitRateMode = $this->toString($track['BitRate_Mode'] ?? null);
        $audioFormat = $this->toString($track['Format'] ?? null);
        $audioExtra = Cast::toStringKeyedArray($track['extra'] ?? [], dropEmptyKeys: true);
        if ($audioFormat === 'Opus' && isset($audioExtra['ENCODER_OPTIONS'])) {
            $eopts = Cast::toString($audioExtra['ENCODER_OPTIONS']);
            if (str_contains($eopts, '--cvbr') || str_contains($eopts, '--vbr') || str_contains($eopts, '--cabr')) {
                $bitRateMode = 'VBR';
            } elseif (str_contains($eopts, '--ccbr') || str_contains($eopts, '--hard-cbr')) {
                $bitRateMode = 'CBR';
            }
        }

        // Derive has_replay_gain
        $hasRgAudio = $this->toString($track['ReplayGain_Gain'] ?? null) !== null;
        if (!$hasRgAudio) {
            foreach (['REPLAYGAIN_GAIN', 'replaygain_track_gain', 'replaygain_album_gain', 'R128_TRACK_GAIN', 'R128_ALBUM_GAIN'] as $rgKey) {
                if (isset($audioExtra[$rgKey])) {
                    $hasRgAudio = true;
                    break;
                }
            }
        }

        [$language, $normalized] = $this->parseLanguage($track['Language'] ?? null);

        $audio = MediaInfoAudio::fromMediaInfoTrack(
            $track,
            $mediaFileId,
            $streamKindOrder,
            $bitRateMode,
            $language,
            $normalized,
            $audioExtra,
            $hasRgAudio ?: null,
            [],
        );
        // ReplayGain_Gain decides `has_replay_gain`, so it stays out of `misc` too.
        $mapped = [...self::landedKeys($audio, $track, MediaInfoFieldNames::AUDIO), 'ReplayGain_Gain', 'extra'];

        return $audio->withMisc($this->extractMisc($track, $mapped));
    }

    /** @param array<string, mixed> $track */
    private function parseText(array $track, int $mediaFileId, int $streamKindOrder): MediaInfoText
    {
        [$language, $normalized] = $this->parseLanguage($track['Language'] ?? null);

        $text = MediaInfoText::fromMediaInfoTrack(
            $track,
            $mediaFileId,
            $streamKindOrder,
            $language,
            $normalized,
            [],
        );
        $mapped = [...self::landedKeys($text, $track, MediaInfoFieldNames::TEXT), 'extra'];

        return $text->withMisc($this->extractMisc($track, $mapped));
    }

    /**
     * The keys of `$map` that leave `misc`: each one whose value landed in its column, each
     * one MediaInfo left blank, and `Language`, whose `und` reads as no language on purpose.
     * A value its column cannot hold, such as a BufferSize of `30000000 / 30000000` for an
     * integer column, stays in `misc`, so nothing is lost. So does a number an integer column
     * would change, such as `23.976` read as 23 or a value past the largest integer.
     *
     * @param array<string, mixed>  $track
     * @param array<string, string> $map
     * @return list<string>
     */
    private static function landedKeys(object $model, array $track, array $map): array
    {
        $properties = get_object_vars($model);
        $landed = [];
        foreach ($map as $key => $column) {
            $value = $track[$key] ?? null;
            $blank = $value === null || (is_string($value) && trim($value) === '');
            $stored = $properties[MediaInfoFieldNames::property($column)] ?? null;
            if ($blank || $key === 'Language' || ($stored !== null && !self::changedByInteger($value, $stored))) {
                $landed[] = $key;
            }
        }

        return $landed;
    }

    /** Whether an integer column holds a number other than the one MediaInfo reported. */
    private static function changedByInteger(mixed $value, mixed $stored): bool
    {
        return is_int($stored) && is_numeric($value) && (float) $value !== (float) $stored;
    }

    private function toString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $string = trim(Cast::toString($value));
        return $string === '' ? null : $string;
    }

    /** @return array{0:?string,1:?string} */
    private function parseLanguage(mixed $value): array
    {
        $language = $this->toString($value);
        if ($language === null) {
            return [null, null];
        }

        if (strtolower($language) === 'und') {
            return [null, null];
        }

        return [$language, $this->languageUtils->normalizeToIso2($language)];
    }

    /**
     * @param array<string, mixed> $track
     * @param array<int, string> $mappedKeys
     * @param array<int, string> $ignoredKeys
     * @return array<string, mixed>
     */
    private function extractMisc(array $track, array $mappedKeys, array $ignoredKeys = []): array
    {
        $mappedSet = array_fill_keys($mappedKeys, true);
        foreach (self::IGNORE_MISC_FIELDS as $ignoredField) {
            $mappedSet[$ignoredField] = true;
        }
        foreach ($ignoredKeys as $ignoredField) {
            $mappedSet[$ignoredField] = true;
        }

        $misc = [];
        foreach ($track as $key => $value) {
            if (!is_string($key) || isset($mappedSet[$key])) {
                continue;
            }
            $misc[$key] = $value;
        }

        return $misc;
    }
}
