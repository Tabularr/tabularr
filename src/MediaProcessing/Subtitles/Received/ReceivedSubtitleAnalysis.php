<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Received;

use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Inventory\VideoMatchCandidate;
use App\MediaProcessing\Subtitles\Inventory\VideoMatcher;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNamer;

/** Describes a complete received subtitle against the videos in the current scope. */
final readonly class ReceivedSubtitleAnalysis
{
    public function __construct(
        private ReceivedSubtitleStaging $staging,
        private VideoMatcher $matcher,
        private SubtitleNameParser $nameParser,
        private CueListLoader $cueLoader,
        private TextLanguageDetector $languageDetector,
        private ResultHandler $resultHandler,
        private UnreachableRootGuard $rootGuard,
    ) {}

    /** @return Result<array<string, mixed>> */
    public function analyze(ReceivedSubtitleFile $file, SubtitleInventory $inventory, ?int $placedVideoId = null): Result
    {
        if (!$this->staging->isComplete($file)) {
            return Result::invalidArgumentFailure('The received subtitle is still transferring.', LogLevel::Notice);
        }
        $contents = @file_get_contents($this->staging->pathFor($file));
        if ($contents === false) {
            return Result::fileSystemFailure('The received subtitle could not be read.');
        }
        $parsed = $this->cueLoader->fromText($contents, pathinfo($file->name, PATHINFO_EXTENSION), $file->name)
            ->log($this->resultHandler, __METHOD__);
        if ($parsed->isFailure()) {
            return $parsed;
        }
        $cues = $parsed->getValue();
        $texts = array_map(static fn(Cue $cue): string => $cue->text, $cues->cues);
        $detected = $this->languageDetector->detect(implode("\n", $texts));
        $tags = $this->nameParser->parse($file->name);

        $candidates = array_map(static fn(VideoSubtitles $video): VideoMatchCandidate => new VideoMatchCandidate(
            $video->videoId,
            pathinfo($video->path, PATHINFO_FILENAME),
            $video->season,
            $video->episodes,
        ), $inventory->videos);
        $match = $this->matcher->match($file->name, $candidates, $placedVideoId);
        $video = count($match->videos) === 1
            ? self::videoById($inventory, $match->videos[0]->videoId)
            : null;
        $languageCode = $tags->languageCode !== '' ? $tags->languageCode : ($detected->isReliable() ? strtolower((string) $detected->language) : '');
        $targetName = $video === null ? null : $this->targetName($video, $file->name, $languageCode, $tags->forced, $tags->hearingImpaired, $tags->commentary, $tags->default);

        return Result::successWithArray([
            'id' => $file->id,
            'session_key' => $file->sessionKey,
            'name' => $file->name,
            'size' => $file->size,
            'sha256' => hash('sha256', $contents),
            'video_id' => $video?->videoId,
            'video_path' => $video?->path,
            'match_reason' => $video === null ? ($match->reason !== '' ? $match->reason : 'Several videos share that name.') : $match->evidence?->label(),
            'name_language' => $tags->languageCode,
            'text_language' => $detected->language === null ? null : strtolower($detected->language),
            'text_language_confidence' => $detected->confidence,
            'text_language_reliable' => $detected->isReliable(),
            'forced' => $tags->forced,
            'hearing_impaired' => $tags->hearingImpaired,
            'commentary' => $tags->commentary,
            'default' => $tags->default,
            'cue_count' => $cues->count(),
            'first_cue_ms' => $cues->firstStartMs(),
            'last_cue_ms' => $cues->lastEndMs(),
            'target_name' => $targetName,
            // Asked from a child on a share, so a silent share reads the name as free.
            'name_taken' => $video !== null && $targetName !== null && is_array($this->rootGuard->answer(DiskOps::STAT, dirname($video->path) . '/' . $targetName)),
        ], 'Received subtitle analyzed.', LogLevel::Debug);
    }

    private static function videoById(SubtitleInventory $inventory, ?int $videoId): ?VideoSubtitles
    {
        foreach ($inventory->videos as $video) {
            if ($video->videoId === $videoId) {
                return $video;
            }
        }

        return null;
    }

    private function targetName(
        VideoSubtitles $video,
        string $receivedName,
        string $languageCode,
        bool $forced,
        bool $hearingImpaired,
        bool $commentary,
        bool $default,
    ): string {
        return SubtitleFileNamer::compose(
            pathinfo($video->path, PATHINFO_FILENAME),
            $languageCode,
            $forced,
            $hearingImpaired,
            $commentary,
            $default,
            strtolower(pathinfo($receivedName, PATHINFO_EXTENSION)),
        );
    }
}
