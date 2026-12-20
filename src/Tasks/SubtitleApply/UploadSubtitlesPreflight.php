<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\Core\Files\LongNamePolicy;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Files\LiveFileFinder;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\Library\TitleTags\TitleTagPolicyService;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleStaging;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Plans\UploadSubtitleEntry;
use App\Tasks\Plans\UploadSubtitlesPlan;
use App\Tasks\User\Subtitles\UploadSubtitles;

/**
 * The Upload action of Edit Subtitles step 2: which received files still upload as they
 * were reviewed, and the launch of Upload Subtitles for them.
 *
 * Only files this browser session received count. An entry whose file or video changed
 * after analysis is refused under `received:{id}` with its reason, and the other
 * entries still launch. The launched plan holds only the accepted entries, never the raw
 * request body.
 */
final readonly class UploadSubtitlesPreflight
{
    public function __construct(
        private ReceivedSubtitleStaging $staging,
        private MediaFileRepository     $mediaFiles,
        private LibraryPathGuard        $libraryPathGuard,
        private WritePolicy             $writePolicy,
        private TaskRegistry            $taskRegistry,
        private TaskHandler             $taskHandler,
        private ResultHandler           $resultHandler,
        private LoggerInterface         $logger,
        private LongNamePolicy          $namePolicy,
        private TitleTagPolicyService   $titleTagPolicies,
        private LiveFileFinder          $liveFiles,
    ) {}

    /**
     * The route of the entries that still hold, and each refused entry with its reason. A
     * plan that does not parse is a failure.
     *
     * @param array<string, mixed> $raw
     * @return Result<SubtitleApplyRouting>
     */
    public function route(array $raw, string $sessionId): Result
    {
        $parsed = UploadSubtitlesPlan::fromArray($raw)->log($this->resultHandler, __METHOD__);
        if ($parsed->isFailure()) {
            return $parsed;
        }
        $plan = $parsed->getValue();
        $rawEntries = is_array($raw['entries'] ?? null) ? array_values($raw['entries']) : [];
        $accepted = [];
        $keys = [];
        $refused = [];
        foreach ($plan->entries() as $index => $entry) {
            if (!$entry instanceof UploadSubtitleEntry) {
                return Result::invalidArgumentFailure('The upload contains an unexpected entry.', LogLevel::Notice)->withCategory(LogChannel::SUBTITLE_APPLY);
            }
            $key = 'received:' . $entry->receivedId;
            $now = $this->replacementOf($entry);
            if ($now !== null) {
                $rawEntries[$index] = ['video_id' => $now->id, 'video_path' => $now->filePath] + (array) $rawEntries[$index];
            }
            $refusal = $this->refusal($entry, $sessionId, $now);
            if ($refusal !== null) {
                $refused[] = ['key' => $key, 'reason' => $refusal];
                continue;
            }
            $keys[] = $key;
            $accepted[] = $rawEntries[$index];
        }
        if ($accepted === []) {
            return Result::successWithObject(new SubtitleApplyRouting([], $refused), 'No received subtitle can be uploaded.', LogLevel::Debug)
                ->withCategory(LogChannel::SUBTITLE_APPLY);
        }

        $definition = $this->taskRegistry->forClass(UploadSubtitles::class);
        if ($definition === null) {
            return Result::dependencyFailure(NameMark::fromStars('*Upload Subtitles* is not available.'))->withCategory(LogChannel::SUBTITLE_APPLY);
        }
        $route = new SubtitleApplyRoute(
            SubtitleOrigin::External,
            $definition->getKey(),
            $definition->getLabel(),
            $keys,
            count($keys),
            [
                'version' => $raw['version'] ?? null,
                'entries' => $accepted,
                'ask_connections_to_rescan' => $plan->askConnections,
            ],
        );

        return Result::successWithObject(new SubtitleApplyRouting([$route], $refused), 'Received subtitle upload is ready.', LogLevel::Debug)
            ->withCategory(LogChannel::SUBTITLE_APPLY);
    }

    /**
     * Routes the upload and launches the task for the entries that still hold. The routing
     * it returns names the job, or the launch error on its route, or no route at all when
     * every entry was refused.
     *
     * @param array<string, mixed> $raw
     * @return Result<SubtitleApplyRouting>
     */
    public function apply(array $raw, string $sessionId): Result
    {
        $routing = $this->route($raw, $sessionId);
        if ($routing->isFailure()) {
            return $routing;
        }
        $route = $routing->getValue()->routes[0] ?? null;
        if ($route === null) {
            return $routing;
        }

        $launch = $this->taskHandler->launch([
            'task_key' => $route->taskKey,
            'plan' => $route->plan,
            'trigger_source' => 'manual',
        ])->log($this->resultHandler, __METHOD__);
        if ($launch->isFailureOrNoOp()) {
            $this->logger->warning('Received subtitle upload could not launch: ' . $launch->getMessage(), LogChannel::SUBTITLE_APPLY);
            return Result::successWithObject($routing->getValue()->withRoutes([$route->failed($launch->getMessage())]), 'Upload not launched.', LogLevel::Debug)
                ->withCategory(LogChannel::SUBTITLE_APPLY);
        }
        $job = $launch->getValue();
        $launched = $route->launched(is_array($job) ? Cast::toStringKeyedArray($job, castIntegerKeys: true) : ['value' => $job]);

        return Result::successWithObject($routing->getValue()->withRoutes([$launched]), 'Upload launched.', LogLevel::Debug)
            ->withCategory(LogChannel::SUBTITLE_APPLY);
    }

    /** The video that took the place of the reviewed one while the review was open, or null when none did. */
    private function replacementOf(UploadSubtitleEntry $entry): ?MediaFile
    {
        $line = $this->liveFiles->currentOf($entry->videoId)->log($this->resultHandler, __METHOD__);

        return $line->isSuccess() ? (array_last($line->getValue()) ?? null) : null;
    }

    /**
     * Why this entry can no longer be uploaded as it was reviewed, or null when it can. A video that
     * took the place of the reviewed one takes the subtitle while its name is the one the person read
     * in the review, whatever its extension, because the subtitle is named after it.
     */
    private function refusal(UploadSubtitleEntry $entry, string $sessionId, ?MediaFile $now): ?string
    {
        $found = $this->staging->findForSession($sessionId, $entry->receivedId);
        if ($found->isFailure() || $found->getValue()->sessionKey !== $entry->sessionKey
            || $found->getValue()->name !== $entry->sourceName
            || $found->getValue()->size !== $entry->sourceSize
            || !$this->staging->isComplete($found->getValue())) {
            return 'The received subtitle is missing or still transferring.';
        }
        $hash = @hash_file('sha256', $this->staging->pathFor($found->getValue()));
        if (!is_string($hash) || !hash_equals($entry->sourceSha256, $hash)) {
            return 'The received subtitle changed after analysis. Analyze it again.';
        }
        if ($now !== null) {
            return PathNormalizer::equalsOnDisk(self::withoutExtension($now->filePath), self::withoutExtension($entry->videoPath))
                ? $this->folderRefusal($entry)
                : 'Its video was replaced by a file with another name. Check the new name of the subtitle, then upload it again.';
        }
        $videoRead = $this->mediaFiles->findMediaFileById($entry->videoId)->log($this->resultHandler, __METHOD__);
        if ($videoRead->isFailure()) {
            return 'The database did not answer about its video, so the subtitle was not uploaded.';
        }
        $video = $videoRead->getValue();
        if ($video === null || $video['deleted_at'] !== null || $video['file_path'] !== $entry->videoPath
            || !is_file($entry->videoPath)) {
            return 'Its video changed after analysis. Analyze the subtitle again.';
        }

        return $this->folderRefusal($entry);
    }

    private static function withoutExtension(string $path): string
    {
        return dirname($path) . '/' . pathinfo($path, PATHINFO_FILENAME);
    }

    /** Why the video's folder cannot take this subtitle, or null when it can. */
    private function folderRefusal(UploadSubtitleEntry $entry): ?string
    {
        $folder = dirname($entry->videoPath);
        if (!$this->libraryPathGuard->isWithin($folder, $this->libraryPathGuard->libraryRoots())
            || $this->writePolicy->verdictFor($folder)->isRefused()) {
            return 'The video folder cannot receive a subtitle.';
        }

        if ($entry->onConflict === 'replace' && is_file(WindowsLongPath::forPhp($entry->targetPath()))) {
            $protection = $this->titleTagPolicies->protectionFromReplacement($entry->targetPath())->log($this->resultHandler, __METHOD__);
            if ($protection->isFailure()) {
                return 'The safety policies could not be read.';
            }
            $named = $protection->getValue();
            if ($named !== null) {
                return sprintf('The safety policy "%s" protects the file it would replace.', $named->policyName);
            }
        }

        $fitted = $this->namePolicy->fit($entry->targetPath(), pairedSidecar: true)->log($this->resultHandler, __METHOD__);
        return $fitted->isFailure() ? $fitted->getMessage() : null;
    }

}
