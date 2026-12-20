<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Files\UnreachableRootGuard;
use App\Core\Files\WritePolicy;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\DeleteReason;
use App\Library\Models\MediaFile;
use App\Library\Restore\FileRestoreService;
use App\Library\Restore\TrashSourceResolver;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Batch\Results\MetadataChangeKind;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\TrackPropertyReverter;
use App\Web\Config\Icon;
use App\Web\Repositories\FileHistoryIdentities;
use App\Web\Repositories\FolderGrowthBasis;
use App\Web\Services\Files\MediaInfoVersionReader;
use App\Web\Templating\ViewRenderer;

/**
 * Builds view models and small HTML fragments for the media file/folder
 * history views. Extracted from MediaTableController so the controller
 * keeps only request parsing, Result logging, and Response construction.
 */
final class MediaHistoryPresenter
{
    /** The measure the folder chart opens on. */
    private const string FOLDER_MEASURE = 'size';

    /**
     * Task definitions keyed by id, memoized for the lifetime of this presenter
     * so the task-history loop resolves icons/labels without re-scanning the
     * task directory once per row.
     *
     * @var array<string, TaskDefinition>|null
     */
    private ?array $taskDefinitionsById = null;

    public function __construct(
        private readonly ViewRenderer           $viewRenderer,
        private readonly ByteFormatter          $byteFormatter,
        private readonly TaskRegistry           $taskRegistry,
        private readonly DateFormatterFactory   $dateFormatterFactory,
        private readonly TrashSourceResolver    $trashSourceResolver,
        private readonly WritePolicy            $writePolicy,
        private readonly TrackPropertyReverter  $trackPropertyReverter,
        private readonly UnreachableRootGuard $rootGuard,
    ) {}

    /**
     * @param array{files: array<int, array{id: int, deleted_at: string|null, filename: string, file_path?: string, file_extension: string, file_size: int, file_mtime: string, created_at: string, deleted_reason: string|null, trashed_path?: string|null, line?: string, content?: string}>, identities?: list<array{key: string, kind: string, volume: int|null, number: int|null, held_before: bool, file_ids: list<int>}>, task_rows: array<int, array{media_file_id: int, new_media_file_id?: int, task_key: string, task_job_id: int, result_status: string, created_at: string, task_file_history_id: int, task_job_status: string}>, selected_media_file_id: int, scope_path: string, media_item_id: int} $payload
     * @return array<string, mixed>
     */
    public function buildFileHistoryViewModel(array $payload): array
    {
        $files = array_values(array_filter((array) ($payload['files'] ?? []), static fn(array $row): bool => (int) ($row['id'] ?? 0) > 0));
        $taskRows = array_values(array_filter((array) ($payload['task_rows'] ?? []), static fn(array $row): bool => (int) ($row['media_file_id'] ?? 0) > 0));

        // The set of versions being rendered. A task that produced a new version is shown
        // on that output, its `new_media_file_id`, rather than on the old input it
        // consumed. Otherwise recent work lands on the superseded row, which sorts to the
        // bottom by file_mtime, while the live version it created reads "No tasks ran on
        // this version". It falls back to the input id for an in-place edit or a scan,
        // which carry no `new_media_file_id`, and for an output not in the displayed
        // set.
        $knownFileIds = [];
        foreach ($files as $file) {
            $fileId = (int) ($file['id'] ?? 0);
            if ($fileId > 0) {
                $knownFileIds[$fileId] = true;
            }
        }

        $tasksByFileId = [];
        // Attribution for a superseded version: the task run that consumed it and
        // produced its successor, keyed by the consumed id. The task itself renders on the
        // version it produced, below, so without this the superseded row states a bare
        // fate of "Replaced" with nothing beside it naming what did it.
        $supersededBy = [];
        $splitByFile = [];
        foreach ($taskRows as $taskRow) {
            $inputId = (int) ($taskRow['media_file_id'] ?? 0);
            if ($inputId < 1) {
                continue;
            }
            $producedId = (int) ($taskRow['new_media_file_id'] ?? 0);
            $targetId = ($producedId > 0 && isset($knownFileIds[$producedId])) ? $producedId : $inputId;
            $taskViewModel = $this->buildHistoryTaskViewModel($taskRow);
            $tasksByFileId[$targetId][] = $taskViewModel;

            // Rows arrive newest-first, so the first producer seen for an id is the
            // one that actually superseded it; later (older) runs must not overwrite it.
            if ($producedId > 0 && $producedId !== $inputId && !isset($supersededBy[$inputId])) {
                $supersededBy[$inputId] = [
                    'task_label'  => Cast::toString($taskViewModel['task_label'] ?? ''),
                    'task_job_id' => Cast::toInt($taskViewModel['task_job_id'] ?? 0),
                    'task_key'     => Cast::toString($taskRow['task_key'] ?? ''),
                ];
            }
            if ($producedId < 1 && !isset($splitByFile[$inputId])) {
                $taskKey = Cast::toString($taskRow['task_key'] ?? '');
                if ($taskKey !== '' && $this->taskDefinition($taskKey)?->getChangeVerb() === 'split') {
                    $splitByFile[$inputId] = [
                        'task_label'  => Cast::toString($taskViewModel['task_label'] ?? ''),
                        'task_job_id' => Cast::toInt($taskViewModel['task_job_id'] ?? 0),
                        'task_key'     => $taskKey,
                    ];
                }
            }
        }

        // Each version's controls, resolved once before the timeline is built, because a
        // task's Compare needs to know whether the version it replaced can still be read.
        // Only the file's own line of versions is numbered, because the files of another line
        // are other files of the same episode, film, or extra and not versions of this one.
        // Rows of the same bytes share a number, because a rename, a move, and a file that left
        // and came back write another row for the version that was there, and a restore puts an
        // earlier one back.
        $actionsById = [];
        $contentById = [];
        $lineById = [];
        $ownIds = [];
        foreach ($files as $file) {
            $fileId = (int) ($file['id'] ?? 0);
            $actionsById[$fileId] = $this->resolveVersionActions($file, ($file['deleted_at'] ?? null) === null);
            $lineById[$fileId] = Cast::toString($file['line'] ?? FileHistoryIdentities::OWN_LINE);
            $contentById[$fileId] = Cast::toString($file['content'] ?? 'file ' . $fileId);
            if ($lineById[$fileId] === FileHistoryIdentities::OWN_LINE) {
                $ownIds[] = $fileId;
            }
        }
        $versionById = [];
        $numberOfContent = [];
        foreach (array_reverse($ownIds) as $fileId) {
            $numberOfContent[$contentById[$fileId]] ??= count($numberOfContent) + 1;
            $versionById[$fileId] = $numberOfContent[$contentById[$fileId]];
        }
        $nameById = array_column($files, 'filename', 'id');
        $versionName = static fn(int $id): string => isset($versionById[$id]) ? 'v' . $versionById[$id] : Cast::toString($nameById[$id] ?? '');
        $newerInLine = [];
        $lastInLine = [];
        foreach ($files as $file) {
            $fileId = (int) ($file['id'] ?? 0);
            $newerInLine[$fileId] = $lastInLine[$lineById[$fileId]] ?? 0;
            $lastInLine[$lineById[$fileId]] = $fileId;
        }

        $historyRows = [];
        foreach ($files as $index => $file) {
            $fileId = (int) ($file['id'] ?? 0);
            $tasks = $tasksByFileId[$fileId] ?? [];
            foreach ($tasks as $taskIndex => $task) {
                $input = Cast::toInt($task['media_file_id'] ?? 0);
                $firstPart = Cast::toInt($task['first_output_id'] ?? 0);
                if ($input !== $fileId && Cast::toInt($task['new_media_file_id'] ?? 0) === $fileId
                    && ($contentById[$input] ?? '') !== $contentById[$fileId]
                    && self::opensCompare($actionsById[$input] ?? null, $actionsById[$fileId])) {
                    $tasks[$taskIndex]['compare_before'] = $input;
                    $tasks[$taskIndex]['compare_title'] = 'Compare ' . $versionName($input) . ' with ' . $versionName($fileId);
                } elseif ($input === $fileId && Cast::toInt($task['new_media_file_id'] ?? 0) === 0 && $firstPart > 0
                    && self::opensSplitCompare($actionsById[$fileId])) {
                    // A split's parts are files of their own, so its Compare sits on the
                    // task under the original and opens the parts the run made.
                    $tasks[$taskIndex]['compare_before'] = $input;
                    $tasks[$taskIndex]['compare_after'] = $firstPart;
                    $tasks[$taskIndex]['compare_title'] = 'Compare ' . $versionName($input) . ' with its parts';
                }
            }
            $isLive = ($file['deleted_at'] ?? null) === null;
            $filename = (string) ($file['filename'] ?? '-');
            $deletedReason = trim((string) ($file['deleted_reason'] ?? ''));
            $parsed = $this->parseReleaseName($filename);
            $producer = $supersededBy[$fileId]
                ?? ($deletedReason === DeleteReason::TRASHED || $deletedReason === DeleteReason::CONSUMED
                    ? ($splitByFile[$fileId] ?? null)
                    : null);
            $taskKey = $producer['task_key'] ?? '';
            $changeVerb = $taskKey !== '' ? $this->taskDefinition($taskKey)?->getChangeVerb() : null;
            $status = $this->resolveVersionStatus($isLive, $deletedReason, $changeVerb);

            // "Replaced"/"Moved" are the only fates that carry a successor, so they
            // are the only ones a producing task can be named against; "Missing by
            // <task>" would be a lie even if some old run for this id had produced
            // one. Everything else falls back to the fate's own plain-English why.
            $fateLabel = $status['label'];
            $fateDetail = $status['explanation'];
            $producer = in_array($status['key'], ['replaced', 'moved'], true) ? $producer : null;
            $producerLabel = $producer !== null ? $producer['task_label'] : '';
            $producerJobId = $producer !== null ? $producer['task_job_id'] : 0;
            if ($producerLabel !== '') {
                $fateLabel = $status['label'] . ' by ' . $producerLabel;
                $fateDetail = $status['explanation'] . ' Done by the "' . $producerLabel . '" task'
                    . ($producerJobId > 0 ? ' (job #' . $producerJobId . ')' : '') . '.';
            }

            $actions = $actionsById[$fileId];
            // A split's original comes back in place of its parts, which the Trash page says the same way.
            if (!$isLive && isset($splitByFile[$fileId]) && $actions['show_restore']) {
                $actions['restore_detail'] = RestoreDetail::SPLIT_ORIGINAL;
            }
            // A version replaced from outside the app has no task row, so Compare sits on the
            // version itself, against the next one.
            $newer = $newerInLine[$fileId];
            $compareAfter = $newer > 0 && $contentById[$newer] !== $contentById[$fileId] && $status['key'] === 'replaced' && !isset($supersededBy[$fileId])
                && self::opensCompare($actions, $actionsById[$newer]) ? $newer : 0;
            if ($actions['fate_note'] !== '') {
                $fateDetail = str_replace($status['explanation'], $actions['fate_note'], $fateDetail);
            }

            $historyRows[] = [
                'id'               => $fileId,
                'index'            => $index + 1,
                // The repository puts the live version first, then superseded
                // versions by file_mtime, and the numbers count from the last row.
                'version_number'   => $versionById[$fileId] ?? 0,
                'is_newest'        => $index === 0,
                'line'             => $lineById[$fileId],
                'filename'         => $filename,
                'clean_title'      => $parsed['title'],
                'episode_code'     => $parsed['episode_code'],
                'tags'             => $parsed['tags'],
                'file_extension'   => (string) ($file['file_extension'] ?? ''),
                'file_size_bytes'  => (int) ($file['file_size'] ?? 0),
                'file_size_label'  => $this->byteFormatter->format((int) ($file['file_size'] ?? 0)),
                'file_mtime_label' => $this->formatHistoryDate((string) ($file['file_mtime'] ?? '')),
                'created_at_label' => $this->formatHistoryDate((string) ($file['created_at'] ?? '')),
                'created_at_raw'   => (string) ($file['created_at'] ?? ''),
                'deleted_at_label' => $this->formatHistoryDate($file['deleted_at'] !== null ? (string) $file['deleted_at'] : ''),
                'deleted_at_raw'   => $file['deleted_at'] !== null ? (string) $file['deleted_at'] : '',
                'deleted_reason'   => $deletedReason,
                'deleted_reason_text' => $deletedReason === '' ? '' : DeleteReasonVocabulary::reasonText($deletedReason),
                'is_live'          => $isLive,
                'status_key'       => $status['key'],
                'status_label'     => $status['label'],
                'status_icon'      => $status['icon'],
                // What happened to this version, in the reader's words rather than the raw
                // `media_files.deleted_reason` enum. It reads "Replaced by Remove
                // Non-English Subtitles" rather than a ucfirst()'d "Processed".
                'fate_label'       => $fateLabel,
                'fate_detail'      => $fateDetail,
                'replaced_by_task' => $producerLabel,
                'replaced_by_job'  => $producerJobId,
                'task_count'       => count($tasks),
                'tasks'            => $tasks,
                // Per-version controls. See resolveVersionActions().
                'preview_kind'     => $actions['preview_kind'],
                'preview_icon'     => $actions['preview_icon'],
                'preview_title'    => $actions['preview_title'],
                'can_restore'      => $actions['can_restore'],
                'restore_title'    => $actions['restore_title'],
                'show_restore'     => $actions['show_restore'],
                'restore_detail'   => $actions['restore_detail'],
                'no_copy_kept'     => $actions['no_copy_kept'],
                // The newer version a Compare on this row opens against, or 0.
                'compare_after'    => $compareAfter,
                'compare_title'    => $compareAfter > 0 ? 'Compare ' . $versionName($fileId) . ' with ' . $versionName($compareAfter) : '',
            ];
        }

        // Whether any task row ran without changing the file (skipped / no-change).
        // These are hidden behind the "Skipped" toggle, so the header only offers
        // that toggle when there is actually something for it to reveal.
        $hasNoImpactTasks = false;
        foreach ($historyRows as $historyRow) {
            foreach ($historyRow['tasks'] as $task) {
                if ((bool) ($task['is_no_impact'] ?? false)) {
                    $hasNoImpactTasks = true;
                    break 2;
                }
            }
        }

        return [
            'media_file_id'        => (int) ($payload['selected_media_file_id'] ?? 0),
            'scope_path'           => (string) ($payload['scope_path'] ?? ''),
            'media_item_id'        => (int) ($payload['media_item_id'] ?? 0),
            'file_count'           => count($numberOfContent),
            'other_file_count'     => count($historyRows) - count($ownIds),
            'history_rows'         => $historyRows,
            'history_sections'     => self::historySections($historyRows, (array) ($payload['identities'] ?? [])),
            'has_history'          => $historyRows !== [],
            'has_no_impact_tasks'  => $hasNoImpactTasks,
            'empty_message'        => $historyRows === [] ? 'No linked versions were found for this file.' : '',
        ];
    }


    /**
     * The rows in the sections the dialog draws: the file's own versions first, then the other
     * files of each episode, track, film, or extra it holds or held, in the order the repository
     * gives the identities.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<mixed> $identities
     * @return list<array{key: string, heading: string, note: string, rows: list<array<string, mixed>>}>
     */
    private static function historySections(array $rows, array $identities): array
    {
        $rowsByLine = [];
        foreach ($rows as $row) {
            $rowsByLine[Cast::toString($row['line'] ?? FileHistoryIdentities::OWN_LINE)][] = $row;
        }
        $sections = [['key' => FileHistoryIdentities::OWN_LINE, 'heading' => '', 'note' => '', 'rows' => $rowsByLine[FileHistoryIdentities::OWN_LINE] ?? []]];
        foreach ($identities as $identity) {
            if (!is_array($identity)) {
                continue;
            }
            $key = Cast::toString($identity['key'] ?? '');
            if (!isset($rowsByLine[$key])) {
                continue;
            }
            $kind = Cast::toString($identity['kind'] ?? '');
            $volume = isset($identity['volume']) ? Cast::toInt($identity['volume']) : null;
            $number = isset($identity['number']) ? Cast::toInt($identity['number']) : null;
            $what = match ($kind) {
                FileHistoryIdentities::EPISODE => 'Episode ' . ($volume !== null ? EpisodeCode::episode($volume, (int) $number) : (string) (int) $number),
                FileHistoryIdentities::TRACK => ($volume !== null && $volume > 1 ? 'Disc ' . $volume . ' Track ' : 'Track ') . (int) $number,
                FileHistoryIdentities::FILM => 'This Movie',
                default => 'This Extra',
            };
            $note = (bool) ($identity['held_before'] ?? false)
                ? 'An earlier version of this file was on this ' . ($kind === FileHistoryIdentities::TRACK ? 'track' : 'episode') . '.'
                : '';
            $sections[] = ['key' => $key, 'heading' => 'Other Files of ' . $what, 'note' => $note, 'rows' => $rowsByLine[$key]];
        }

        return $sections;
    }
    /**
     * Whether Compare can open between a version and the one that replaced it. A sidecar
     * subtitle needs the copy the trash keeps of the older one, and the newer one live or kept
     * as well. A video or audio file needs the older one's copy or the MediaInfo kept when it
     * was replaced, and the newer one live, kept or with its MediaInfo kept.
     *
     * @param array{readable_copy: bool, has_snapshot: bool, is_live: bool, extension: string}|null $older
     * @param array{readable_copy: bool, has_snapshot: bool, is_live: bool, extension: string} $newer
     */
    private static function opensCompare(?array $older, array $newer): bool
    {
        if ($older === null) {
            return false;
        }
        if (CueListLoader::canRead($older['extension'])) {
            return $older['readable_copy']
                && ($newer['is_live'] || $newer['readable_copy']) && CueListLoader::canRead($newer['extension']);
        }

        return MediaInfoVersionReader::reads($older['extension']) && MediaInfoVersionReader::reads($newer['extension'])
            && ($older['readable_copy'] || $older['has_snapshot'])
            && ($newer['is_live'] || $newer['readable_copy'] || $newer['has_snapshot']);
    }

    /**
     * Whether Compare can open a split's parts against the original, which keeps no snapshot
     * and so is read only from the copy the trash keeps.
     *
     * @param array{readable_copy: bool, has_snapshot: bool, is_live: bool, extension: string} $original
     */
    private static function opensSplitCompare(array $original): bool
    {
        return $original['readable_copy'] && MediaInfoVersionReader::reads($original['extension']);
    }

    /**
     * @param array{task_key: string, task_job_id: int, result_status: string, created_at: string, task_file_history_id: int, media_file_id: int, task_job_status: string, report_summary?: string, effect?: string|null, matched?: int|null, result_match_word?: string} $taskRow
     * @return array<string, mixed>
     */
    public function buildHistoryTaskViewModel(array $taskRow): array
    {
        $taskKey = trim((string) ($taskRow['task_key'] ?? ''));
        $taskJobId = isset($taskRow['task_job_id']) ? (int) $taskRow['task_job_id'] : 0;

        // Prefer the registered definition, which carries a real label, icon, description
        // and category, and fall back to a humanized slug, or "Job #N", for an event whose
        // task is unknown or unregistered.
        $definition = $taskKey !== '' ? $this->taskDefinition($taskKey) : null;
        if ($definition !== null) {
            $taskLabel = $definition->getLabel();
            $taskIcon = $this->normalizeIcon($definition->getIcon());
            $taskDescription = $definition->getDescription();
            $taskCategory = $definition->getCategory();
        } elseif ($taskKey !== '') {
            $taskLabel = $this->taskRegistry->nameOf($taskKey);
            $taskIcon = Icon::TaskFallback->classes();
            $taskDescription = '';
            $taskCategory = '';
        } elseif ($taskJobId > 0) {
            $taskLabel = 'Job #' . $taskJobId;
            $taskIcon = Icon::TaskFallback->classes();
            $taskDescription = '';
            $taskCategory = '';
        } else {
            $taskLabel = 'Unknown task';
            $taskIcon = Icon::TaskFallback->classes();
            $taskDescription = '';
            $taskCategory = '';
        }

        $resultStatus = trim((string) ($taskRow['result_status'] ?? ''));

        // A restore is a user action, not a task run: it has no task id and no job, so
        // the fallbacks above would caption it "Unknown task". Name it for what it is,
        // with the timeline's clock-rotate-left glyph the "Rolled back" fate already uses.
        if (strtolower($resultStatus) === FileRestoreService::EVENT_RESTORED && $taskKey === '') {
            $taskLabel = 'Restored';
            $taskIcon = Icon::RestoreVersion->classes();
            $taskDescription = 'This version was put back by hand, replacing what was at its path.';
        }

        $createdRaw = (string) ($taskRow['created_at'] ?? '');
        $createdAt = $this->formatHistoryDate($createdRaw);
        $resolvedStatus = $resultStatus !== '' ? $resultStatus : 'unknown';
        $producedFileId = (int) ($taskRow['new_media_file_id'] ?? 0);
        $inputFileId = (int) ($taskRow['media_file_id'] ?? 0);
        $producedNewFile = $producedFileId > 0 && $producedFileId !== $inputFileId;
        $disposition = $this->resolveTaskDisposition(
            $resolvedStatus,
            $producedNewFile,
            JobFileEffect::tryFrom((string) ($taskRow['effect'] ?? '')),
            (int) ($taskRow['matched'] ?? 0) === 1,
        );
        // A finder's hit reads in its run's match word, as its results view does. A run from
        // before V147 stored none and reads its task's current word.
        $matchWord = ($taskRow['result_match_word'] ?? '') !== ''
            ? $taskRow['result_match_word']
            : $definition?->getResultSnapshot()->finderWording()?->match;
        if ($disposition['key'] === 'found' && $matchWord !== null) {
            $disposition['label'] = $matchWord;
        }

        return [
            'task_file_history_id' => (int) ($taskRow['task_file_history_id'] ?? 0),
            'media_file_id'        => $inputFileId,
            'new_media_file_id'    => $producedFileId,
            'first_output_id'      => (int) ($taskRow['first_output_id'] ?? 0),
            'task_job_id'          => $taskJobId > 0 ? $taskJobId : null,
            'task_key'              => $taskKey,
            'task_label'           => $taskLabel,
            'task_icon'            => $taskIcon,
            'task_description'     => $taskDescription,
            'task_category'        => $taskCategory,
            'result_status'        => $resolvedStatus,
            // The result word shown beside the task name, in the vocabulary the task
            // monitor's per-file badge uses for the same row: "Changed", "No change",
            // "Skipped", "Failed", "Processing", "Queued", "Found".
            'result_label'         => $disposition['label'],
            // What the run did to this file in words, the task monitor's result line. It
            // is empty once runtime.db prunes the run, and the result word stands alone.
            'result_summary'       => $taskRow['report_summary'] ?? '',
            'disposition_key'      => $disposition['key'],
            // A task that ran without changing the file (skipped / evaluated /
            // no-op). Hidden by default behind the "Skipped" toggle.
            'is_no_impact'         => $disposition['no_impact'],
            'created_at_label'     => $createdAt,
            // The view formats it the way the version nodes do, so every dot on the timeline
            // reads its time the same way and in the language of the browser asking.
            'created_at_raw'       => $createdRaw,
            'task_job_status'      => trim((string) ($taskRow['task_job_status'] ?? '')),
            // Color key is the DISPOSITION, not the raw status: an `evaluated` row
            // that produced a successor is a change and must read as one, and the
            // CSS then only has to know a closed nine-word vocabulary.
            'status_class'         => 'history-task-row--' . $disposition['key'],
        ];
    }

    /**
     * Decides which controls a version node offers: preview or play, and restore.
     *
     * The live version streams from `/ui/files/{id}/serve` and a superseded one streams
     * its trashed copy from `/ui/files/{id}/trashed-serve`. Both are addressed by row id,
     * so neither depends on the trash directory setting. The kind is `'live'`, `'trashed'`
     * or `''`, the last meaning no control, for a version whose bytes are gone or whose
     * extension the preview modal cannot render.
     *
     * Restore is offered on any non-live version whose bytes are still recoverable. When
     * they are not, the control is still described, disabled and with the reason, so the
     * timeline says why a version cannot be brought back rather than omitting the option.
     * Library access refusing the path reads the same way: a restore writes into the
     * library, so it is refused there for the same reason every other write is.
     * The disabled case is skipped for a version that was never trashed, because a `moved`
     * or `renamed` row's successor is the same bytes and "cannot restore" would answer a
     * question nobody asked.
     *
     * @param array{id?: int, file_extension?: string, filename?: string, file_path?: string, deleted_at?: string|null, deleted_reason?: string|null, trashed_path?: string|null, had_trash_copy?: bool, has_snapshot?: bool} $file
     * @return array{preview_kind: string, preview_icon: string, preview_title: string, can_restore: bool, restore_title: string, show_restore: bool, restore_detail: string, no_copy_kept: bool, fate_note: string, readable_copy: bool, has_snapshot: bool, is_live: bool, extension: string}
     */
    private function resolveVersionActions(array $file, bool $isLive): array
    {
        $extension = Cast::toString($file['file_extension'] ?? '');
        $previewable = PreviewableMedia::isPreviewable($extension);
        $playable = PreviewableMedia::isPlayable($extension);
        $icon = Icon::previewControl($playable)->classes();
        $verb = $playable ? 'Play' : 'Preview';

        if ($isLive) {
            return [
                'preview_kind'  => $previewable ? 'live' : '',
                'preview_icon'  => $icon,
                'preview_title' => $verb . ' this version',
                'can_restore'   => false,
                'restore_title' => '',
                'show_restore'  => false,
                'restore_detail' => '',
                'no_copy_kept'  => false,
                'fate_note'     => '',
                'readable_copy' => false,
                'has_snapshot'  => false,
                'is_live'       => $isLive,
                'extension'     => $extension,
            ];
        }

        $mediaFile = MediaFile::fromRow($file);
        // A share is asked from a child, so a silent one leaves the row unrecoverable for now.
        $source = $this->trashSourceResolver->resolve($mediaFile, null, $this->rootGuard);
        $recoverable = $source !== null;
        $trashedPath = (string) $mediaFile->trashedPath;
        $silent = !$recoverable && $trashedPath !== '' && $this->rootGuard->isMarked($trashedPath);

        // Only fates that actually park the bytes somewhere can be undone by putting
        // them back. A moved/renamed version's content is the successor's content.
        $reason = strtolower(trim(Cast::toString($file['deleted_reason'] ?? '')));
        $keptACopy = in_array($reason, [DeleteReason::PROCESSED, DeleteReason::TRASHED, DeleteReason::FOLDER_TRASHED, DeleteReason::ROLLED_BACK, DeleteReason::MEDIA_MANAGER_UPGRADED], true);

        $verdict = $this->writePolicy->verdictFor(Cast::toString($file['file_path'] ?? ''));

        // An in-place edit keeps no copy of the file. Edit Tracks stores what it changed, which
        // Restore writes back, and any other such edit has nothing to put back.
        if ($keptACopy && !$recoverable && !$silent) {
            $revert = $this->trackPropertyReverter->check(Cast::toInt($file['id'] ?? 0));
            if ($revert->hasRecord) {
                return [
                    'preview_kind'   => '',
                    'preview_icon'   => $icon,
                    'preview_title'  => '',
                    'can_restore'    => $revert->refusal === null,
                    'restore_title'  => $revert->refusal ?? 'Write this version\'s track languages, titles, and flags back into the file.',
                    'show_restore'   => true,
                    'restore_detail' => 'The earlier languages, titles, and flags are written back into the file, which keeps its current name.',
                    'no_copy_kept'   => false,
                    'fate_note'      => 'A task edited the tracks of this file where it stands and stored the values it changed.',
                    'readable_copy'  => false,
                    'has_snapshot'   => ($file['has_snapshot'] ?? false) === true,
                    'is_live'        => $isLive,
                    'extension'      => $extension,
                ];
            }
            if (($file['had_trash_copy'] ?? false) !== true && trim(Cast::toString($file['trashed_path'] ?? '')) === '') {
                return [
                    'preview_kind'   => '',
                    'preview_icon'   => $icon,
                    'preview_title'  => '',
                    'can_restore'    => false,
                    'restore_title'  => '',
                    'show_restore'   => false,
                    'restore_detail' => '',
                    'no_copy_kept'   => true,
                    'fate_note'      => $reason === DeleteReason::PROCESSED ? 'A task changed this file and kept no copy of this version.' : '',
                    'readable_copy'  => false,
                    'has_snapshot'   => ($file['has_snapshot'] ?? false) === true,
                    'is_live'        => $isLive,
                    'extension'      => $extension,
                ];
            }
        }

        return [
            'preview_kind'  => ($recoverable && $previewable) ? 'trashed' : '',
            'preview_icon'  => $icon,
            'preview_title' => $verb . ' the copy kept in trash',
            'can_restore'   => $recoverable && $keptACopy && !$verdict->isRefused(),
            'restore_title' => match (true) {
                $verdict->isRefused() => $verdict->message,
                $recoverable          => 'Put this version back. The version that replaced it moves to the trash.',
                $silent               => 'The drive that holds the copy kept in trash is not answering.',
                default               => 'The file for this version no longer exists in the trash folder.',
            },
            'show_restore'  => $keptACopy,
            'restore_detail' => 'This version goes back to its old path. The version that replaced it, and any other file at that path, move to the trash. Your media managers and media servers are told.',
            'no_copy_kept'  => false,
            'fate_note'     => '',
            'readable_copy' => $recoverable,
            'has_snapshot'  => ($file['has_snapshot'] ?? false) === true,
            'is_live'       => $isLive,
            'extension'     => $extension,
        ];
    }

    /**
     * Maps a per-file row to the result word the task monitor shows for the same
     * row, plus whether the task left the file untouched. "No impact" rows are the
     * ones hidden behind the file-history "Skipped" toggle; changes and failures
     * always stay visible.
     *
     * `runtime.job_files.status` holds an {@see \App\Tasks\Batch\Results\ItemResolution},
     * which says whether the task's logic ran, as evaluated, skipped or failed, rather
     * than what it did. Whether the file changed is a separate axis, carried by the
     * produced successor row in `new_media_file_id`. Reading `evaluated` alone as "No
     * change" therefore captions the task that replaced a file with the opposite of what
     * it
     * did, and hid it behind the "Skipped" toggle: $producedNewFile is that missing
     * axis.
     *
     * @param bool $producedNewFile The run wrote a successor media_files row for this input.
     * @param JobFileEffect|null $effect What an evaluated run row accomplished in place.
     * @param bool $matched The row is a finder's hit.
     * @return array{key: string, label: string, no_impact: bool}
     */
    private function resolveTaskDisposition(string $status, bool $producedNewFile, ?JobFileEffect $effect = null, bool $matched = false): array
    {
        $normalized = strtolower(trim($status));

        // A failure or in-flight state describes the run itself and outranks the change
        // signal, so a run that wrote an output and then failed is "Failed".
        $runState = match ($normalized) {
            'failed', 'error', 'errored'         => ['key' => 'failed', 'label' => 'Failed', 'no_impact' => false],
            'running', 'processing', 'starting'  => ['key' => 'running', 'label' => 'Processing', 'no_impact' => false],
            'queued'                             => ['key' => 'queued', 'label' => 'Queued', 'no_impact' => true],
            default                              => null,
        };
        if ($runState !== null) {
            return $runState;
        }

        // A restore names its own effect and must not be flattened into the generic
        // "Changed" the produced-successor branch below would give it.
        if ($normalized === FileRestoreService::EVENT_RESTORED) {
            return ['key' => 'changed', 'label' => 'Restored', 'no_impact' => false];
        }

        // A metadata change, such as a Servarr tag, a corrected field or a written
        // sidecar, names its own effect and is a change, because the task did the thing it
        // exists to do. It reads as "Tag added" rather than as the default's raw
        // "Media_manager_tag_added", and it is never filed as no-impact and hidden behind the
        // "Skipped" toggle. It produces no successor row, so the $producedNewFile axis
        // below cannot see it.
        $metadataKind = MetadataChangeKind::tryFrom($normalized);
        if ($metadataKind !== null) {
            return ['key' => 'changed', 'label' => $metadataKind->label(), 'no_impact' => false];
        }

        if ($producedNewFile) {
            return ['key' => 'changed', 'label' => 'Changed', 'no_impact' => false];
        }

        // An evaluated run row says what it accomplished in its effect and matched columns,
        // the words the task monitor's tabs use, so its result word agrees with its report.
        if ($normalized === 'evaluated' && $effect !== null) {
            return match ($effect) {
                JobFileEffect::Changed     => ['key' => 'changed', 'label' => 'Changed', 'no_impact' => false],
                JobFileEffect::WouldChange => ['key' => 'unchanged', 'label' => 'Would Change', 'no_impact' => true],
                JobFileEffect::Staged      => ['key' => 'unchanged', 'label' => 'Staged', 'no_impact' => false],
                JobFileEffect::Deferred    => ['key' => 'unchanged', 'label' => 'Deferred', 'no_impact' => true],
                JobFileEffect::Rejected    => ['key' => 'unchanged', 'label' => 'Rejected', 'no_impact' => true],
            };
        }
        if ($normalized === 'evaluated' && $matched) {
            return ['key' => 'found', 'label' => 'Found', 'no_impact' => false];
        }

        return match ($normalized) {
            'success', 'succeeded', 'changed' => ['key' => 'changed', 'label' => 'Changed', 'no_impact' => false],
            'skipped'                         => ['key' => 'skipped', 'label' => 'Skipped', 'no_impact' => true],
            'found', 'matched'                => ['key' => 'found', 'label' => 'Found', 'no_impact' => false],
            'evaluated', 'unchanged', 'no-op', 'noop', 'no_op' => ['key' => 'unchanged', 'label' => 'No Change', 'no_impact' => true],
            'completed'                       => ['key' => 'completed', 'label' => 'Completed', 'no_impact' => true],
            default                           => ['key' => 'unknown', 'label' => ucfirst($normalized), 'no_impact' => false],
        };
    }

    /**
     * Resolve a task definition by key, memoizing the registry lookup so a
     * history view with many task rows scans the task directory only once.
     */
    private function taskDefinition(string $taskKey): ?TaskDefinition
    {
        if ($this->taskDefinitionsById === null) {
            $this->taskDefinitionsById = $this->taskRegistry->all();
        }

        return $this->taskDefinitionsById[$taskKey] ?? null;
    }

    /**
     * Definition icons are stored as a bare Font Awesome name ("fa-file-video");
     * prepend the solid style so the view can drop it straight into a class.
     */
    private function normalizeIcon(string $icon): string
    {
        $icon = trim($icon);
        if ($icon === '') {
            return Icon::TaskFallback->classes();
        }
        if (str_contains($icon, 'fa-solid') || str_contains($icon, 'fa-regular') || str_contains($icon, 'fa-brands')) {
            return $icon;
        }

        return 'fa-solid ' . $icon;
    }

    /**
     * @param array<int|string, mixed> $tasks
     */
    public function renderHistoryTaskRow(int $mediaFileId, array $tasks, bool $isOpen = false, string $errorMessage = ''): string
    {
        return $this->viewRenderer->render('partials/history-file-tasks.php', [
            'mediaFileId'  => $mediaFileId,
            'tasks'        => $tasks,
            'isOpen'       => $isOpen,
            'errorMessage' => $errorMessage,
        ]);
    }

    /**
     * @param array{granularity: string, basis?: string, baseline?: array{file_count: int, total_size_bytes: int}|null, buckets: array<int, array{total_size_bytes: int, file_count: int, title_count?: int, start_at_ts?: int, end_at_ts?: int, added_files?: int, added_bytes?: int, removed_files?: int, removed_bytes?: int, label?: string}>} $payload
     * @param array{0: string, 1: string} $titleNoun a title's noun, singular and plural
     * @return array<string, mixed> Each returned 'buckets' row also carries
     *     'change_percent_label', the size delta as a percentage of the previous bucket's
     *     size. It is a dash when there is no previous bucket and 'New' when the bucket
     *     grew from zero. The first bucket compares with the payload's baseline.
     */
    public function buildFolderHistoryViewModel(array $payload, string $path, string $requestedGranularity, array $titleNoun = GrowthMeasures::TITLES, bool $hasEvents = false): array
    {
        $granularity = (string) ($payload['granularity'] ?? $requestedGranularity);
        $basis = FolderGrowthBasis::fromQuery((string) ($payload['basis'] ?? ''));
        $buckets = array_values(array_filter((array) ($payload['buckets'] ?? []), static fn(array $bucket): bool => isset($bucket['start_at_ts'], $bucket['end_at_ts'])));
        $baseline = $payload['baseline'] ?? null;

        $chartBuckets = [];
        $points = ['titles' => [], 'files' => [], 'size' => []];
        $measures = new GrowthMeasures($this->byteFormatter->format(...), $titleNoun);
        $previousSize = $baseline !== null ? (int) $baseline['total_size_bytes'] : null;
        foreach ($buckets as $bucket) {
            $sizeBytes = (int) ($bucket['total_size_bytes'] ?? 0);
            $fileCount = (int) ($bucket['file_count'] ?? 0);
            $label = $this->formatFolderBucketLabel((int) ($bucket['start_at_ts'] ?? 0), (int) ($bucket['end_at_ts'] ?? 0), $granularity);
            $changeBytes = $previousSize === null ? 0 : $sizeBytes - $previousSize;
            $changeLabel = '—';
            $changePercentLabel = '—';
            $changeTone = BadgeTone::Neutral;
            // The first period of a folder's whole history holds everything first indexed,
            // so its arrivals are not shown as growth.
            $added = $previousSize === null ? null : $this->folderFlow((int) ($bucket['added_files'] ?? 0), (int) ($bucket['added_bytes'] ?? 0), 'added');
            $removed = $previousSize === null ? null : $this->folderFlow((int) ($bucket['removed_files'] ?? 0), (int) ($bucket['removed_bytes'] ?? 0), 'removed');
            if ($previousSize !== null) {
                $changeLabel = $this->byteFormatter->format(abs($changeBytes));
                if ($previousSize > 0) {
                    $changePercentLabel = sprintf('%+.1f%%', ($changeBytes / $previousSize) * 100);
                } elseif ($changeBytes > 0) {
                    $changePercentLabel = 'New';
                }
                if ($changeBytes > 0) {
                    $changeLabel = '▲ ' . $changeLabel;
                    $changeTone = BadgeTone::Success;
                } elseif ($changeBytes < 0) {
                    $changeLabel = '▼ ' . $changeLabel;
                    $changeTone = BadgeTone::Danger;
                }
            }

            $chartBuckets[] = [
                'label'                => $label,
                'file_count'           => $fileCount,
                'total_size_bytes'     => $sizeBytes,
                'total_size_label'     => $this->byteFormatter->format($sizeBytes),
                'change_bytes'         => $changeBytes,
                'change_label'         => $changeLabel,
                'change_percent_label' => $changePercentLabel,
                'change_tone'          => $changeTone->value,
                'added_label'          => $added['label'] ?? '—',
                'added_title'          => $added['title'] ?? '',
                'removed_label'        => $removed['label'] ?? '—',
                'removed_title'        => $removed['title'] ?? '',
            ];
            $details = [
                'files' => [$added['files'] ?? '', $removed['files'] ?? ''],
                'size'  => [$added['size'] ?? '', $removed['size'] ?? ''],
            ];
            foreach (['titles' => (int) ($bucket['title_count'] ?? 0), 'files' => $fileCount, 'size' => $sizeBytes] as $measure => $value) {
                $points[$measure][] = [
                    'label'  => $label,
                    'value'  => $value,
                    'text'   => $measures->text($measure, $value),
                    'detail' => implode(', ', array_filter($details[$measure] ?? [])),
                ];
            }
            $previousSize = $sizeBytes;
        }

        return [
            'path'                  => $path,
            'display_path'          => $this->formatFolderHistoryPathLabel($path),
            'granularity'           => $granularity,
            'requested_granularity' => $requestedGranularity,
            'granularity_options'   => [
                ['value' => 'day', 'label' => 'Day'],
                ['value' => 'week', 'label' => 'Week'],
                ['value' => 'month', 'label' => 'Month'],
                ['value' => 'year', 'label' => 'Year'],
            ],
            'basis'                 => $basis->value,
            'basis_options'         => [
                [
                    'value' => FolderGrowthBasis::FileDate->value,
                    'label' => 'File Date',
                    'title' => 'Dates each file by its modification time, and a replaced file by when its replacement arrived',
                ],
                [
                    'value' => FolderGrowthBasis::DateFound->value,
                    'label' => 'Date Found',
                    'title' => 'Dates each file by the scans that found it and noticed it gone',
                ],
            ],
            'buckets'               => array_reverse($chartBuckets),
            'measure_names'         => $measures->labels(),
            'measure'               => self::FOLDER_MEASURE,
            'charts_html'           => $chartBuckets === [] ? '' : implode('', array_map(
                static fn(string $measure): string => GrowthChart::lineHtml(
                    $points[$measure],
                    static fn(int $value): string => $measures->text($measure, $value),
                    $measures->label($measure),
                    $measure,
                    $measure === self::FOLDER_MEASURE,
                    'lg',
                ),
                array_keys($points),
            )),
            'has_events'            => $hasEvents,
            'bucket_count'          => count($chartBuckets),
            'empty_message'         => $chartBuckets === [] ? 'No file activity recorded for this folder.' : '',
        ];
    }

    public function renderHistoryError(string $message): string
    {
        return EmptyState::html($message, icon: Icon::ErrorAlert, error: true);
    }

    /**
     * Best-effort parse of a scene/anime release filename into the parts worth
     * showing on their own: the SxxExx code, a clean episode title, and the bracketed
     * quality, source and codec tags. It is best-effort throughout, and an unparseable
     * name falls back to the whole filename as the title.
     *
     * @return array{episode_code: string, title: string, tags: list<string>}
     */
    private function parseReleaseName(string $filename): array
    {
        $base = preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', trim($filename)) ?? trim($filename);

        $episodeCode = '';
        if (preg_match('/S\d{1,4}E\d{1,4}(?:-E\d{1,4})?/i', $base, $m) === 1) {
            $episodeCode = strtoupper($m[0]);
        }

        $tags = [];
        if (preg_match_all('/\[([^\]]+)\]/', $base, $tagMatches) > 0) {
            foreach ($tagMatches[1] as $tag) {
                $tag = trim((string) $tag);
                if ($tag !== '') {
                    $tags[] = $tag;
                }
            }
        }

        // Episode title: the text between the last bracket group and the
        // trailing "-ReleaseGroup", e.g. "…[JA] - Real Title -Kitsune".
        $title = '';
        if (preg_match('/]\s*-\s*(.+?)\s*-[^-\s][^-]*$/', $base, $tm) === 1) {
            $title = trim((string) $tm[1]);
        }

        if ($title === '') {
            // No bracket or group structure, so strip bracket tags, collapse whitespace
            // and use whatever readable text remains.
            $stripped = preg_replace('/\[[^\]]*]/', '', $base) ?? $base;
            $stripped = preg_replace('/\s{2,}/', ' ', $stripped) ?? $stripped;
            // Removing a bracket group between two " - " separators leaves a
            // dangling "001 - - Red Night"; collapse any run of adjacent dash
            // separators back to a single " - ".
            $stripped = preg_replace('/(?:-\s+)+-/', '-', $stripped) ?? $stripped;
            $title = trim($stripped, " -");
        }

        if ($title === '') {
            $title = $base;
        }

        return ['episode_code' => $episodeCode, 'title' => $title, 'tags' => $tags];
    }

    /**
     * Maps a version's live or deleted state to a UI status carrying a stable key, a
     * label, a Font Awesome icon and a one-sentence explanation of how the version ended
     * that way. The key drives color through the `.history-version--{key}` class, which
     * covers live, moved, replaced, missing and removed.
     *
     * The map itself lives in {@see DeleteReasonVocabulary}, because the Settings Trash
     * page renders the same column and a second copy of the vocabulary would be free to
     * disagree with this one about a reason whose storage wording means the opposite of
     * what it sounds like.
     *
     * @return array{key: string, label: string, icon: string, explanation: string}
     */
    private function resolveVersionStatus(bool $isLive, string $deletedReason, ?string $changeVerb = null): array
    {
        return $isLive
            ? DeleteReasonVocabulary::live()
            : DeleteReasonVocabulary::of($deletedReason, $changeVerb);
    }

    private function formatHistoryDate(string $value): string
    {
        return $this->dateFormatterFactory->create()->absolute($value);
    }

    /**
     * The Added or Removed cell of one folder period: the size as its label, the file count
     * as its tooltip, and each with its verb for the chart point of its measure. A period
     * with no files reads as a dash.
     *
     * @return array{label: string, title: string, files: string, size: string}
     */
    private function folderFlow(int $files, int $bytes, string $verb): array
    {
        if ($files === 0) {
            return ['label' => '—', 'title' => '', 'files' => '', 'size' => ''];
        }

        $size = $this->byteFormatter->format($bytes);

        return [
            'label' => $size,
            'title' => CountFormatter::withNoun($files, 'file', 'files') . ' ' . $verb,
            'files' => CountFormatter::format($files) . ' ' . $verb,
            'size'  => $size . ' ' . $verb,
        ];
    }

    private function formatFolderBucketLabel(int $startTs, int $endTs, string $granularity): string
    {
        return $this->dateFormatterFactory->create()->periodLabel($startTs, $endTs, $granularity);
    }

    private function formatFolderHistoryPathLabel(string $path): string
    {
        $path = PathNormalizer::normalize($path);
        return $path !== '' ? $path : '/';
    }
}
