<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Files\FileExtension;
use App\Core\Files\WritePolicy;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\UnmatchedSubtitle;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;

/**
 * Turns a subtitle inventory into the rows of the Edit Subtitles tree.
 *
 * Every applicability decision the page shows is made here, so the page only counts: each
 * row carries every action's refusal, and a refused write on the video's library refuses
 * every action with the library's reason.
 */
final readonly class SubtitleTreePresenter
{
    public const string NO_LANGUAGE = '??';

    /** The tooltip of the status of a track a task wrote into a copy of the video that waits in Staged Files. */
    public const string WAITING_TRACK = 'A task wrote this track into a copy of the video that waits in *Staged Files*. Correct it in the *Spelling* or the *Edit* step, then accept the copy on the *Staged Files* page.';

    public function __construct(
        private SubtitleActionRules $rules,
        private WritePolicy $writePolicy,
        private LanguageUtils $languageUtils,
        private SubtitleInventoryFactory $factory,
    ) {}

    /**
     * The tree for an inventory opens every video. `$details` holds each video's text facts,
     * `$openedPaths` the subtitle files the modal was opened on, and `$openedKeys` the
     * embedded tracks, by {@see SubtitleSource::key()}.
     *
     * @param array<int, array<string, SubtitleSourceDetails>> $details
     * @param list<string> $openedPaths
     * @param list<string> $openedKeys
     */
    public function present(SubtitleInventory $inventory, int $limit, array $details = [], array $openedPaths = [], array $openedKeys = []): SubtitleTree
    {
        $opened = self::openedKeys($openedPaths);
        $writeRefusals = [];
        $videos = [];
        $languages = [];
        foreach ($inventory->videos as $video) {
            $folder = dirname($video->path);
            $writeRefusals[$folder] ??= $this->writePolicy->verdictFor($video->path)->message;
            $row = $this->video($video, $writeRefusals[$folder], $details[$video->videoId] ?? null);
            foreach ($row->tracks as $track) {
                if (count($track->languageCodes) <= 1) {
                    $languages[$track->languageCodes[0] ?? self::NO_LANGUAGE] ??= $track->languageName !== '' ? $track->languageName : 'No language';
                    continue;
                }
                foreach ($track->languageCodes as $code) {
                    $languages[$code] ??= $this->languageUtils->displayName($code);
                }
            }
            $videos[] = $row;
        }
        asort($languages, SORT_NATURAL | SORT_FLAG_CASE);

        return new SubtitleTree(
            videos: $videos,
            unmatched: array_map(static fn(UnmatchedSubtitle $file): array => [
                'fileName' => $file->fileName(),
                'reason' => $file->match->reason,
                'opened' => $opened !== [] && isset($opened[PathNormalizer::onDiskKey($file->path)]),
            ], $inventory->unmatched),
            unlistedFolders: $inventory->unlistedFolders,
            truncated: $inventory->truncated,
            limit: $limit,
            languages: $languages,
            openedIds: self::openedIds($inventory, $opened, array_fill_keys($openedKeys, true)),
        );
    }

    /**
     * The paths as a set. The list holds a VobSub pair under its `.idx`, so a `.sub` also
     * names the `.idx` beside it.
     *
     * @param list<string> $paths
     * @return array<string, true>
     */
    private static function openedKeys(array $paths): array
    {
        $keys = [];
        foreach ($paths as $path) {
            $keys[PathNormalizer::onDiskKey($path)] = true;
            if (strtolower(FileExtension::of($path)) === 'sub') {
                $keys[PathNormalizer::onDiskKey(substr($path, 0, -3) . 'idx')] = true;
            }
        }

        return $keys;
    }

    /**
     * The rows of the opened subtitle files and embedded tracks, in the tree's order. A file
     * two videos share is opened under the first, so an action takes it once.
     *
     * @param array<string, true> $opened
     * @param array<string, true> $openedTracks
     * @return list<string>
     */
    private static function openedIds(SubtitleInventory $inventory, array $opened, array $openedTracks): array
    {
        $ids = [];
        foreach ($opened === [] && $openedTracks === [] ? [] : $inventory->videos as $video) {
            foreach ($video->sources as $source) {
                // An embedded track, and a file that waits in Staged Files, are opened by their key.
                if (!$source->isExternal() || $source->isWaiting()) {
                    if (isset($openedTracks[$source->key()])) {
                        $ids[$source->key()] ??= self::shortId($source);
                    }
                    continue;
                }
                $key = PathNormalizer::onDiskKey($source->path);
                if (isset($opened[$key])) {
                    $ids[$key] ??= self::shortId($source);
                }
            }
        }

        return array_values($ids);
    }

    /** @param array<string, SubtitleSourceDetails>|null $details */
    private function video(VideoSubtitles $video, string $writeRefusal, ?array $details): SubtitleTreeVideo
    {
        $stem = pathinfo($video->fileName(), PATHINFO_FILENAME);
        $title = $video->entryTitle !== '' ? $video->entryTitle : ($video->titleName !== '' ? $video->titleName : $stem);
        $tracks = array_map(
            fn(SubtitleSource $source): SubtitleTreeTrack => $this->track($source, $video, $writeRefusal, $details[$source->key()] ?? null),
            $video->sources,
        );

        return new SubtitleTreeVideo(
            videoId: $video->videoId,
            code: $video->episodeCode(),
            title: $title,
            fileName: $video->fileName(),
            tracks: $tracks,
            open: true,
            detailsRead: $details !== null,
        );
    }

    private function track(SubtitleSource $source, VideoSubtitles $video, string $writeRefusal, ?SubtitleSourceDetails $details): SubtitleTreeTrack
    {
        $runtimeSeconds = $video->runtimeSeconds;
        $fingerprint = $details?->fingerprint();
        if ($fingerprint !== null) {
            $source = $this->factory->withDetails($source, $fingerprint, $details?->cueCount);
        }
        $languageName = $source->languageName($this->languageUtils);
        $readsAs = $details === null ? '' : $details->readsAs;

        return new SubtitleTreeTrack(
            key: $source->key(),
            id: self::shortId($source),
            external: $source->isExternal(),
            name: $source->isExternal() ? $source->nameSuffix : $source->title,
            trackNumber: $source->streamOrder,
            fileName: $source->fileName,
            languageCodes: $source->languageCodes(),
            languageName: $languageName,
            default: $source->default,
            forced: $source->forced,
            hearingImpaired: $source->hearingImpaired,
            commentary: $source->commentary,
            formatLabel: $source->format->label(),
            cueCount: $source->cueCount,
            imageBased: $source->isImageBased(),
            readsAsWarning: $readsAs !== '',
            statuses: $this->statuses($source, $runtimeSeconds, $details),
            refusals: $this->rules->refusals($source, $writeRefusal, $video->path, $video),
            hearingImpairedFlag: $source->hearingImpairedFlag,
            subtitleFileId: $source->isExternal() ? $source->subtitleFileId : null,
            conversions: $this->rules->conversions($source, $video->path),
        );
    }

    /**
     * The video's id and a hash of the source's key. It stays the same when the tree is
     * rendered again, so a check mark survives a refresh of the rows.
     */
    private static function shortId(SubtitleSource $source): string
    {
        return $source->videoId . '-' . substr(hash('xxh64', $source->key()), 0, 10);
    }

    /** @return list<array{kind: string, label: string, title: string}> */
    private function statuses(SubtitleSource $source, ?float $runtimeSeconds, ?SubtitleSourceDetails $details): array
    {
        $statuses = [];
        if ($source->isWaiting()) {
            $statuses[] = ['kind' => 'waiting', 'label' => 'Waiting in Staged Files', 'title' => $source->isWaitingTrack()
                ? NameMark::fromStars(self::WAITING_TRACK)
                : NameMark::fromStars('Tesseract read this file from pictures. Correct it in the *Spelling* or the *Edit* step, then accept it on the *Staged Files* page.')];
        }
        if ($details !== null && $details->unreadable !== '') {
            $statuses[] = ['kind' => 'unreadable', 'label' => 'Unreadable', 'title' => $details->unreadable];
        }
        if ($details !== null && $details->readsAs !== '') {
            $name = $this->languageUtils->displayName($details->readsAs);
            $statuses[] = ['kind' => 'reads-as', 'label' => 'Reads as ' . $details->readsAs, 'title' => 'Its text reads as ' . ($name !== '' ? $name : $details->readsAs) . '.'];
        }
        if ($source->isExternal() && $source->evidence?->followsVideoName() === false) {
            $statuses[] = ['kind' => 'name', 'label' => 'Name differs', 'title' => "The name does not follow the video's name, so a media server may not attach it. It matched this video by " . $source->evidence->label() . '.'];
        }
        if (!$source->forced && $source->hasFewCues($runtimeSeconds)) {
            $statuses[] = ['kind' => 'few', 'label' => 'Few cues', 'title' => 'Few cues for the runtime. It may be forced.'];
        }
        if ($source->isImageBased()) {
            $statuses[] = ['kind' => 'image', 'label' => 'Image-based', 'title' => 'Its cues are pictures, so it has no text.'];
        }

        return $statuses;
    }
}
