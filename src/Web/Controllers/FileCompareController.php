<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\Models\MediaInfoRecord;
use App\Streaming\HlsSubject;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputLocator;
use App\Tasks\Staging\StagedOutputRepository;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\MediaHistoryPresenter;
use App\Web\Presenters\MediaInfoCompare\CompareSource;
use App\Web\Presenters\MediaInfoCompare\MediaInfoComparePresenter;
use App\Web\Presenters\NfoCompare\NfoCompareDiff;
use App\Web\Presenters\StagedChangesPresenter;
use App\Web\Services\Files\MediaInfoVersionReader;
use App\Web\Services\Files\NfoCompareReader;
use App\Web\Services\Files\PlaybackSource;
use App\Web\Services\Files\PlaybackSubjects;
use App\Web\Services\Files\SubtitleCompareReader;
use App\Web\Services\Files\SubtitleOutputCompareReader;
use App\Web\Services\Files\VersionMediaInfo;
use App\Web\Services\Files\WrittenFileReader;
use App\Web\Services\MediaTableService;
use App\Web\Templating\ViewRenderer;

/**
 * The compare dialog: what changed between two versions of one file, read only.
 *
 * History, the task monitor and /staged open it. The two versions must belong to one file's
 * history, which also names each version, its state and the task that made the newer one.
 * A sidecar subtitle opens the subtitle compare and a video or audio file the MediaInfo
 * compare. A split's parts are not versions of the original, so a part is accepted when the
 * run that split the Before recorded it, and the compare shows every part of that run. A dry run of
 * Write NFO Files opens its own compare, of the file as it is and as the run would write it, and a
 * real run of Write NFO Files or Write Plexmatch Files opens each file it wrote, read only.
 */
final class FileCompareController
{
    public function __construct(
        private readonly MediaTableService         $mediaTableService,
        private readonly MediaHistoryPresenter     $historyPresenter,
        private readonly SubtitleCompareReader     $subtitleCompare,
        private readonly MediaInfoVersionReader    $mediaInfo,
        private readonly MediaInfoComparePresenter $mediaInfoCompare,
        private readonly MediaInfoHistory          $mediaInfoHistory,
        private readonly TaskFileHistoryRepository $taskFiles,
        private readonly MediaFileRepository       $mediaFiles,
        private readonly StagedOutputRepository    $stagedOutputs,
        private readonly StagedOutputLocator       $stagedFiles,
        private readonly ByteFormatter             $bytes,
        private readonly DateFormatterFactory      $dates,
        private readonly ViewRenderer              $viewRenderer,
        private readonly ResultHandler             $resultHandler,
        private readonly LoggerInterface           $logger,
        private readonly NfoCompareReader          $nfoCompare,
        private readonly WrittenFileReader         $writtenFiles,
        private readonly PlaybackSubjects          $subjects,
        private readonly SubtitleOutputCompareReader $subtitleOutputs,
        private readonly StagedChangesPresenter    $stagedChanges,
    ) {}

    /**
     * GET /partials/files/{mediaFileId}/subtitle-tracks/compare and
     * /partials/staged/{id}/outputs/{index}/subtitle-tracks/compare, a subtitle track a run wrote
     * into the video, `after` in the format `after_format`, beside the track it was made from,
     * `before` in the format `before_format`, both counted from 0 among the video's subtitle tracks
     * and both read out of the video the route names. With `before_file` the track before is read
     * out of that library file instead, the video the run read before it rewrote the track in its
     * place. `name` is the name the run gave the new track.
     */
    public function subtitleTracks(Request $request, PlaybackSource $source): Response
    {
        $before = $request->getIntQuery('before', -1);
        $after = $request->getIntQuery('after', -1);
        $beforeFile = $request->getIntQuery('before_file', 0);
        $compare = self::empty('subtitle-track-' . $before . '-' . $after);
        $compare['before'] = ['filename' => 'Subtitle ' . ($before + 1), 'state_label' => $beforeFile > 0 ? 'Before the run' : 'The track it was made from', 'is_live' => true];
        $compare['after'] = ['filename' => $request->getStringQuery('name', 'Subtitle ' . ($after + 1)), 'state_label' => $source === PlaybackSource::StagedOutput ? 'Staged output' : 'In the video', 'is_live' => true];
        $subject = $before < 0 || $after < 0 || ($before === $after && $beforeFile < 1) ? null : $this->subjects->resolve($request, $source, 'subtitleTracksCompare');
        $beforeSubject = $subject instanceof HlsSubject && $beforeFile > 0 ? $this->subjects->libraryFile($beforeFile, 'subtitleTracksCompare') : null;
        if ($subject === null) {
            $compare['error'] = 'These two tracks are not a subtitle track and the track it was made from.';
        } elseif ($subject instanceof Response) {
            $compare['error'] = $source === PlaybackSource::StagedOutput ? 'This output is no longer waiting.' : 'The video cannot be read on disk.';
        } elseif ($beforeSubject instanceof Response) {
            $compare['error'] = 'The video the run read is no longer on disk or in the trash.';
        } else {
            $diff = $this->subtitleOutputs->compare(
                $subject->path,
                $before,
                $request->getStringQuery('before_format'),
                $after,
                $request->getStringQuery('after_format', 'srt'),
                $beforeSubject?->path,
            )->log($this->resultHandler, __METHOD__);
            if ($diff->isSuccess()) {
                $compare['diff'] = $diff->getValue();
            } else {
                $compare['error'] = ReaderMessage::of($diff);
            }
        }

        return Response::html($this->viewRenderer->render('partials/compare-modal.php', ['compare' => $compare]));
    }

    /** GET /partials/files/{beforeId}/compare/{afterId} */
    public function compare(Request $request): Response
    {
        $beforeId = $request->getIntRoute('beforeId', 0);
        $afterId = $request->getIntRoute('afterId', 0);
        $compare = self::empty($beforeId . '-' . $afterId);
        $partIds = [$afterId];
        $beforeRow = null;
        $afterRow = null;
        $task = '';

        $history = $beforeId > 0 && $afterId > 0 && $beforeId !== $afterId
            ? $this->mediaTableService->fetchFileHistory($beforeId)->log($this->resultHandler, __METHOD__)
            : null;
        if ($history !== null && $history->isSuccess()) {
            $rows = $this->historyRows($history->getValue());
            $beforeRow = $rows[$beforeId] ?? null;
            $afterRow = $rows[$afterId] ?? null;
            if ($beforeRow !== null && $afterRow === null) {
                [$partIds, $task] = $this->splitParts($beforeRow, $afterId);
                // A part is a file of its own, whose history says where it can be read now.
                foreach ($partIds as $index => $partId) {
                    $readId = $this->readFrom($partId);
                    $partIds[$index] = $readId;
                    $afterId = $afterId === $partId ? $readId : $afterId;
                }
                $afterRow = $partIds === [] ? null : $this->sideOf($afterId);
            } elseif ($beforeRow !== null && $afterRow !== null) {
                $task = self::taskBetween($rows, $beforeRow, $afterRow);
                $afterRow = $rows[Cast::toInt($afterRow['compare_from'] ?? 0)] ?? $afterRow;
                $afterId = Cast::toInt($afterRow['id'] ?? 0);
                $partIds = [$afterId];
            }
            // Each version is named and read by the row that still has it, which after a rename is
            // not the row the button names.
            if ($beforeRow !== null) {
                $beforeRow = $rows[Cast::toInt($beforeRow['compare_from'] ?? 0)] ?? $beforeRow;
                $beforeId = Cast::toInt($beforeRow['id'] ?? 0);
            }
        }
        $compare['before'] = $beforeRow;
        $compare['after'] = $afterRow;
        $compare['task'] = $task;
        $extension = Cast::toString($beforeRow['file_extension'] ?? '');

        if ($history?->isFailure() === true) {
            // A history the database did not answer about says nothing about the two files.
            $compare['error'] = ReaderMessage::of($history);
        } elseif ($beforeRow === null || $afterRow === null) {
            $this->logger->notice('compare: ' . $beforeId . ' and ' . $afterId . ' are not versions of one file', LogCategory::forClass(self::class));
            $compare['error'] = 'These two files are not versions of one file.';
        } elseif (SubtitleCompareReader::reads($extension)) {
            $diff = $this->subtitleCompare->compareVersions($beforeId, $afterId)->log($this->resultHandler, __METHOD__);
            if ($diff->isSuccess()) {
                $compare['diff'] = $diff->getValue();
            } else {
                $compare['error'] = ReaderMessage::of($diff);
            }
        } elseif (MediaInfoVersionReader::reads($extension)) {
            $compare = $this->mediaInfoVersions($compare, $afterRow, $beforeId, $partIds, $afterId);
        } else {
            $compare['error'] = 'Only subtitle, video, and audio files can be compared.';
        }

        return Response::html($this->viewRenderer->render('partials/compare-modal.php', ['compare' => $compare]));
    }

    /** GET /partials/tasks/{id}/nfo-compare?path=, an NFO file as it is and as a dry run would write it. */
    public function nfo(Request $request): Response
    {
        $jobId = $request->getRouteId() ?? 0;
        $path = $request->getStringQuery('path');
        $read = $this->nfoCompare->read($jobId, $path)->log($this->resultHandler, __METHOD__);
        $compared = $read->isSuccess() ? $read->getValue() : null;

        return Response::html($this->viewRenderer->render('partials/nfo-compare-modal.php', ['compare' => [
            'diff'    => $compared['diff'] ?? null,
            'name'    => $compared['name'] ?? '',
            'theirs'  => $compared['theirs'] ?? false,
            'another' => $compared !== null && $compared['plan']->byAnotherInstallation,
            'fills'   => $compared['fills'] ?? false,
            'found'   => $compared !== null && $compared['plan']->foundHash !== null,
            'changed' => ($compared['mtime'] ?? 0) > 0 ? $this->dates->create()->absolute($compared['mtime']) : '',
            'sources' => $compared === null ? '' : NfoCompareDiff::sources($compared['plan']),
            'error'   => $read->isSuccess() ? '' : ReaderMessage::of($read),
            'key'     => $jobId . '-' . hash('xxh32', $path),
        ]]));
    }

    /**
     * GET /partials/tasks/{id}/written/{eventId}, the text of a `.plexmatch` or NFO file the run
     * wrote, read only. The event names the file, so the request names no path.
     */
    public function written(Request $request): Response
    {
        return $this->writtenModal($this->writtenFiles->read($request->getRouteId() ?? 0, $request->getRouteId('eventId') ?? 0));
    }

    /**
     * GET /partials/tasks/{id}/written-row/{rowId}, the text of the file a row of the run stands
     * for, such as a `tvshow.nfo` Write NFO Files wrote, read only. The row names the file.
     */
    public function writtenRow(Request $request): Response
    {
        return $this->writtenModal($this->writtenFiles->readRow($request->getRouteId() ?? 0, $request->getRouteId('rowId') ?? 0));
    }

    /** @param Result<array{name: string, text: string, writtenAt: string, changedSince: bool}> $read */
    private function writtenModal(Result $read): Response
    {
        $read = $read->log($this->resultHandler, __METHOD__);
        $file = $read->isSuccess() ? $read->getValue() : null;

        return Response::html($this->viewRenderer->render('partials/written-file-modal.php', ['written' => [
            'name'         => $file['name'] ?? '',
            'text'         => $file['text'] ?? null,
            'writtenAt'    => $file !== null && $file['writtenAt'] !== '' ? $this->dates->create()->absolute($file['writtenAt']) : '',
            'changedSince' => $file['changedSince'] ?? false,
            'error'        => $read->isSuccess() ? '' : ReaderMessage::of($read),
        ]]));
    }

    /**
     * GET /partials/staged/{id}/compare, the MediaInfo compare of a staged row's original and
     * the output that waits to replace it, or each part of a split. A subtitle file that waits
     * to be written in its original's place shows the diff its Changes panel shows instead.
     *
     * Each output is probed at the real path {@see StagedOutputLocator} answers, as Play opens it,
     * so a temp file that is a link is never probed.
     */
    public function staged(Request $request): Response
    {
        $stagedId = $request->getRouteId() ?? 0;
        $compare = self::empty('staged-' . $stagedId);
        $found = $this->stagedOutputs->find($stagedId)->log($this->resultHandler, __METHOD__);
        $row = $found->isSuccess() ? $found->getValue() : null;
        if (!$row instanceof StagedOutput) {
            $compare['error'] = 'This output is no longer waiting.';

            return Response::html($this->viewRenderer->render('partials/compare-modal.php', ['compare' => $compare]));
        }

        $original = $this->sideOf($row->mediaFileId);
        $compare['before'] = $original;
        $compare['task'] = 'Staged, waiting for approval';
        if (StagedChangesPresenter::waitsAsASubtitleFile($row)) {
            return Response::html($this->viewRenderer->render('partials/compare-modal.php', ['compare' => $this->stagedSubtitle($compare, $row)]));
        }
        $before = $this->mediaInfo->read($row->mediaFileId, 'original')->log($this->resultHandler, __METHOD__);

        $outputs = [];
        $sides = [];
        $files = array_filter($row->files, static fn($file): bool => $file->role->holdsTemp() && MediaInfoVersionReader::reads(TempDirectoryNames::extensionOf($file->tempPath)));
        $part = 0;
        foreach ($files as $index => $file) {
            $part++;
            $path = $this->stagedFiles->playablePath($stagedId, $index);
            if (!is_string($path)) {
                $compare['error'] = 'The staged output cannot be read, so it cannot be compared.';
                break;
            }
            $probed = $this->mediaInfo->probe($path, 0, 'staged_id=' . $stagedId . ' index=' . $index)->log($this->resultHandler, __METHOD__);
            if ($probed->isFailure()) {
                $compare['error'] = 'The staged output cannot be read, so it cannot be compared.';
                break;
            }
            $outputs[] = $probed->getValue();
            $sides[] = [
                'id' => 0,
                'filename' => basename($file->finalPath !== '' ? $file->finalPath : $file->tempPath),
                'is_live' => false,
                'state_label' => 'Staged output',
                'file_size_label' => $this->bytes->format((int) @filesize($path)),
                'file_mtime_label' => '',
                'part_label' => $file->role === StagedFileRole::Part && count($files) > 1 ? 'Part ' . $part . ' of ' . count($files) : '',
            ];
        }

        if ($original === null || $before->isFailure()) {
            $compare['error'] = $before->isFailure() ? ReaderMessage::of($before) : 'The original is not in the library database.';
        } elseif ($outputs === [] && $compare['error'] === '') {
            $compare['error'] = 'This output has no video or audio file to compare.';
        } elseif ($compare['error'] === '') {
            $compare = $this->present($compare, $before->getValue(), $outputs, $sides, CompareSource::StagedOutput, 0);
        }

        return Response::html($this->viewRenderer->render('partials/compare-modal.php', ['compare' => $compare]));
    }

    /**
     * The diff of a staged subtitle file and the output that waits to be written in its place,
     * read as the Changes panel reads them.
     *
     * @param array<string, mixed> $compare
     * @return array<string, mixed>
     */
    private function stagedSubtitle(array $compare, StagedOutput $row): array
    {
        $file = StagedChangesPresenter::inPlaceFile($row);
        $compare['after'] = [
            'id' => 0,
            'filename' => basename($file === null || $file->finalPath === '' ? $row->sourcePath : $file->finalPath),
            'is_live' => false,
            'state_label' => 'Staged output',
            'file_size_label' => $this->bytes->format($row->bytes),
            'file_mtime_label' => '',
        ];
        $texts = $this->stagedChanges->subtitleTexts($row);
        if ($compare['before'] === null) {
            $compare['error'] = 'The original is not in the library database.';
        } elseif ($texts === null) {
            $compare['error'] = 'The subtitle could not be compared.';
        } else {
            $diff = $this->subtitleCompare->compareTexts($texts['original'], $texts['output'], pathinfo($row->sourcePath, PATHINFO_EXTENSION))->log($this->resultHandler, __METHOD__);
            if ($diff->isSuccess()) {
                $compare['diff'] = $diff->getValue();
            } else {
                $compare['error'] = ReaderMessage::of($diff);
            }
        }

        return $compare;
    }

    /**
     * The MediaInfo compare of a Before version and the After file it became, or each part of
     * a split, with the dialog opening on the part `$afterId` names.
     *
     * @param array<string, mixed> $compare
     * @param array<string, mixed> $afterRow
     * @param list<int> $partIds
     * @return array<string, mixed>
     */
    private function mediaInfoVersions(array $compare, array $afterRow, int $beforeId, array $partIds, int $afterId): array
    {
        $before = $this->mediaInfo->read($beforeId, 'Before')->log($this->resultHandler, __METHOD__);
        if ($before->isFailure()) {
            $compare['error'] = ReaderMessage::of($before);

            return $compare;
        }

        $records = [];
        $sides = [];
        $afterSource = CompareSource::Stored;
        foreach ($partIds as $partId) {
            $after = $this->mediaInfo->read($partId, 'After')->log($this->resultHandler, __METHOD__);
            if ($after->isFailure()) {
                $compare['error'] = ReaderMessage::of($after);

                return $compare;
            }
            $records[] = $after->getValue()->record;
            if (!$after->getValue()->source->hasAllFields()) {
                $afterSource = $after->getValue()->source;
            }
            $side = $partId === $afterId ? $afterRow : ($this->sideOf($partId) ?? ['id' => $partId, 'filename' => '']);
            if ($after->getValue()->source === CompareSource::Snapshot) {
                $side['state_label'] = 'No longer in trash';
            }
            if (count($partIds) > 1) {
                $side['part_label'] = 'Part ' . (count($sides) + 1) . ' of ' . count($partIds);
            }
            $sides[] = $side;
        }

        $open = array_search($afterId, $partIds, true);

        return $this->present($compare, $before->getValue(), $records, $sides, $afterSource, $open === false ? 0 : $open);
    }

    /**
     * @param array<string, mixed> $compare
     * @param list<MediaInfoRecord> $after
     * @param list<array<string, mixed>> $sides
     * @return array<string, mixed>
     */
    private function present(array $compare, VersionMediaInfo $before, array $after, array $sides, CompareSource $afterSource, int $open): array
    {
        $compare['mediainfo'] = $this->mediaInfoCompare->present($before->record, $after, $before->source, null, $afterSource);
        $compare['parts'] = $sides;
        $compare['part'] = $open;
        $compare['before_source'] = $before->source->value;
        if ($before->source === CompareSource::Snapshot) {
            $dates = $this->dates->create();
            $compare['snapshot_taken'] = $dates->absolute($before->capturedAt);
            $days = $this->mediaInfoHistory->retentionDays();
            $until = $days > 0 ? strtotime($before->capturedAt . ' UTC +' . $days . ' days') : false;
            $compare['snapshot_until'] = $until === false ? '' : $dates->absolute($until);
            $compare['snapshot_days'] = $days;
        }

        return $compare;
    }

    /**
     * The versions of a file's history by id, as File History shows them.
     *
     * @param mixed $history The history {@see MediaTableService::fetchFileHistory()} read.
     * @return array<int, array<string, mixed>>
     */
    private function historyRows(mixed $history): array
    {
        /** @var array{files: array<int, array{id: int, deleted_at: string|null, filename: string, file_extension: string, file_size: int, file_mtime: string, created_at: string, deleted_reason: string|null}>, task_rows: array<int, array{media_file_id: int, task_key: string, task_job_id: int, result_status: string, created_at: string, task_file_history_id: int, task_job_status: string}>, selected_media_file_id: int, scope_path: string, media_item_id: int} $payload */
        $payload = $history;
        $model = $this->historyPresenter->buildFileHistoryViewModel($payload);
        $rows = [];
        foreach (is_array($model['history_rows'] ?? null) ? $model['history_rows'] : [] as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $rows[Cast::toInt($row['id'] ?? 0)] = $row;
            }
        }

        return $rows;
    }

    /**
     * The row the version of `$mediaFileId` is read from, see {@see ComparableVersions::readFrom()}, or
     * the row itself when none can be read, so the message below names what is missing.
     */
    private function readFrom(int $mediaFileId): int
    {
        $history = $this->mediaTableService->fetchFileHistory($mediaFileId)->log($this->resultHandler, __METHOD__);
        $row = $history->isSuccess() ? ($this->historyRows($history->getValue())[$mediaFileId] ?? []) : [];

        return Cast::toInt($row['compare_from'] ?? 0) ?: $mediaFileId;
    }

    /**
     * The parts of the run that split the Before version, when `$afterId` is one of them, and
     * the name of the task that split it.
     *
     * @param array<string, mixed> $before
     * @return array{0: list<int>, 1: string}
     */
    private function splitParts(array $before, int $afterId): array
    {
        $tasks = is_array($before['tasks'] ?? null) ? $before['tasks'] : [];
        foreach ($tasks as $task) {
            if (!is_array($task) || Cast::toInt($task['task_job_id'] ?? 0) < 1) {
                continue;
            }
            $outputs = $this->taskFiles->outputMediaFileIds(Cast::toInt($task['task_job_id']), Cast::toInt($before['id'] ?? 0))->log($this->resultHandler, __METHOD__);
            $ids = $outputs->isSuccess() ? array_values(array_map(Cast::toInt(...), $outputs->getValue())) : [];
            if (count($ids) > 1 && in_array($afterId, $ids, true)) {
                return [$ids, Cast::toString($task['task_label'] ?? '')];
            }
        }

        return [[], ''];
    }

    /**
     * One file as the dialog's head names it, read from the library when the history list
     * does not hold it. A failed read leaves the head without the name, and the compare below
     * it reads the same row through {@see MediaInfoVersionReader}, which says the database
     * did not answer.
     *
     * @return array<string, mixed>|null
     */
    private function sideOf(int $mediaFileId): ?array
    {
        $read = $this->mediaFiles->findFileById($mediaFileId)->log($this->resultHandler, __METHOD__);
        $file = $read->isFailure() ? null : $read->getValue();
        if ($file === null) {
            return null;
        }

        return [
            'id' => $file->id,
            'filename' => $file->filename,
            'file_extension' => $file->fileExtension,
            'is_live' => $file->deletedAt === null,
            'file_size_label' => $this->bytes->format($file->fileSize),
            'file_mtime_label' => $this->dates->create()->absolute($file->fileMtime),
        ];
    }

    /** @return array<string, mixed> */
    private static function empty(string $key): array
    {
        return ['before' => null, 'after' => null, 'task' => '', 'diff' => null, 'mediainfo' => null, 'parts' => [], 'part' => 0, 'error' => '', 'key' => $key];
    }

    /**
     * The name of the task that made the After version from the Before one, or '' when the
     * file changed outside the app. The task stands on the row it wrote, which after a rename is an
     * earlier row of the same content, so every row of the After's content is asked, the After's own first.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private static function taskBetween(array $rows, array $before, array $after): string
    {
        $found = '';
        foreach ([$after, ...$rows] as $row) {
            if ($row['line'] !== $after['line'] || $row['content'] !== $after['content'] || !is_array($row['tasks'])) {
                continue;
            }
            foreach ($row['tasks'] as $task) {
                $input = is_array($task) ? Cast::toInt($task['media_file_id'] ?? 0) : 0;
                $label = is_array($task) ? Cast::toString($task['task_label'] ?? '') : '';
                if ($input === $before['id']) {
                    return $label;
                }
                if ($found === '' && ($rows[$input]['content'] ?? null) === $before['content']) {
                    $found = $label;
                }
            }
        }

        return $found;
    }
}
