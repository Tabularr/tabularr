<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * Builds the inventory's records: both kinds of {@see SubtitleSource}, a video's row and a
 * file that needs a video. It holds no state.
 */
final readonly class SubtitleInventoryFactory
{
    /**
     * A subtitle file beside the video. `nameSuffix` is the part of the name after the
     * video's stem, such as `.en.srt`, or the whole name when it does not start with it.
     *
     * @param list<string> $fileLanguages the languages a VobSub file with several names itself
     */
    public function external(
        int $videoId,
        string $path,
        string $nameSuffix,
        SubtitleNameTags $tags,
        MatchEvidence $evidence,
        ?int $subtitleFileId = null,
        array $fileLanguages = [],
    ): SubtitleSource {
        return new SubtitleSource(
            origin: SubtitleOrigin::External,
            videoId: $videoId,
            path: $path,
            fileName: basename($path),
            nameSuffix: $nameSuffix,
            uniqueId: null,
            streamOrder: null,
            title: '',
            language: $tags->language,
            languageCode: $tags->languageCode,
            forced: $tags->forced,
            hearingImpaired: $tags->hearingImpaired,
            commentary: $tags->commentary,
            default: $tags->default,
            format: SubtitleFormat::fromExtension($tags->extension),
            formatName: $tags->extension,
            cueCount: null,
            fingerprint: null,
            evidence: $evidence,
            subtitleFileId: $subtitleFileId,
            hearingImpairedFlag: $tags->hearingImpaired,
            fileLanguages: $fileLanguages,
        );
    }

    /**
     * A subtitle file that waits in Staged Files beside its video, named as Accept names it and read
     * from where its bytes are now.
     */
    public function waiting(WaitingSubtitleFile $file, string $nameSuffix, SubtitleNameTags $tags, MatchEvidence $evidence): SubtitleSource
    {
        $source = $this->external($file->videoId, $file->path, $nameSuffix, $tags, $evidence);

        return new SubtitleSource(
            origin: $source->origin,
            videoId: $source->videoId,
            path: $source->path,
            fileName: basename($file->finalPath),
            nameSuffix: $source->nameSuffix,
            uniqueId: null,
            streamOrder: null,
            title: '',
            language: $source->language,
            languageCode: $source->languageCode,
            forced: $source->forced,
            hearingImpaired: $source->hearingImpaired,
            commentary: $source->commentary,
            default: $source->default,
            format: $source->format,
            formatName: $source->formatName,
            cueCount: null,
            fingerprint: null,
            evidence: $source->evidence,
            subtitleFileId: null,
            hearingImpairedFlag: $source->hearingImpairedFlag,
            stagedId: $file->stagedId,
        );
    }

    /**
     * A track a run wrote into a copy of the video that waits in Staged Files, dated by the copy, as
     * {@see WaitingVideoTrack} lists it. Its flags and language are those the run left on it.
     */
    public function waitingTrack(WaitingVideoTrack $track): SubtitleSource
    {
        $title = trim($track->title);
        $format = SubtitleFormat::fromExtension($track->format);

        return new SubtitleSource(
            origin: SubtitleOrigin::Embedded,
            videoId: $track->videoId,
            path: $track->copyPath,
            fileName: '',
            nameSuffix: '',
            uniqueId: null,
            streamOrder: null,
            title: $title,
            language: strtolower($track->language) === 'und' ? '' : $track->language,
            languageCode: $track->languageCode,
            forced: $track->forced,
            hearingImpaired: preg_match(SubtitleInventoryService::HEARING_IMPAIRED_TITLE, $title) === 1,
            commentary: preg_match(SubtitleInventoryService::COMMENTARY_TITLE, $title) === 1,
            default: $track->default,
            format: $format,
            formatName: strtoupper($track->format),
            cueCount: null,
            fingerprint: $track->fingerprint,
            evidence: null,
            subtitleFileId: null,
            stagedId: $track->stagedId,
            stagedTrack: $track->track,
        );
    }

    /**
     * A text or image track inside the video, read from its stored MediaInfo record.
     *
     * `hearingImpaired` may come from the title, and `hearingImpairedFlag` is the track's
     * own flag alone.
     *
     * @param array{forced: bool, hearingImpaired: bool, commentary: bool, default: bool, hearingImpairedFlag?: bool, visualImpaired?: bool, original?: bool} $flags
     */
    public function embedded(
        int $videoId,
        string $videoPath,
        ?string $uniqueId,
        ?int $streamOrder,
        string $title,
        string $language,
        string $languageCode,
        array $flags,
        SubtitleFormat $format,
        string $formatName,
        ?int $cueCount,
        SourceFingerprint $videoFingerprint,
    ): SubtitleSource {
        return new SubtitleSource(
            origin: SubtitleOrigin::Embedded,
            videoId: $videoId,
            path: $videoPath,
            fileName: '',
            nameSuffix: '',
            uniqueId: $uniqueId,
            streamOrder: $streamOrder,
            title: $title,
            language: $language,
            languageCode: $languageCode,
            forced: $flags['forced'],
            hearingImpaired: $flags['hearingImpaired'],
            commentary: $flags['commentary'],
            default: $flags['default'],
            format: $format,
            formatName: $formatName,
            cueCount: $cueCount,
            fingerprint: $videoFingerprint,
            evidence: null,
            subtitleFileId: null,
            hearingImpairedFlag: $flags['hearingImpairedFlag'] ?? false,
            visualImpaired: $flags['visualImpaired'] ?? false,
            original: $flags['original'] ?? false,
        );
    }

    /** The source with the fingerprint and cue count read from its file. */
    public function withDetails(SubtitleSource $source, SourceFingerprint $fingerprint, ?int $cueCount): SubtitleSource
    {
        return new SubtitleSource(
            $source->origin,
            $source->videoId,
            $source->path,
            $source->fileName,
            $source->nameSuffix,
            $source->uniqueId,
            $source->streamOrder,
            $source->title,
            $source->language,
            $source->languageCode,
            $source->forced,
            $source->hearingImpaired,
            $source->commentary,
            $source->default,
            $source->format,
            $source->formatName,
            $cueCount,
            $fingerprint,
            $source->evidence,
            $source->subtitleFileId,
            $source->hearingImpairedFlag,
            $source->visualImpaired,
            $source->original,
            $source->fileLanguages,
            $source->stagedId,
            $source->stagedTrack,
        );
    }

    /**
     * @param list<int> $episodes
     * @param list<SubtitleSource> $sources
     * @param list<array{int|null, int}> $numbers Each episode with its own season, where the library holds the video's.
     */
    public function video(
        InventoryVideoRow $row,
        ?int $season,
        array $episodes,
        string $entryTitle,
        ?float $runtimeSeconds,
        array $sources,
        ?bool $videoListed = null,
        array $numbers = [],
    ): VideoSubtitles {
        return new VideoSubtitles(
            videoId: $row->id,
            path: $row->filePath,
            titleName: $row->titleName,
            season: $season,
            episodes: $episodes,
            entryTitle: $entryTitle,
            runtimeSeconds: $runtimeSeconds,
            fingerprint: new SourceFingerprint($row->fileSize, $row->fileMtime),
            sources: $sources,
            videoListed: $videoListed,
            numbers: $numbers,
        );
    }

    public function unmatched(string $path, SubtitleNameTags $tags, VideoMatch $match, ?int $subtitleFileId): UnmatchedSubtitle
    {
        return new UnmatchedSubtitle($path, $tags, $match, $subtitleFileId);
    }
}
