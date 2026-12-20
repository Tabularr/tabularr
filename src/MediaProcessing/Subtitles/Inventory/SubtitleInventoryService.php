<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;
use App\MediaInfo\Display\ServiceKind;
use App\MediaInfo\Models\MediaInfoText;

/**
 * Answers what subtitles each video in a scope has, without probing a file.
 *
 * Embedded tracks come from the stored MediaInfo record. External files come from one
 * listing per folder, matched to the folder's videos by {@see VideoMatcher}. A folder the
 * listing cannot reach falls back to the subtitle files the library indexed there, stem
 * matches only, and is named in the result. The listing wins over the index, because the
 * index lags the disk by one scan. See docs/SUBTITLE_MANAGER.md "The inventory".
 */
final readonly class SubtitleInventoryService
{
    /** Titles that mark a track for the hearing impaired when its flag is not stored. */
    public const string HEARING_IMPAIRED_TITLE = '/\b(?:sdh|cc|hi|hearing[ -]impaired)\b/i';

    public const string COMMENTARY_TITLE = '/\bcomment(?:ary|aire|ario|ar)?\b/i';

    public function __construct(
        private SubtitleInventoryRepository $repository,
        private SubtitleFolderLister $lister,
        private VideoMatcher $matcher,
        private EpisodeEvidenceParser $episodeParser,
        private SubtitleNameParser $nameParser,
        private SubtitleInventoryFactory $factory,
        private ExtensionGroupService $extensionGroups,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
        private VobSubLanguages $vobSubLanguages,
        private WaitingSubtitleFiles $waitingFiles,
        private WaitingVideoTracks $waitingTracks,
        private ReplacedVideos $replaced,
    ) {}

    /**
     * The inventory of the given videos. A video that was replaced, as a task that writes it again
     * replaces it, is listed as the video that took its place, and {@see SubtitleInventory::find()}
     * finds its subtitles by the keys an open page knows them by. An id that is neither a live video
     * nor a replaced one is left out.
     *
     * @param list<int> $videoIds
     * @return Result<SubtitleInventory>
     */
    public function forVideos(array $videoIds): Result
    {
        $rows = $this->repository->findVideosByIds($videoIds, $this->videoExtensions())->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return $rows;
        }
        $live = array_map(static fn(InventoryVideoRow $row): int => $row->id, $rows->getValue());
        $lines = [];
        foreach (array_unique(array_diff($videoIds, $live)) as $gone) {
            $line = $this->replaced->lineOf($gone);
            if ($line !== []) {
                $lines[$gone] = $line;
            }
        }
        if ($lines === []) {
            return $this->build($rows->getValue(), false);
        }
        $rows = $this->repository->findVideosByIds([...$live, ...array_map(static fn(array $line): int => $line[count($line) - 1], array_values($lines))], $this->videoExtensions())->log($this->resultHandler, __METHOD__);

        return $rows->isFailure() ? $rows : $this->build($rows->getValue(), false, $lines);
    }

    /**
     * The subtitle tracks inside the given videos, by video id, in stream order, read from the
     * stored MediaInfo alone. It lists no folder, so it costs a few queries however many videos
     * it reads, which New Subtitles needs for each page of its rows. An id that is not a live
     * video is left out.
     *
     * @param list<int> $videoIds
     * @return Result<array<int, list<SubtitleSource>>>
     */
    public function tracksOf(array $videoIds): Result
    {
        $rows = $this->repository->findVideosByIds($videoIds, $this->videoExtensions())->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return $rows;
        }
        $tracks = $this->repository->findTextTracks(array_map(static fn(InventoryVideoRow $row): int => $row->id, $rows->getValue()))->log($this->resultHandler, __METHOD__);
        if ($tracks->isFailure()) {
            return $tracks;
        }
        $sources = [];
        foreach ($rows->getValue() as $row) {
            $sources[$row->id] = $this->embedded($row, $tracks->getValue()[$row->id] ?? []);
        }

        return Result::successWithArray($sources, 'Subtitle tracks read for ' . count($sources) . ' videos.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_INVENTORY);
    }

    /**
     * The inventory of every video under a folder, at any depth, reading at most `$limit`
     * videos. A scope over the limit is cut at it and marked truncated.
     *
     * @return Result<SubtitleInventory>
     */
    public function forFolder(string $folder, int $limit): Result
    {
        $normalized = PathNormalizer::normalize($folder);
        $rows = $this->repository->findVideosUnderFolder($normalized, $this->videoExtensions(), $limit + 1)->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return $rows;
        }

        $videos = $rows->getValue();

        return $this->build(array_slice($videos, 0, $limit), count($videos) > $limit);
    }

    /**
     * @param list<InventoryVideoRow> $rows
     * @param array<int, list<int>> $lines the videos that took the place of each replaced one, one after the other, the one listed here last
     * @return Result<SubtitleInventory>
     */
    private function build(array $rows, bool $truncated, array $lines = []): Result
    {
        $started = hrtime(true);
        $ids = array_map(static fn(InventoryVideoRow $row): int => $row->id, $rows);

        $episodes = $this->repository->findEpisodes($ids)->log($this->resultHandler, __METHOD__);
        if ($episodes->isFailure()) {
            return $episodes;
        }
        $tracks = $this->repository->findTextTracks($ids)->log($this->resultHandler, __METHOD__);
        if ($tracks->isFailure()) {
            return $tracks;
        }
        $runtimes = $this->repository->findRuntimes($ids)->log($this->resultHandler, __METHOD__);
        if ($runtimes->isFailure()) {
            return $runtimes;
        }

        $byFolder = [];
        foreach ($rows as $row) {
            $byFolder[$row->folder()][] = $row;
        }
        $indexed = $this->repository->findIndexedSubtitles(array_keys($byFolder), SubtitleFormat::EXTENSIONS)->log($this->resultHandler, __METHOD__);
        if ($indexed->isFailure()) {
            return $indexed;
        }
        $indexedByFolder = [];
        foreach ($indexed->getValue() as $file) {
            $indexedByFolder[dirname($file['file_path'])][basename($file['file_path'])] = $file['id'];
        }

        $identity = $this->identities($rows, $episodes->getValue());
        $externals = [];
        $unmatched = [];
        $unlisted = [];
        $listedKeys = [];
        foreach ($byFolder as $folder => $folderRows) {
            $folder = (string) $folder;
            $entries = $this->lister->entries($folder);
            if ($entries === null) {
                $unlisted[] = $folder;
            }
            foreach ($entries ?? [] as $entry) {
                $listedKeys[PathNormalizer::onDiskKey($folder . '/' . $entry)] = true;
            }
            $this->matchFolder($folder, $folderRows, $entries, $indexedByFolder[$folder] ?? [], $identity, $externals, $unmatched);
        }

        $waiting = $this->waitingFiles->forVideos($ids);
        $waitingTracks = $this->waitingTracks->forVideos($ids);
        $videos = [];
        foreach ($rows as $row) {
            $videos[] = $this->factory->video(
                row: $row,
                season: $identity[$row->id]['season'],
                episodes: $identity[$row->id]['episodes'],
                entryTitle: $identity[$row->id]['name'],
                runtimeSeconds: $runtimes->getValue()[$row->id] ?? null,
                sources: [...self::sortedExternals($externals[$row->id] ?? []), ...$this->waiting($row, $waiting[$row->id] ?? []), ...array_map($this->factory->waitingTrack(...), $waitingTracks[$row->id] ?? []), ...$this->embedded($row, $tracks->getValue()[$row->id] ?? [])],
                videoListed: in_array($row->folder(), $unlisted, true) ? null : isset($listedKeys[PathNormalizer::onDiskKey($row->filePath)]),
                numbers: array_map(static fn(array $entry): array => [$entry['season'], $entry['episode']], $episodes->getValue()[$row->id] ?? []),
            );
        }

        $renamed = $replacedBy = [];
        foreach ($lines as $gone => $line) {
            $video = array_find($videos, static fn(VideoSubtitles $video): bool => $video->videoId === $line[count($line) - 1]);
            if ($video !== null) {
                $replacedBy[$gone] = $video->videoId;
                $renamed += $this->renamed($gone, $line, $video, $tracks->getValue()[$video->videoId] ?? []);
            }
        }
        $inventory = new SubtitleInventory($videos, $unmatched, $unlisted, $truncated, $renamed, $replacedBy);
        $this->logger->debug(sprintf(
            'Inventory of %d videos, %s sources, %s needing a video, %s folders unlisted in %.1f ms.',
            count($videos),
            CountFormatter::format($inventory->sourceCount()),
            CountFormatter::format(count($unmatched)),
            CountFormatter::format(count($unlisted)),
            (hrtime(true) - $started) / 1e6,
        ), LogChannel::SUBTITLE_INVENTORY);

        return Result::successWithObject($inventory, 'Subtitle inventory built.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_INVENTORY);
    }

    /**
     * The key each subtitle of the video has now, by its key while the video still was the replaced
     * one: a file beside the video by its path, and a track by the track it is now.
     *
     * @param list<int> $line
     * @param list<MediaInfoText> $live the tracks of the video
     * @return array<string, string>
     */
    private function renamed(int $gone, array $line, VideoSubtitles $video, array $live): array
    {
        $keys = [];
        foreach ($video->sources as $source) {
            if ($source->isExternal()) {
                $keys['external:' . $gone . ':' . $source->path] = $source->key();
            } elseif ($source->stagedId !== null && $source->stagedTrack !== null) {
                $keys[WaitingVideoTrack::keyOf($gone, $source->stagedId, $source->stagedTrack)] = $source->key();
            }
        }
        foreach ($this->replaced->tracks($gone, $line, $live) as $was => $track) {
            $keys['embedded:' . $gone . ':' . $was] = 'embedded:' . $video->videoId . ':' . SubtitleSource::trackKey($track);
        }

        return $keys;
    }

    /**
     * The subtitle files that wait in Staged Files beside the video, each named as Accept names it,
     * so Edit Subtitles lists them for a person to correct before accepting.
     *
     * @param list<WaitingSubtitleFile> $files
     * @return list<SubtitleSource>
     */
    private function waiting(InventoryVideoRow $row, array $files): array
    {
        $stem = pathinfo($row->filePath, PATHINFO_FILENAME);
        $sources = [];
        foreach ($files as $file) {
            $name = basename($file->finalPath);
            $follows = str_starts_with($name, $stem);
            $sources[] = $this->factory->waiting(
                $file,
                $follows ? substr($name, strlen($stem)) : $name,
                $this->nameParser->parse($name, $follows ? $stem : null),
                // The task names a waiting file after its video, so it follows the video's name.
                new MatchEvidence(MatchEvidenceKind::ExactStem),
            );
        }

        return $sources;
    }

    /**
     * Attach one folder's subtitle files to its videos and collect the ones no video claims.
     *
     * A listed folder matches every subtitle file it holds against every video it holds,
     * in scope or not, so a file belonging to a video outside the scope is left out rather
     * than listed as needing a video. An unlisted folder attaches its indexed files by stem
     * only, because the videos outside the scope are unknown.
     *
     * @param list<InventoryVideoRow> $rows
     * @param list<string>|null $entries
     * @param array<string, int> $indexed file name to its `media_files` id
     * @param array<int, array{season: int|null, episodes: list<int>, name: string}> $identity
     * @param array<int, list<SubtitleSource>> $externals
     * @param list<UnmatchedSubtitle> $unmatched
     */
    private function matchFolder(string $folder, array $rows, ?array $entries, array $indexed, array $identity, array &$externals, array &$unmatched): void
    {
        $candidates = $this->candidates($rows, $entries ?? [], $identity);

        $names = $this->subtitleNames($entries ?? array_map(strval(...), array_keys($indexed)));
        foreach ($this->matcher->matchMany($names, $candidates) as $name => $match) {
            $name = (string) $name;
            $path = $folder . '/' . $name;
            if ($entries === null && $match->evidence?->followsVideoName() !== true) {
                continue;
            }

            if (!$match->isMatched()) {
                $unmatched[] = $this->factory->unmatched($path, $this->nameParser->parse($name), $match, $indexed[$name] ?? null);
                continue;
            }

            $held = $this->vobSubLanguages->of($path)->log($this->resultHandler, __METHOD__);
            $fileLanguages = $held->isSuccess() ? $held->getValue() : [];
            foreach ($match->videos as $candidate) {
                // A candidate carries an id only when it is one of the scope's videos.
                if ($candidate->videoId === null || $match->evidence === null) {
                    continue;
                }
                $followsStem = $match->evidence->followsVideoName();
                $externals[$candidate->videoId][] = $this->factory->external(
                    videoId: $candidate->videoId,
                    path: $path,
                    nameSuffix: $followsStem ? substr($name, strlen($candidate->stem)) : $name,
                    tags: $this->nameParser->parse($name, $followsStem ? $candidate->stem : null),
                    evidence: $match->evidence,
                    subtitleFileId: $indexed[$name] ?? null,
                    fileLanguages: $fileLanguages,
                );
            }
        }
    }

    /**
     * Every video a folder's subtitle files may belong to: the scope's videos with their
     * identity, and the listed videos outside the scope with what their names say.
     *
     * @param list<InventoryVideoRow> $rows
     * @param list<string> $entries
     * @param array<int, array{season: int|null, episodes: list<int>, name: string}> $identity
     * @return list<VideoMatchCandidate>
     */
    private function candidates(array $rows, array $entries, array $identity): array
    {
        $candidates = [];
        $known = [];
        foreach ($rows as $row) {
            $candidates[] = new VideoMatchCandidate($row->id, pathinfo($row->filename, PATHINFO_FILENAME), $identity[$row->id]['season'], $identity[$row->id]['episodes']);
            $known[$row->filename] = true;
        }

        $videoExtensions = array_fill_keys($this->videoExtensions(), true);
        foreach ($entries as $entry) {
            if (isset($known[$entry]) || !isset($videoExtensions[strtolower(pathinfo($entry, PATHINFO_EXTENSION))])) {
                continue;
            }
            [$season, $episodes] = $this->episodesFromName($entry);
            $candidates[] = new VideoMatchCandidate(null, pathinfo($entry, PATHINFO_FILENAME), $season, $episodes);
        }

        return $candidates;
    }

    /**
     * The subtitle files among a folder's entries, by name. A `.sub` beside an `.idx` of
     * the same stem is the VobSub pair's data file, so only the `.idx` is listed.
     *
     * @param list<string> $entries
     * @return list<string>
     */
    private function subtitleNames(array $entries): array
    {
        $extensions = array_fill_keys(SubtitleFormat::EXTENSIONS, true);
        $idxStems = [];
        foreach ($entries as $entry) {
            if (strtolower(pathinfo($entry, PATHINFO_EXTENSION)) === 'idx') {
                $idxStems[strtolower(pathinfo($entry, PATHINFO_FILENAME))] = true;
            }
        }

        $names = [];
        foreach ($entries as $entry) {
            $extension = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (!isset($extensions[$extension])) {
                continue;
            }
            if ($extension === 'sub' && isset($idxStems[strtolower(pathinfo($entry, PATHINFO_FILENAME))])) {
                continue;
            }
            $names[] = $entry;
        }

        return $names;
    }

    /**
     * Each video's season, episodes and episode name, from the identity chain, or from the
     * file name's `SxxEyy` or `1x04` when the video has no episode entry.
     *
     * @param list<InventoryVideoRow> $rows
     * @param array<int, list<array{season: int|null, episode: int, name: string}>> $episodes
     * @return array<int, array{season: int|null, episodes: list<int>, name: string}>
     */
    private function identities(array $rows, array $episodes): array
    {
        $identity = [];
        foreach ($rows as $row) {
            $entries = $episodes[$row->id] ?? [];
            if ($entries !== []) {
                $identity[$row->id] = [
                    'season' => $entries[0]['season'],
                    'episodes' => array_values(array_unique(array_column($entries, 'episode'))),
                    'name' => SubtitleInventoryRepository::titleOf($entries),
                ];
                continue;
            }

            [$season, $numbers] = $this->episodesFromName($row->filename);
            $identity[$row->id] = ['season' => $season, 'episodes' => $numbers, 'name' => ''];
        }

        return $identity;
    }

    /**
     * The season and episodes a video's own name states. Only a notation that carries a
     * season counts, because a lone number in a video's name is as often a year or a part.
     *
     * @return array{0: int|null, 1: list<int>}
     */
    private function episodesFromName(string $fileName): array
    {
        $references = array_values(array_filter(
            $this->episodeParser->parse($fileName),
            static fn(EpisodeReference $reference): bool => $reference->notation->carriesSeason(),
        ));
        if ($references === []) {
            return [null, []];
        }

        $numbers = array_values(array_unique(array_map(static fn(EpisodeReference $reference): int => $reference->episode, $references)));

        return [$references[0]->season, $numbers];
    }

    /**
     * @param list<MediaInfoText> $tracks
     * @return list<SubtitleSource>
     */
    private function embedded(InventoryVideoRow $row, array $tracks): array
    {
        $fingerprint = new SourceFingerprint($row->fileSize, $row->fileMtime);
        $sources = [];
        foreach ($tracks as $track) {
            $title = trim((string) $track->title);
            $language = trim((string) $track->language);
            $sources[] = $this->factory->embedded(
                videoId: $row->id,
                videoPath: $row->filePath,
                uniqueId: SubtitleSource::uidOf($track),
                streamOrder: $track->streamOrder,
                title: $title,
                language: strtolower($language) === 'und' ? '' : $language,
                languageCode: self::languageCode($language, $track->languageNormalized),
                flags: [
                    'forced' => $track->forced === true,
                    'default' => $track->default === true,
                    'hearingImpaired' => ServiceKind::contains($track->serviceKind, 'HI') || preg_match(self::HEARING_IMPAIRED_TITLE, $title) === 1,
                    'hearingImpairedFlag' => ServiceKind::contains($track->serviceKind, 'HI'),
                    'commentary' => ServiceKind::contains($track->serviceKind, 'C') || preg_match(self::COMMENTARY_TITLE, $title) === 1,
                    'visualImpaired' => ServiceKind::contains($track->serviceKind, 'VI'),
                    'original' => ServiceKind::contains($track->serviceKind, 'O'),
                ],
                format: SubtitleFormat::fromMediaInfo($track->format, $track->codecId),
                formatName: trim((string) $track->format),
                cueCount: $track->elementCount,
                videoFingerprint: $fingerprint,
            );
        }

        usort($sources, static fn(SubtitleSource $left, SubtitleSource $right): int => ($left->streamOrder ?? PHP_INT_MAX) <=> ($right->streamOrder ?? PHP_INT_MAX));

        return $sources;
    }

    /**
     * The two-letter code a chip shows: the normalized code MediaInfo stored, or the
     * primary subtag of the raw tag, or empty for a track with no language.
     */
    private static function languageCode(string $language, ?string $normalized): string
    {
        $code = strtolower(trim((string) $normalized));
        if ($code !== '') {
            return $code;
        }

        $primary = strtolower(explode('-', $language)[0]);
        if (preg_match('/^[a-z]{2,3}$/', $primary) !== 1 || in_array($primary, ['und', 'zxx', 'mis', 'mul'], true)) {
            return '';
        }

        return $primary;
    }

    /**
     * @param list<SubtitleSource> $sources
     * @return list<SubtitleSource>
     */
    private static function sortedExternals(array $sources): array
    {
        usort($sources, static fn(SubtitleSource $left, SubtitleSource $right): int => strnatcasecmp($left->fileName, $right->fileName));

        return $sources;
    }

    /** @return list<string> */
    public function videoExtensions(): array
    {
        return array_values(array_map(strtolower(...), $this->extensionGroups->getMergedGroups()['video'] ?? []));
    }
}
