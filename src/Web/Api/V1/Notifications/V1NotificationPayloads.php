<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Notifications;

use App\Core\Health\HealthIssue;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Notifications\NotificationEvent;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationPathDialect;
use App\Notifications\NotificationPayloads;
use App\Notifications\NotificationScanCounts;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedCopyVideos;
use App\Web\Api\CallerPathTranslator;
use App\Web\Api\V1\Queries\FileQuery;
use App\Web\Api\V1\Queries\FileRecord;
use App\Web\Api\V1\Queries\JobFileQuery;
use App\Web\Api\V1\Queries\LibraryQuery;
use App\Web\Api\V1\Queries\TitleQuery;
use App\Web\Api\V1\Queries\VolumeQuery;
use App\Web\Api\V1\Resources\FileResource;
use App\Web\Api\V1\Resources\HealthResource;
use App\Web\Api\V1\Resources\JobResource;
use App\Web\Api\V1\Resources\TitleResource;

/**
 * Renders each event's `data` with the v1 resource classes and readers, so a notification
 * carries the shape `GET /api/v1/...` answers for the same record.
 *
 * Paths go through {@see CallerPathTranslator}: unchanged for the server's dialect, and the
 * install's table then the target's rules for a caller's. Each type's shape is its entry under
 * `webhooks` in `api/openapi.yaml`. The task, title, entry and library names beside the ids are
 * read here, so they are the names true when the event is written.
 */
final class V1NotificationPayloads implements NotificationPayloads
{
    public function __construct(
        private readonly TaskJobRepository $jobs,
        private readonly JobResource $jobResource,
        private readonly FileQuery $files,
        private readonly TitleQuery $titles,
        private readonly LibraryQuery $libraries,
        private readonly VolumeQuery $volumes,
        private readonly JobFileQuery $jobFiles,
        private readonly CallerPathTranslator $paths,
        private readonly StagedCopyVideos $stagedCopyVideos,
    ) {}

    public function render(NotificationEvent $event, NotificationPathDialect $dialect): Result
    {
        $subject = $event->subject;

        return match ($event->type) {
            NotificationEventType::TaskFinished, NotificationEventType::TaskFailed => $this->job(Cast::toInt($subject['jobId'] ?? 0)),
            NotificationEventType::FileChanged => $this->fileChange($subject, $this->pathFunction($dialect)),
            NotificationEventType::TitleAdded => $this->title(Cast::toInt($subject['titleId'] ?? 0), $this->pathFunction($dialect)),
            NotificationEventType::ScanFinished => $this->scan($subject),
            NotificationEventType::HealthAlert => $this->healthIssue($subject['issue'] ?? null),
            NotificationEventType::EpisodeMismatch => $this->rendered([
                'mediaServer'    => Cast::toString($subject['mediaServer'] ?? ''),
                'anotherEpisode' => Cast::toInt($subject['anotherEpisode'] ?? 0),
                'notMatched'     => Cast::toInt($subject['notMatched'] ?? 0),
                'series'         => Cast::toInt($subject['series'] ?? 0),
                'firstFiles'     => Cast::toStringList($subject['firstFiles'] ?? null),
            ]),
            NotificationEventType::UpdateAvailable => $this->rendered([
                'currentVersion' => Cast::toString($subject['currentVersion'] ?? ''),
                'latestVersion'  => Cast::toString($subject['latestVersion'] ?? ''),
                'channel'        => Cast::toString($subject['channel'] ?? ''),
                'notesUrl'       => Cast::toStringOrNull($subject['notesUrl'] ?? null),
            ]),
            NotificationEventType::Test => $this->rendered([
                'target' => ['id' => Cast::toInt($subject['targetId'] ?? 0), 'name' => Cast::toString($subject['targetName'] ?? '')],
            ]),
        };
    }

    public function titlesOf(array $fileIds): Result
    {
        return $this->files->titleIdsOf($fileIds);
    }

    /**
     * The job, and its target paths as they are after the run: a file the run wrote under a new
     * name reads with that name. They stay in the server's view, as `job.targetPaths` does. A run
     * that takes copies of videos that wait in Staged Files also names the video of each copy, so a
     * message names the video rather than the name the copy waits under.
     *
     * @return Result<array<string, mixed>>
     */
    private function job(int $jobId): Result
    {
        $found = $this->jobs->getById($jobId);
        if ($found->isFailure()) {
            return $found;
        }
        $job = $found->getValue();
        $outputs = $this->jobFiles->outputPaths($jobId, $job->targetPaths);
        if ($outputs->isFailure()) {
            return $outputs;
        }
        $outputPaths = $outputs->getValue();

        $videos = $this->stagedCopyVideos->ofJob($job);
        $copyVideos = [];
        foreach ($job->targetPaths as $path) {
            $video = $videos[PathNormalizer::onDiskKey($path)] ?? null;
            if ($video !== null) {
                $copyVideos[$path] = $video;
            }
        }

        return $this->rendered([
            'job'                 => $this->jobResource->toArray($job),
            'targetPathsAfterRun' => array_map(static fn(string $path): string => $outputPaths[$path] ?? $path, $job->targetPaths),
            ...($copyVideos === [] ? [] : ['stagedCopyVideos' => $copyVideos]),
        ]);
    }

    /**
     * @param array<string, mixed> $subject
     * @param \Closure(string): string $path
     * @return Result<array<string, mixed>>
     */
    private function fileChange(array $subject, \Closure $path): Result
    {
        $files = [];
        $records = [];
        foreach (Cast::toPositiveIntList($subject['fileIds'] ?? []) as $fileId) {
            $found = $this->files->find($fileId);
            if ($found->isFailure()) {
                return $found;
            }
            $record = $found->getValue();
            if ($record === null) {
                return $this->missing('file', $fileId);
            }
            $records[] = $record;
            $files[] = FileResource::toArray($record, $path);
        }
        $previousFileId = Cast::toPositiveIntOrNull($subject['previousFileId'] ?? null);
        $named = $records[0] ?? null;
        if ($named === null && $previousFileId !== null) {
            $previous = $this->files->find($previousFileId);
            if ($previous->isFailure()) {
                return $previous;
            }
            $named = $previous->getValue();
        }
        $names = $this->namesOf($named);
        if ($names->isFailure()) {
            return $names;
        }

        return $this->rendered([
            'change'         => Cast::toString($subject['change'] ?? ''),
            'jobId'          => Cast::toInt($subject['jobId'] ?? 0),
            'taskKey'        => Cast::toString($subject['taskKey'] ?? ''),
            'taskName'       => Cast::toString($subject['taskName'] ?? ''),
            'fileName'       => Cast::toString($subject['fileName'] ?? ''),
            'previousFileId' => $previousFileId,
            'files'          => $files,
            ...$names->getValue(),
        ]);
    }

    /**
     * The title, entries and library of the file a change names, each null or empty when the
     * file has none. A trash names the version it ended, since it produced none.
     *
     * @return Result<array<string, mixed>>
     */
    private function namesOf(?FileRecord $file): Result
    {
        $title = null;
        if ($file?->titleId !== null) {
            $found = $this->titles->find($file->titleId);
            if ($found->isFailure()) {
                return $found;
            }
            $record = $found->getValue();
            $title = $record === null ? null : ['id' => $record->id, 'kind' => $record->kind, 'name' => $record->name, 'year' => $record->year];
        }
        $entries = [];
        foreach ($file === null ? [] : $file->entryIds as $entryId) {
            $entry = $this->volumes->findEntry($entryId);
            if ($entry->isFailure()) {
                return $entry;
            }
            $record = $entry->getValue();
            if ($record === null) {
                continue;
            }
            $volume = $this->volumes->findVolume($record->volumeId);
            if ($volume->isFailure()) {
                return $volume;
            }
            $entries[] = ['id' => $record->id, 'volumeNumber' => $volume->getValue()?->number, 'volumeRelease' => $volume->getValue()?->release, 'number' => $record->number, 'name' => $record->name];
        }
        $library = $this->library($file?->libraryId);
        if ($library->isFailure()) {
            return $library;
        }

        return $this->rendered(['title' => $title, 'entries' => $entries, 'library' => $library->getValue() === [] ? null : $library->getValue()]);
    }

    /**
     * A library's key and name, or an empty array for no id or a library that is gone.
     *
     * @return Result<array<string, mixed>>
     */
    private function library(?int $libraryId): Result
    {
        if ($libraryId === null || $libraryId < 1) {
            return $this->rendered([]);
        }
        $found = $this->libraries->find($libraryId);
        if ($found->isFailure()) {
            return $found;
        }
        $record = $found->getValue();

        return $this->rendered($record === null ? [] : ['key' => $record->key, 'name' => $record->name]);
    }

    /**
     * @param \Closure(string): string $path
     * @return Result<array<string, mixed>>
     */
    private function title(int $titleId, \Closure $path): Result
    {
        $found = $this->titles->find($titleId);
        if ($found->isFailure()) {
            return $found;
        }
        $record = $found->getValue();
        if ($record === null) {
            return $this->missing('title', $titleId);
        }
        $libraryPaths = $this->libraries->activePaths();
        if ($libraryPaths->isFailure()) {
            return $libraryPaths;
        }
        $libraryPath = LibraryQuery::libraryOf($record->path, $libraryPaths->getValue());
        $library = $this->library($libraryPath?->libraryId);
        if ($library->isFailure()) {
            return $library;
        }

        return $this->rendered([
            'title'   => TitleResource::toArray($record, $libraryPath?->libraryKey, $path),
            'library' => $library->getValue() === [] ? null : $library->getValue(),
        ]);
    }

    /**
     * @param array<string, mixed> $subject
     * @return Result<array<string, mixed>>
     */
    private function scan(array $subject): Result
    {
        $jobId = Cast::toInt($subject['jobId'] ?? 0);
        $job = $this->jobs->getById($jobId);
        if ($job->isFailure()) {
            return $job;
        }
        $counts = $subject['counts'] ?? null;
        if (!$counts instanceof NotificationScanCounts) {
            return Result::logicFailure('The scan.finished event of job ' . $jobId . ' carries no counts.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        $libraries = [];
        foreach (Cast::toPositiveIntList($subject['libraryIds'] ?? []) as $libraryId) {
            $library = $this->library($libraryId);
            if ($library->isFailure()) {
                return $library;
            }
            if ($library->getValue() !== []) {
                $libraries[] = $library->getValue();
            }
        }

        return $this->rendered([
            'job'        => $this->jobResource->toArray($job->getValue()),
            'libraryKeys' => array_column($libraries, 'key'),
            'libraries'  => $libraries,
            'counts'     => [
                'filesScanned'       => $counts->filesScanned,
                'filesAdded'         => $counts->filesAdded,
                'filesChanged'       => $counts->filesChanged,
                'filesRenamed'       => $counts->filesRenamed,
                'filesMoved'         => $counts->filesMoved,
                'filesMissing'       => $counts->filesMissing,
                'titlesAdded'        => $counts->titlesAdded,
                'titlesNotAnnounced' => $counts->titlesNotAnnounced,
            ],
        ]);
    }

    /** @return Result<array<string, mixed>> */
    private function healthIssue(mixed $issue): Result
    {
        if (!$issue instanceof HealthIssue) {
            return Result::logicFailure('A health.alert event carries no issue.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $this->rendered(['issue' => HealthResource::issue($issue)]);
    }

    /** @return \Closure(string): string */
    private function pathFunction(NotificationPathDialect $dialect): \Closure
    {
        return $dialect->serverPaths
            ? static fn(string $path): string => $path
            : $this->paths->toCallerThrough($dialect->pathMappings);
    }

    /** @return Result<never> */
    private function missing(string $what, int $id): Result
    {
        return Result::fileNotFoundFailure('No ' . $what . ' has the ID ' . $id . ', so its notification was not sent.', LogLevel::Warning)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, mixed> $data
     * @return Result<array<string, mixed>>
     */
    private function rendered(array $data): Result
    {
        /** @var Result<array<string, mixed>> $result */
        $result = Result::successWithArray($data, 'Notification payload rendered.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
        return $result;
    }
}
