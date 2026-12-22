<?php
declare(strict_types=1);

use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileUseCheckReport;
use App\Tasks\Execution\History\JobFileState;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Rename\RenameReport;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\FileNameDiff;
use App\Web\Presenters\FoundFilesChoice;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\PreviewableMedia;
use App\Web\Presenters\RestoreDetail;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\SubtitleOutputControls;
use App\Web\Presenters\TaskLogLink;
use App\Web\Presenters\TaskMonitorRowStatus;
use App\Web\Presenters\TrashCopyLabel;
use App\Web\Presenters\TrashCopyRoleVocabulary;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\Files\MediaInfoVersionReader;
use App\Web\Services\Files\WrittenFileReader;

/**
 * One file row of the task monitor, and the single source of truth for it.
 *
 * Two paths render it: the list pull, included from task-monitor-files.php, and the live
 * per-row swap, rendered by GET /partials/task-monitor/{jobId}/row/{mediaFileId} and
 * swapped in by its id.
 *
 * A row is a status icon, the file name with the result under it, and its actions. The
 * name is one string: a rename marks what it removed and added in place, and a long name
 * is split so its head is cut and its tail is always shown. The time column shows only
 * with the Times toggle, and the full path shows with the Full paths toggle; both are
 * classes on the modal, so the row renders the same either way.
 *
 * The result line is the run's own sentence about the file when it wrote one, a
 * FileReport, and otherwise the task's wording for the outcome. The report's details, such
 * as the languages a run removed or a failure's command output, sit under it and show with
 * the Details toggle.
 *
 * Every file the run produced or set aside is one line of the Files menu, named by its
 * role, with its preview at the right. A row with one live file and nothing else shows a
 * plain preview button instead, and a row with nothing to open shows an inert one that
 * says why. Allow Again, which lifts a task's skip of a file whose staged output a person
 * rejected, shows on the row of a later run that passed over the file, and on the row of the run
 * that staged it for as long as the skip stands, which the row's `skip_stands` reads from the skip
 * itself, so the button leaves that row once anything lifts the skip. A run that replaced a file carries Compare, beside the log and at the
 * end of the Files menu, while its Before can be read: a sidecar subtitle's copy in the trash,
 * or a video or audio file's copy or the MediaInfo kept when it was replaced. A split's
 * Compare opens its first part, and the dialog offers the others. A dry run of Write NFO Files carries
 * Compare on each file it would write, and on one somebody else wrote.
 *
 * Variables consumed, set by the caller before include or view render:
 *
 * @param array{
 *     id?:                 int,     // file_history_id (tfh.id)
 *     media_file_id?:      int,
 *     new_media_file_id?:  int,
 *     result_status?:      string,  // preferred; falls back to status
 *     status?:             string,
 *     effect?:             string|null,
 *     matched?:            int|null,
 *     resolved_at?:        string|null,
 *     report_json?:        string|null,
 *     file_path?:          string,
 *     staged_copy_label?:  string, // a copy of a video that waits in Staged Files: the video's file name and the page, marked
 *     filename?:           string,
 *     file_extension?:     string,
 *     new_file_path?:      string,
 *     new_filename?:       string,
 *     file_icon_html?:     string,
 *     trash_copies_json?:  string,  // JSON array of the run's backup copies, from task_trash_copies
 *     has_track_revert?:   int,     // 1 when the run stored the track properties it changed
 *     track_revert_refusal?: string, // why Restore cannot write the record back, '' when it can
 *     has_file_log?:       bool,
 *     new_file_extension?: string,
 *     output_files_json?: string,
 *     original_deleted_at?:   string, // set once the original was superseded
 *     original_trashed_path?: string, // absolute path the original was moved to
 *     original_has_snapshot?: int,    // 1 when MediaInfo History kept the original's MediaInfo
 *     restored?: int,                 // 1 when the original was put back after the run
 *     retried_in_job_id?: int|null,   // the latest task that retries this file, from Retry
 *     skip_stands?: int,              // 1 when the row's output was rejected and its task still skips the file
 * } $row
 *     Single file result row. An empty array renders nothing.
 * @param int $jobId The task job ID, for the log, compare and restore URLs.
 * @param int $inFlightMediaFileId The file an unfinished run is processing, or 0. A queued
 *     row of that file reads Processing.
 * @param array{category?: string, result_profile?: string, change_verb?: string, processed_verb?: string, result_words?: array<string, string>} $definition
 *     Task definition metadata, [] when unavailable.
 * @param DateFormatter|null $dateFormatter The per-request template global.
 * @param bool $inUnit Whether the row lists a file of a season's or title's row, whose Retry is the unit's.
 * @param FoundFilesChoice|null $foundChoice The check boxes of a finished dry run that has not run
 *     for real. A row it would change draws its box in place of its status icon, checked unless a
 *     person left the file out. A file of a season or title is chosen with its unit's row.
 */

/** @var array{id?: int, media_file_id?: int, new_media_file_id?: int, result_status?: string, status?: string, effect?: string|null, matched?: int|null, resolved_at?: string|null, report_json?: string|null, file_path?: string, staged_copy_label?: string, filename?: string, file_extension?: string, new_file_path?: string, new_filename?: string, file_icon_html?: string, trash_copies_json?: string, has_track_revert?: int, track_revert_refusal?: string, has_file_log?: bool, new_file_extension?: string, output_files_json?: string, original_deleted_at?: string|null, original_trashed_path?: string|null, original_has_snapshot?: int, restored?: int, retried_in_job_id?: int|null, skip_stands?: int} $row */
$row = is_array($row ?? null) ? $row : [];

if ($row === []) {
    return;
}


/** @var array{category?: string, result_profile?: string, change_verb?: string, processed_verb?: string, result_words?: array<string, string>} $definition */
$definition = is_array($definition ?? null) ? $definition : [];
$jobId = Cast::toInt($jobId ?? 0);
$inFlightMediaFileId = Cast::toInt($inFlightMediaFileId ?? 0);
/** @var DateFormatter|null $rowDateFormatter */
$rowDateFormatter = ($dateFormatter ?? null) instanceof DateFormatter ? $dateFormatter : null;

$profile = TaskResultProfile::tryFrom(strtolower(Cast::toString($definition['result_profile'] ?? 'mutation')))
    ?? TaskResultProfile::Mutation;
$wording = TaskResultWording::fromDefinitionArray($definition);

// Row data.

$origFileId = (int) ($row['media_file_id'] ?? 0);
$newFileId = (int) ($row['new_media_file_id'] ?? 0);
$rowId = 'tmr-row-' . ($origFileId > 0 ? $origFileId : ($newFileId > 0 ? $newFileId : '0'));

$filePath = (string) ($row['file_path'] ?? '');
$filename = (string) ($row['filename'] ?? '');
$newFilePath = (string) ($row['new_file_path'] ?? '');
$newFilename = (string) ($row['new_filename'] ?? basename($newFilePath));
$displayPath = $filename !== '' ? $filename : basename($filePath);
// A copy of a video that waits in Staged Files is named by its video, and its path line says where it
// waits, because the copy's own path holds a name Tabularr gave it.
$stagedCopyLabel = Cast::toString($row['staged_copy_label'] ?? '');
$hasLog = (bool) ($row['has_file_log'] ?? false);
$fileHistId = (int) ($row['id'] ?? 0);

// The outcome: a group for the icon and color, and a result line in the task's words.

$status = strtolower(trim((string) ($row['result_status'] ?? $row['status'] ?? 'queued')));
if ($status === 'queued' && $inFlightMediaFileId > 0 && $origFileId === $inFlightMediaFileId) {
    $status = 'processing';
}
$effect = (string) ($row['effect'] ?? '');
$changed = $effect === 'changed'
    || (int) ($row['matched'] ?? 0) === 1
    || ($effect === '' && ($newFileId > 0 || in_array($status, ['changed', 'found', 'matched'], true)));
[$group, $resultLine] = match (true) {
    $status === 'queued'                                               => ['queued', 'Queued'],
    in_array($status, ['processing', 'running', 'starting'], true)     => ['processing', 'Processing'],
    in_array($status, ['failed', 'errored'], true)                     => ['failed', 'Failed'],
    $status === 'skipped'                                              => ['skipped', 'Skipped'],
    // The output waits in Staged Files, so the run did its work and the change is not made yet.
    $effect === 'staged'                                               => ['staged', 'Staged'],
    $effect === 'rejected'                                             => ['unchanged', 'Rejected'],
    $effect === 'would_change'                                         => ['changed', 'Would Change'],
    $changed && $profile === TaskResultProfile::Finder                 => ['changed', $wording->match],
    $changed                                                           => ['changed', ucfirst($wording->changed)],
    $profile === TaskResultProfile::Finder                             => ['unchanged', $wording->notMatch],
    $profile === TaskResultProfile::Inspection                         => ['unchanged', ucfirst($wording->processed)],
    default                                                            => ['unchanged', 'No Change'],
};
// The run's own sentence about the file wins over the generic wording, once it resolved.
/** @var FileReport|null $report */
$report = $row['report'] ?? null;
if ($report !== null && $report->summary !== '' && !in_array($group, ['queued', 'processing'], true)) {
    // A rejected output was made and then refused, so its sentence alone would read as done.
    $resultLine = $effect === 'rejected' ? 'Rejected: ' . $report->summary : $report->summary;
}
$reportDetails = $report !== null ? $report->details : [];
// A file a check of Skip Files in Use deferred names that check and where it is set in a tooltip.
$fileUseCheck = FileUseCheckReport::tooltip($report);
// The original this run replaced was put back afterward, by Restore Original or in File History.
$restored = (int) ($row['restored'] ?? 0) === 1;
// A deferred or failed file that Retry handed to a later task names that task, so the row says
// the retry is under way rather than still reading as left behind.
$retriedInJobId = Cast::toInt($row['retried_in_job_id'] ?? 0);
// The status chooses the icon and the colors, in TaskMonitorRowStatus alone. A file the task
// could not do its work on reads apart from one that needed nothing, because the task declares
// which of its reasons are which, so an earlier run reads the same.
$rowStatus = TaskMonitorRowStatus::of(
    $status,
    $effect,
    $changed,
    $profile,
    Cast::toString($definition['category'] ?? ''),
    $report,
    $report !== null && BlockedReasons::contain(Cast::toString($definition['class_name'] ?? ''), $report->summary),
    $restored,
);
$groupClass = $rowStatus->rowClass();
$statusIcon = $rowStatus->iconClasses();

// The name, as one string with a rename marked in place, split into head and tail.

// A title's row whose report names the folder's new name, as a run of Rename Title Folders to
// Match Media Manager that renamed the title folder or would rename it does, shows that rename
// in place of the first file's name.
$subjectRename = $report !== null && $report->subject !== ''
    ? array_find($reportDetails, static fn(FileReportDetail $detail): bool => $detail->kind === FileReportDetail::TAGS && $detail->label === RenameReport::NEW_NAME && count($detail->items) === 1)
    : null;
if ($report !== null && $subjectRename !== null) {
    $displayPath = $report->subject;
    $newFilename = $subjectRename->items[0]['text'];
    $reportDetails = array_values(array_filter($reportDetails, static fn(FileReportDetail $detail): bool => $detail !== $subjectRename));
}
// A dry run has no new file, so the name a real run would give it is the report's.
$wouldBeNamed = $effect === 'would_change' && $newFilename === ''
    ? array_find($reportDetails, static fn(FileReportDetail $detail): bool => $detail->kind === FileReportDetail::TAGS && $detail->label === RenameReport::NEW_NAME)
    : null;
if ($wouldBeNamed !== null && count($wouldBeNamed->items) === 1) {
    $newFilename = $wouldBeNamed->items[0]['text'];
    $reportDetails = array_values(array_filter($reportDetails, static fn(FileReportDetail $detail): bool => $detail !== $wouldBeNamed));
}
$hasRename = $newFilename !== '' && $newFilename !== $displayPath;
// A report about the name itself shows the whole name, wrapping, and its details always, so
// what a shortened name kept, and why a name could not be shortened, can be read in full.
$wholeName = $report?->code === FileReport::CODE_WHOLE_NAME;
// A row that stands for a whole title, such as a series the Plex lock task locks, is named for
// that title, and its path line is the title's folder, rather than the first file the run was
// given for it, which would read as if the task worked on that one file.
$rowSubject = $report !== null && ($subjectRename !== null || !$hasRename) ? $report->subject : '';
$subjectFolder = '';
if ($rowSubject !== '') {
    $unixPath = PathNormalizer::toUnix($filePath);
    $at = strrpos($unixPath, '/' . $rowSubject . '/');
    $subjectFolder = $at === false ? '' : substr($unixPath, 0, $at + strlen($rowSubject) + 1);
}
$rowName = $rowSubject !== '' ? $rowSubject : $displayPath;
$nameSegments = FileNameDiff::segments($rowName, $hasRename ? $newFilename : '');
$nameParts = $wholeName ? ['head' => $nameSegments, 'tail' => []] : FileNameDiff::split($nameSegments);
$nameTitle = $hasRename ? $displayPath . ' → ' . $newFilename : $rowName;
$renderSegments = static function (array $segments): string {
    $html = '';
    foreach ($segments as $segment) {
        /** @var array{kind: string, text: string} $segment */
        $html .= match ($segment['kind']) {
            FileNameDiff::REMOVED => '<del>' . ViewEscape::escape($segment['text']) . '</del>',
            FileNameDiff::ADDED   => '<ins>' . ViewEscape::escape($segment['text']) . '</ins>',
            default               => ViewEscape::escape($segment['text']),
        };
    }
    return $html;
};
/** @var string $nameHeadHtml Markup from $renderSegments, which escapes every run it writes. */
$nameHeadHtml = $renderSegments($nameParts['head']);
/** @var string $nameTailHtml Markup from $renderSegments, which escapes every run it writes. */
$nameTailHtml = $renderSegments($nameParts['tail']);

// Restore.
//
// Restorability is a fact about this row. A run that replaced or trashed a file left a copy
// of the original, and either that copy is still there or it is not. The authority is the
// trashed path recorded when the original was moved, so this survives a changed trash
// directory. A restore only makes sense once the original was superseded, and either of two
// signals says a copy was kept: a recorded trash path or a successor row.

/** @var list<array{id?: int, role?: string, trash_path?: string, track?: int|null, track_json?: string|null}> $trashCopies */
$trashCopies = $row['trash_copies'] ?? [];

$originalTrashedPath = trim((string) ($row['original_trashed_path'] ?? ''));
$originalIsDeleted = ($row['original_deleted_at'] ?? null) !== null;
$restoreCandidate = ($definition['class_name'] ?? '') !== MoveFiles::class
    && $origFileId > 0
    && $originalIsDeleted
    && ($originalTrashedPath !== '' || $newFileId > 0);
$canRestore = false;
$restoreTitle = '';
$hasTrackRevert = (bool) ($row['has_track_revert'] ?? false);
// A split's original comes back in place of its parts, which the Trash page says the same way.
$restoreDetail = $hasTrackRevert
    ? 'The earlier languages, titles, and flags are written back into the file, which keeps its current name.'
    : (($definition['class_name'] ?? '') === SplitMultiEpisodeFile::class ? RestoreDetail::SPLIT_ORIGINAL : 'The original file goes back to its old path. The version that replaced it, and any other file at that path, move to the trash. Your media managers and media servers are told.');
$noCopyKept = false;
if ($restoreCandidate) {
    if ($hasTrackRevert) {
        // The controller runs File History's check. A row it did not check is not offered.
        $trackRevertRefusal = $row['track_revert_refusal'] ?? 'The track properties have not been checked.';
        $canRestore = $trackRevertRefusal === '';
        $restoreTitle = $canRestore ? 'Write the earlier track languages, titles, and flags back into the file' : $trackRevertRefusal;
    } elseif ($originalTrashedPath !== '') {
        $canRestore = is_file(WindowsLongPath::forPhp($originalTrashedPath));
        $restoreTitle = $canRestore
            ? 'Put the original file back, moving the current file to trash'
            : 'The original file no longer exists. It is not at ' . $originalTrashedPath;
    } else {
        $noCopyKept = true;
    }
}

// The files this run touched, one entry per file, named by its role.

/**
 * Describes one preview action for its standalone button or menu row.
 *
 * @param array<string, string> $data
 * @return array{action: string, data: array<string, string>, title: string, icon: string}
 */
$previewControl = static fn(string $action, array $data, string $title, string $icon): array => [
    'action' => $action, 'data' => $data, 'title' => $title, 'icon' => $icon,
];

/**
 * Escapes the attributes shared by every preview control.
 *
 * @param array<string, string> $data
 */
$previewAttributes = static function (string $action, array $data, string $title): string {
    $attributes = ' data-tooltip="' . ViewEscape::escape($title) . '"'
        . ' aria-label="' . ViewEscape::escape($title) . '"'
        . ' data-action="' . ViewEscape::escape($action) . '"';
    foreach ($data as $key => $value) {
        $attributes .= ' data-' . $key . '="' . ViewEscape::escape(Cast::toString($value)) . '"';
    }
    return $attributes;
};

/** @var list<array{role: string, state: string, name: string, icon: string, isNew: bool, preview: array{action: string, data: array<string, string>, title: string, icon: string}}> $runFiles */
$runFiles = [];

$originalExt = strtolower(ltrim((string) ($row['file_extension'] ?? ''), '.'));
if ($originalExt === '') {
    $originalExt = strtolower(ltrim(TempDirectoryNames::extensionOf($filePath), '.'));
}

// The row's own file, while it is still the live file on disk. `deleted_at` is the
// authority: once the run superseded or trashed it, only the trash routes reach a copy.
$ownLiveFile = !$originalIsDeleted && $origFileId > 0 && PreviewableMedia::isPreviewable($originalExt);
if ($ownLiveFile) {
    $runFiles[] = [
        'role' => 'File',
        'state' => 'Current file',
        'name' => $displayPath,
        'icon' => 'fa-solid fa-file',
        'isNew' => false,
        'preview' => $previewControl(
            'preview.open',
            ['file-id' => (string) $origFileId, 'ext' => $originalExt, 'label' => $displayPath],
            'Preview ' . $displayPath,
            Icon::previewControl(PreviewableMedia::isPlayable($originalExt))->classes(),
        ),
    ];
}

// A file a later scan recorded as a new version, such as one whose time was touched, is no
// longer the row's own file, but the file now at its path is the same file in a newer version,
// so the row offers that one and says it changed after the run.
$laterFileId = Cast::toInt($row['later_media_file_id'] ?? 0);
$laterLiveFile = !$ownLiveFile && $originalIsDeleted && $laterFileId > 0 && $newFileId < 1 && PreviewableMedia::isPreviewable($originalExt);
if ($laterLiveFile) {
    $runFiles[] = [
        'role' => 'File',
        'state' => 'Changed after this run',
        'name' => $displayPath,
        'icon' => 'fa-solid fa-file',
        'isNew' => false,
        'preview' => $previewControl(
            'preview.open',
            ['file-id' => (string) $laterFileId, 'ext' => $originalExt, 'label' => $displayPath],
            'Preview the file now at this path, which changed after this run: ' . $displayPath,
            Icon::previewControl(PreviewableMedia::isPlayable($originalExt))->classes(),
        ),
    ];
}

// The original, once the run moved it to trash, addressed by its row id, so the server
// resolves the exact copy and can transcode it.
if ($originalTrashedPath !== '' && $origFileId > 0) {
    $tfExt = TrashDirectoryNames::extensionOf($originalTrashedPath);
    if ($tfExt === '') {
        $tfExt = $originalExt;
    }
    $runFiles[] = [
        'role' => 'Before',
        'state' => 'Original, in trash',
        'name' => TrashDirectoryNames::withoutSuffix(basename($originalTrashedPath)),
        'icon' => 'fa-solid fa-file',
        'isNew' => false,
        'preview' => $previewControl(
            'preview.open-trashed-version',
            ['file-id' => (string) $origFileId, 'ext' => $tfExt, 'label' => $displayPath . ' (original)'],
            'Preview the original: ' . TrashDirectoryNames::withoutSuffix(basename($originalTrashedPath)),
            Icon::previewControl(PreviewableMedia::isPlayable($tfExt))->classes(),
        ),
    ];
}

// The file the run produced in its place.
if ($newFileId > 0) {
    $newExt = strtolower(ltrim(TempDirectoryNames::extensionOf($newFilePath), '.'));
    if ($newExt === '') {
        $newExt = strtolower(ltrim((string) ($row['new_file_extension'] ?? ''), '.'));
    }
    $newName = $newFilename !== '' ? $newFilename : basename($newFilePath);
    $runFiles[] = [
        'role' => 'After',
        'state' => 'Current file',
        'name' => $newName,
        'icon' => 'fa-solid fa-file',
        'isNew' => true,
        'preview' => $previewControl(
            'preview.open',
            ['file-id' => (string) $newFileId, 'ext' => $newExt, 'label' => $newName],
            'Preview the new file: ' . $newName,
            Icon::previewControl(PreviewableMedia::isPlayable($newExt))->classes(),
        ),
    ];
}

// Accepted split outputs have separate identities and no single successor row.
/** @var array<int, mixed>|null $outputFiles */
$outputFiles = $row['output_files'] ?? [];
if (is_array($outputFiles)) {
    foreach ($outputFiles as $output) {
        if (!is_array($output)) {
            continue;
        }
        $outputId = $output['id'] ?? null;
        if (!is_int($outputId)) {
            continue;
        }
        if ($outputId < 1 || $outputId === $newFileId) {
            continue;
        }
        $outputPath = $output['path'] ?? '';
        $outputName = $output['name'] ?? null;
        $outputExtension = $output['extension'] ?? '';
        $outputName = is_string($outputName) ? $outputName : basename(is_string($outputPath) ? $outputPath : '');
        $outputExt = strtolower(ltrim(is_string($outputExtension) ? $outputExtension : '', '.'));
        $runFiles[] = [
            'role' => 'After',
            'state' => 'Current file',
            'name' => $outputName,
            'icon' => 'fa-solid fa-file',
            'isNew' => true,
            'preview' => $previewControl(
                'preview.open',
                ['file-id' => (string) $outputId, 'ext' => $outputExt, 'label' => $outputName],
                'Preview the new file: ' . $outputName,
                Icon::previewControl(PreviewableMedia::isPlayable($outputExt))->classes(),
            ),
        ];
    }
}

// The files the run added beside the row's file, such as an extracted track or a converted
// subtitle kept beside its source, which the run's `added` events name.
$shownIds = array_map(static fn(array $entry): string => Cast::toString($entry['preview']['data']['file-id'] ?? ''), $runFiles);
/** @var array<int, mixed> $addedFiles */
$addedFiles = is_array($row['added_files'] ?? null) ? $row['added_files'] : [];
foreach ($addedFiles as $added) {
    if (!is_array($added) || !is_int($added['id'] ?? null) || $added['id'] < 1 || in_array((string) $added['id'], $shownIds, true)) {
        continue;
    }
    $addedName = Cast::toString($added['name'] ?? '');
    $addedName = $addedName !== '' ? $addedName : basename(Cast::toString($added['path'] ?? ''));
    $addedExt = strtolower(ltrim(Cast::toString($added['extension'] ?? ''), '.'));
    $shownIds[] = (string) $added['id'];
    $runFiles[] = [
        'role' => 'Added',
        'state' => $addedName,
        'name' => $addedName,
        'icon' => 'fa-solid fa-file-circle-plus',
        'isNew' => true,
        'preview' => $previewControl(
            'preview.open',
            ['file-id' => (string) $added['id'], 'ext' => $addedExt, 'label' => $addedName],
            'Preview the added file: ' . $addedName,
            Icon::previewControl(PreviewableMedia::isPlayable($addedExt))->classes(),
        ),
    ];
}

// The .plexmatch and NFO files the run wrote beside the row's file, which the run's
// `sidecar_written` events record. Each opens a read-only view by its event, so the request names
// no path, and the view reads only the path the run recorded.
/** @var list<array{id: int, name: string}> $writtenEvents */
$writtenEvents = is_array($row['written_files'] ?? null) ? $row['written_files'] : [];
$writtenFiles = array_map(static fn(array $written): array => [
    'url'  => '/partials/tasks/' . $jobId . '/written/' . $written['id'],
    'name' => $written['name'],
], $writtenEvents);
// A row that stands for no library file, such as Write NFO Files' row of a tvshow.nfo, is the
// file the run wrote when the run changed it, and it opens by the row.
$rowFileName = basename(PathNormalizer::toUnix($filePath));
if ($origFileId < 1 && $fileHistId > 0 && $effect === 'changed' && WrittenFileReader::isWrittenKind($rowFileName)) {
    $writtenFiles[] = ['url' => '/partials/tasks/' . $jobId . '/written-row/' . $fileHistId, 'name' => $rowFileName];
}

// The outputs that wait in Staged Files, which play before Accept as they do on that page.
$stagedOutputId = Cast::toInt($row['staged_output_id'] ?? 0);
/** @var list<array{index: int, role: string, name: string, ext: string, start: float}> $stagedOutputs */
$stagedOutputs = $stagedOutputId > 0 && is_array($row['staged_outputs'] ?? null) ? $row['staged_outputs'] : [];
$stagedPart = 0;
foreach ($stagedOutputs as $stagedOutput) {
    $isPart = $stagedOutput['role'] === 'part';
    $stagedPart += $isPart ? 1 : 0;
    $runFiles[] = [
        'role' => $isPart ? 'Part ' . $stagedPart : 'Output',
        'state' => $stagedOutput['name'],
        'name' => $stagedOutput['name'],
        'icon' => Icon::StagedFiles->classes(),
        'isNew' => true,
        'preview' => $previewControl(
            'preview.open-staged',
            ['staged-id' => (string) $stagedOutputId, 'index' => (string) $stagedOutput['index'], 'ext' => $stagedOutput['ext'], 'label' => $stagedOutput['name']],
            'Preview the output waiting in Staged Files: ' . $stagedOutput['name'],
            Icon::previewControl(PreviewableMedia::isPlayable($stagedOutput['ext']))->classes(),
        ),
    ];
}

// Companion files the run set aside. TrashCopyRoleVocabulary names every role a run records,
// and TrashCopyLabel names the track each copy holds. A subtitle track's original is listed
// once, as its first copy, because a run that converts and then cleans a track keeps a copy
// before each step and the later one holds what the Converted copy already shows.
foreach (TrashCopyLabel::firstOriginalPerTrack($trashCopies) as $tsf) {
    $tsfFilename = Cast::toString($tsf['trash_path'] ?? '');
    $tsfId = Cast::toInt($tsf['id'] ?? 0);
    if ($tsfFilename === '' || $tsfId < 1) {
        continue;
    }
    $tsfRole = Cast::toString($tsf['role'] ?? '');
    $tsfExt = TrashDirectoryNames::extensionOf($tsfFilename);
    $tsfVocabulary = TrashCopyRoleVocabulary::of($tsfRole);
    $tsfLabel = $tsfVocabulary['label'];
    $tsfState = TrashCopyLabel::track($tsf, $tsfExt);
    $runFiles[] = [
        'role' => $tsfLabel,
        'state' => $tsfState,
        'name' => TrashDirectoryNames::withoutSuffix(basename($tsfFilename)),
        'icon' => $tsfVocabulary['icon'],
        'isNew' => false,
        'preview' => $previewControl(
            'preview.open-trash',
            ['copy-id' => (string) $tsfId, 'ext' => $tsfExt, 'label' => $tsfLabel],
            'Preview ' . strtolower($tsfLabel) . ': ' . TrashDirectoryNames::withoutSuffix(basename($tsfFilename)),
            Icon::previewControl(PreviewableMedia::isPlayable($tsfExt))->classes(),
        ),
    ];
}

// The subtitle tracks the run wrote into the video, each with View, Compare, and Edit, read from
// the staged video while it waits and from the run's new version once it is in the library.
$stagedVideoIndex = -1;
foreach ($stagedOutputs as $stagedOutput) {
    if ($stagedOutput['role'] !== 'beside' && PreviewableMedia::isPlayable($stagedOutput['ext'])) {
        $stagedVideoIndex = $stagedOutput['index'];
        break;
    }
}
// A track the run rewrote in its place compares with the same track of the video the run read: the
// library's video while the output waits, and the original's copy in the trash once it was replaced.
$readsSource = $stagedVideoIndex >= 0 || ($originalTrashedPath !== '' && is_file(WindowsLongPath::forPhp($originalTrashedPath)));
$subtitleOutputControls = $report !== null && !in_array($group, ['queued', 'processing'], true)
    ? SubtitleOutputControls::for($report->subtitleOutputs, $stagedVideoIndex >= 0 ? $stagedOutputId : 0, $stagedVideoIndex, $newFileId > 0 ? $newFileId : $origFileId, $readsSource ? $origFileId : 0)
    : [];

// Compare opens the run's Before and After in the compare dialog, over the monitor, or the
// first part of a split. It is offered while the Before can be read: a sidecar subtitle's copy
// in the trash, or a video or audio file's copy or the MediaInfo kept when it was replaced.
$compareAfter = $newFileId;
if ($compareAfter < 1 && is_array($outputFiles)) {
    $firstOutput = reset($outputFiles);
    $compareAfter = is_array($firstOutput) && is_int($firstOutput['id'] ?? null) ? $firstOutput['id'] : 0;
}
$originalCopyKept = $originalTrashedPath !== '' && is_file(WindowsLongPath::forPhp($originalTrashedPath));
$compareReadable = CueListLoader::canRead($originalExt)
    ? $originalCopyKept
    : MediaInfoVersionReader::reads($originalExt) && ($originalCopyKept || (int) ($row['original_has_snapshot'] ?? 0) === 1);
$compareUrl = $origFileId > 0 && $compareAfter > 0 && $compareAfter !== $origFileId && $compareReadable
    ? '/partials/files/' . $origFileId . '/compare/' . $compareAfter
    : '';
$compareTitle = 'Compare before and after';
// A subtitle file that waits in Staged Files compares with the output that waits to be written in
// its place, the diff the Changes panel of Staged Files shows.
foreach ($compareUrl === '' ? $stagedOutputs : [] as $stagedOutput) {
    if ($stagedOutput['role'] === StagedFileRole::InPlace->value && CueListLoader::canRead($stagedOutput['ext'])) {
        $compareUrl = '/partials/staged/' . $stagedOutputId . '/compare';
        break;
    }
}
// A dry run that writes NFO files compares the file as it is with the one it would write.
if ($compareUrl === '' && $report?->code === FileReport::CODE_NFO_COMPARE && $filePath !== '') {
    $compareUrl = '/partials/tasks/' . $jobId . '/nfo-compare?path=' . rawurlencode($filePath);
    $compareTitle = 'Compare the NFO file';
}
$compareAttributes = $compareUrl === '' ? '' : ' hx-get="' . ViewEscape::escape($compareUrl) . '" hx-target="#task-monitor-stack-anchor" hx-swap="innerHTML"';

// The row's own live file and nothing else is a plain preview button, not a one-line menu. A
// file that changed after the run keeps the menu, because its line says so where a person reads it.
$singleLiveFile = $ownLiveFile && count($runFiles) === 1 && $writtenFiles === [] && $subtitleOutputControls === [] && !$restoreCandidate;
// A file that went to the trash with a video, such as an NFO file, has its copy there, which the
// video's Restore Original brings back with the video.
$trashedWithVideo = $report?->trashedWithVideo();
$noPreviewTitle = $originalIsDeleted
    ? ($trashedWithVideo !== null
        ? 'This file went to the trash with ' . $trashedWithVideo . ', and Restore Original on the video\'s row brings both back.'
        : 'The file this row is about is gone, and no copy of it was kept')
    : 'No preview available for a ' . ($originalExt !== '' ? '.' . $originalExt : 'file of this type');
$menuId = 'tmr-files-' . ($fileHistId > 0 ? $fileHistId : substr($rowId, 8));

$resolvedAt = (string) ($row['resolved_at'] ?? '');
$rowFoundChoice = ($foundChoice ?? null) instanceof FoundFilesChoice && !(bool) ($inUnit ?? false)
    && Cast::toInt($row['state'] ?? -1) === JobFileState::Changed->value && Cast::toInt($row['seq'] ?? 0) > 0
    ? $foundChoice : null;

// Each path opens the copy rows of a list row's menu, by a right-click or by the menu key once
// it has the focus, under the name of the file it leads to.
$pathMenu = static fn(string $path): string => RowMenu::row('task-path', basename(PathNormalizer::toUnix($path)))
    . RowMenu::paths([['path' => $path, 'folder' => false]]);
?>
<div class="task-monitor-row tmr-row <?= ViewEscape::escape($groupClass) ?>" role="listitem"
     id="<?= ViewEscape::escape($rowId) ?>"
     data-media-file-id="<?= $origFileId > 0 ? $origFileId : '' ?>"
     data-file-path="<?= ViewEscape::path(strtolower(PathNormalizer::toUnix($filePath))) ?>">
    <span class="tmr-time"><?= $resolvedAt !== '' && $rowDateFormatter !== null ? $rowDateFormatter->eventHtml($resolvedAt) : '' ?></span>
    <?php if ($rowFoundChoice !== null): ?>
        <span class="tmr-status-icon"><?= $rowFoundChoice->fileBoxHtml(Cast::toInt($row['seq'] ?? 0), $filename !== '' ? $filename : basename(PathNormalizer::toUnix($filePath))) ?></span>
    <?php else: ?>
        <span class="tmr-status-icon" aria-hidden="true"><i class="<?= ViewEscape::escape($statusIcon) ?>"></i></span>
    <?php endif; ?>
    <div class="tmr-main">
        <div class="tmr-name<?= $wholeName ? ' tmr-name--whole' : '' ?>"<?= ValueTitle::attribute($nameTitle) ?>>
            <span class="tmr-name-head"><?= $nameHeadHtml ?></span><?php if ($nameParts['tail'] !== []): ?><span class="tmr-name-tail"><?= $nameTailHtml ?></span><?php endif; ?>
        </div>
        <div class="tmr-paths">
            <?php if ($subjectFolder !== ''): ?>
                <div class="tmr-path-line">
                    <span class="tmr-path-label">Folder</span>
                    <span class="tmr-path-text" tabindex="0"<?= RowMenu::row('task-path', $rowSubject) . RowMenu::paths([['path' => $subjectFolder, 'folder' => true]]) ?>><?= ViewEscape::shownPath($subjectFolder) ?></span>
                </div>
            <?php elseif ($filePath !== ''): ?>
                <div class="tmr-path-line">
                    <?php if ($newFilePath !== '' && $newFilePath !== $filePath): ?><span class="tmr-path-label">Before</span><?php endif; ?>
                    <span class="tmr-path-text" tabindex="0"<?= $pathMenu($filePath) ?>><?= $stagedCopyLabel !== '' ? OptionName::marked($stagedCopyLabel) : ViewEscape::shownPath($filePath) ?></span>
                </div>
            <?php endif; ?>
            <?php if ($newFilePath !== '' && $newFilePath !== $filePath): ?>
                <div class="tmr-path-line">
                    <span class="tmr-path-label">After</span>
                    <span class="tmr-path-text" tabindex="0"<?= $pathMenu($newFilePath) ?>><?= ViewEscape::shownPath($newFilePath) ?></span>
                </div>
            <?php endif; ?>
        </div>
        <div class="tmr-result tmr-result--<?= ViewEscape::escape($rowStatus->value) ?>"<?= $fileUseCheck !== '' ? ' data-tooltip="' . ViewEscape::escape($fileUseCheck) . '"' : '' ?>><?= OptionName::marked($resultLine) ?></div>
        <?php if ($rowStatus === TaskMonitorRowStatus::Restored): ?>
            <div class="tmr-mark tmr-mark--restored" data-restored-mark><i class="<?= Icon::Undo->classes() ?>" aria-hidden="true"></i> Original restored</div>
        <?php endif; ?>
        <?php if ($retriedInJobId > 0 && in_array($rowStatus, [TaskMonitorRowStatus::Deferred, TaskMonitorRowStatus::Blocked, TaskMonitorRowStatus::Failed], true)): ?>
            <div class="tmr-mark tmr-mark--retried">
                <i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Retried in task #<?= $retriedInJobId ?>
                <button class="btn btn--xs btn--ghost" type="button" data-action="task-monitor.open-task" data-job-id="<?= $retriedInJobId ?>">Open Task #<?= $retriedInJobId ?></button>
            </div>
        <?php endif; ?>
        <?php if ($reportDetails !== []): ?>
            <div class="tmr-details<?= $wholeName ? ' tmr-details--shown' : '' ?>">
                <?php foreach ($reportDetails as $detail): ?>
                    <?php if ($detail->kind === FileReportDetail::TAGS): ?>
                        <?php // The label and the chips are two cells of the details' grid, so the
                              // labels of a file's rows share one column and every row's chips
                              // start under one another, a row without a label included.?>
                        <div class="tmr-detail-tags">
                            <span class="tmr-detail-label"><?= ViewEscape::escape($detail->label) ?></span>
                            <span class="tmr-detail-items">
                                <?php foreach ($detail->items as $item): ?>
                                    <?= Badge::html($item['text'], BadgeTone::forReportTag($detail->tone), wrap: true, attributes: $item['title'] !== '' ? ['data-tooltip' => $item['title']] : []) ?>
                                <?php endforeach; ?>
                            </span>
                        </div>
                    <?php elseif ($detail->kind === FileReportDetail::OUTPUT): ?>
                        <pre class="tmr-detail-output"><?= ViewEscape::escape($detail->text) ?></pre>
                    <?php else: ?>
                        <p class="tmr-detail-text"><?= OptionName::marked($detail->text) ?></p>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <div class="tmr-actions">
        <?php if ($singleLiveFile): ?>
            <?php
            /** @var non-falsy-string $singlePreviewAttributesHtml Escaped preview control attributes. */
            $singlePreviewAttributesHtml = $previewAttributes($runFiles[0]['preview']['action'], $runFiles[0]['preview']['data'], $runFiles[0]['preview']['title']);
            ?>
            <button class="btn btn--ghost btn--icon btn--quiet tmr-preview-btn" type="button"<?= $singlePreviewAttributesHtml ?>>
                <i class="<?= ViewEscape::escape($runFiles[0]['preview']['icon']) ?>" aria-hidden="true"></i>
            </button>
        <?php elseif ($runFiles === [] && count($writtenFiles) === 1 && $subtitleOutputControls === [] && !$restoreCandidate): ?>
            <?php $writtenTitle = 'View the written file: ' . $writtenFiles[0]['name']; ?>
            <button class="btn btn--ghost btn--icon btn--quiet tmr-preview-btn" type="button"
                    data-tooltip="<?= ViewEscape::escape($writtenTitle) ?>" aria-label="<?= ViewEscape::escape($writtenTitle) ?>"
                    hx-get="<?= ViewEscape::escape($writtenFiles[0]['url']) ?>" hx-target="#task-monitor-stack-anchor" hx-swap="innerHTML">
                <i class="<?= Icon::previewControl(false)->classes() ?>" aria-hidden="true"></i>
            </button>
        <?php elseif ($runFiles === [] && $writtenFiles === [] && $subtitleOutputControls === [] && !$restoreCandidate): ?>
            <button class="btn btn--ghost btn--icon btn--quiet tmr-preview-btn" type="button" aria-disabled="true" data-tooltip="<?= ViewEscape::escape($noPreviewTitle) ?>" aria-label="<?= ViewEscape::escape($noPreviewTitle) ?>">
                <i class="<?= Icon::PreviewUnavailable->classes() ?>" aria-hidden="true"></i>
            </button>
        <?php else: ?>
            <div class="tmr-files">
                <button class="btn btn--sm btn--quiet tmr-files-btn"
                        type="button"
                        aria-haspopup="true"
                        aria-expanded="false"
                        aria-controls="<?= ViewEscape::escape($menuId) ?>"
                        data-action="task-monitor.toggle-files">
                    <i class="<?= Icon::RunFiles->classes() ?>" aria-hidden="true"></i>
                    Files
                    <span class="tmr-files-count"><?= ViewEscape::escape(CountFormatter::format(count($runFiles) + count($writtenFiles))) ?></span>
                    <i class="fa-solid fa-chevron-down tmr-files-chevron" aria-hidden="true"></i>
                </button>
                <div class="popover popover--flush popover--end tmr-files-panel" id="<?= ViewEscape::escape($menuId) ?>" role="menu" hidden>
                    <div class="tmr-files-head">
                        <span>Files from this run</span>
                        <?php if ($restoreCandidate && $canRestore): ?>
                            <button class="btn btn--sm tmr-restore-btn" type="button"
                                    data-tooltip="<?= ViewEscape::escape($restoreTitle) ?>"
                                    hx-post="/ui/files/<?= $origFileId ?>/restore"
                                    hx-swap="none"
                                    hx-confirm="Restore the original <?= ViewEscape::escape($displayPath) ?>?"
                                    data-confirm-title="Restore Original File"
                                    data-confirm-variant="warning"
                                    data-confirm-ok="Restore"
                                    data-confirm-detail="<?= ViewEscape::escape($restoreDetail) ?>"
                                    data-hx-after-request="task-monitor.restored"
                                    data-file-id="<?= $origFileId ?>">
                                <i class="fa-solid fa-arrow-rotate-left" aria-hidden="true"></i> Restore Original
                            </button>
                        <?php elseif ($noCopyKept): ?>
                            <span>No copy was kept</span>
                        <?php elseif ($restoreCandidate): ?>
                            <?php // Rendered inert rather than omitted: "this cannot be undone, and here
                                  // is why" is the useful answer. aria-disabled rather than `disabled`,
                                  // because Chrome drops the tooltip of a disabled control.?>
                            <button class="btn btn--sm tmr-restore-btn" type="button" aria-disabled="true"
                                    data-tooltip="<?= ViewEscape::escape($restoreTitle) ?>">
                                <i class="fa-solid fa-arrow-rotate-left" aria-hidden="true"></i> Restore Original
                            </button>
                        <?php endif; ?>
                    </div>
                    <?php foreach ($runFiles as $entry): ?>
                        <?php
                        /** @var non-falsy-string $entryPreviewAttributesHtml Escaped preview control attributes. */
                        $entryPreviewAttributesHtml = $previewAttributes($entry['preview']['action'], $entry['preview']['data'], $entry['preview']['title']);
                        ?>
                        <button class="menu-item<?= $entry['isNew'] ? ' tmr-files-item--new' : '' ?>" type="button" role="menuitem"<?= $entryPreviewAttributesHtml ?>>
                            <i class="<?= ViewEscape::escape($entry['icon']) ?> tmr-files-icon" aria-hidden="true"></i>
                            <span class="menu-item-label tmr-files-role"><?= ViewEscape::escape($entry['role']) ?> <span class="tmr-files-state"><?= ViewEscape::escape($entry['state']) ?></span></span>
                            <span class="tmr-files-preview"><i class="<?= ViewEscape::escape($entry['preview']['icon']) ?>" aria-hidden="true"></i></span>
                        </button>
                    <?php endforeach; ?>
                    <?php foreach ($writtenFiles as $written): ?>
                        <?php $writtenTitle = 'View the written file: ' . $written['name']; ?>
                        <button class="menu-item tmr-files-item--new" type="button" role="menuitem"
                                data-tooltip="<?= ViewEscape::escape($writtenTitle) ?>" aria-label="<?= ViewEscape::escape($writtenTitle) ?>"
                                hx-get="<?= ViewEscape::escape($written['url']) ?>" hx-target="#task-monitor-stack-anchor" hx-swap="innerHTML">
                            <?= Icon::WrittenFile->html('tmr-files-icon') ?>
                            <span class="menu-item-label tmr-files-role">Written <span class="tmr-files-state"><?= ViewEscape::name($written['name']) ?></span></span>
                            <span class="tmr-files-preview"><i class="<?= Icon::previewControl(false)->classes() ?>" aria-hidden="true"></i></span>
                        </button>
                    <?php endforeach; ?>
                    <?php foreach ($subtitleOutputControls as $control): ?>
                        <div class="menu-sep" role="separator"></div>
                        <?php $viewTitle = 'View the subtitle track the run wrote: ' . $control['name']; ?>
                        <button class="menu-item tmr-files-item--new" type="button" role="menuitem"
                                data-tooltip="<?= ViewEscape::escape($viewTitle) ?>" aria-label="<?= ViewEscape::escape($viewTitle) ?>"
                                data-action="preview.open-subtitle-track" data-url="<?= ViewEscape::escape($control['viewUrl']) ?>" data-format="<?= ViewEscape::escape($control['format']) ?>" data-label="<?= ViewEscape::escape($control['name']) ?>">
                            <i class="<?= Icon::previewControl(false)->classes() ?> tmr-files-icon" aria-hidden="true"></i>
                            <span class="menu-item-label tmr-files-role">View <span class="tmr-files-state"><?= ViewEscape::name($control['name']) ?></span></span>
                        </button>
                        <?php if ($control['compareUrl'] !== ''): ?>
                            <button class="menu-item" type="button" role="menuitem"
                                    hx-get="<?= ViewEscape::escape($control['compareUrl']) ?>" hx-target="#task-monitor-stack-anchor" hx-swap="innerHTML">
                                <?= Icon::CompareVersions->html('tmr-files-icon') ?>
                                <span class="menu-item-label">Compare with Original Track</span>
                            </button>
                        <?php endif; ?>
                        <?php // A track of a copy that waits in Staged Files opens at the Edit step on the track itself.?>
                        <?php $editTarget = $control['editStagedId'] > 0
                            ? 'data-staged-id="' . (int) $control['editStagedId'] . '" data-track="' . (int) $control['editTrack'] . '"'
                            : 'data-file-id="' . (int) $control['editFileId'] . '"'; ?>
                        <button class="menu-item" type="button" role="menuitem"
                                data-action="subtitle-output.edit" <?= $editTarget ?>>
                            <?= Icon::EditSubtitles->html('tmr-files-icon') ?>
                            <span class="menu-item-label tmr-files-role">Edit <span class="tmr-files-state">in Edit Subtitles</span></span>
                        </button>
                    <?php endforeach; ?>
                    <?php if ($compareUrl !== ''): ?>
                        <div class="menu-sep" role="separator"></div>
                        <button class="menu-item" type="button" role="menuitem"<?= $compareAttributes ?>>
                            <?= Icon::CompareVersions->html('tmr-files-icon') ?>
                            <span class="menu-item-label"><?= $compareTitle === 'Compare before and after' ? 'Compare Before and After' : 'Compare NFO File' ?></span>
                        </button>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
        <?php // A file of a season or title is retried with its whole unit, from the unit's row. A blocked file is retried as a blocked one.?>
        <?php if (in_array($rowStatus, [TaskMonitorRowStatus::Failed, TaskMonitorRowStatus::Blocked], true) && $origFileId > 0 && $retriedInJobId === 0 && !(bool) ($inUnit ?? false)): ?>
            <button class="btn btn--sm btn--quiet tmr-retry-btn" type="button"
                    data-tooltip="Run the task again on this file"
                    hx-post="/ui/tasks/<?= $jobId ?>/retry"
                    hx-vals="<?= ViewEscape::jsonAttribute(($rowStatus === TaskMonitorRowStatus::Blocked ? ['blocked' => '1'] : []) + ['media_file_ids' => (string) $origFileId]) ?>"
                    hx-swap="none"
                    data-hx-after-request="task-monitor.retried">
                <i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Retry
            </button>
        <?php endif; ?>
        <?php // A later run that passed over a rejected file offers Allow Again, and so does the run that staged it while the skip stands.?>
        <?php $skipLater = $status === 'skipped' && $report?->code === FileReport::CODE_REJECTED; ?>
        <?php $skipStands = $effect === 'rejected' && Cast::toInt($row['skip_stands'] ?? 0) === 1; ?>
        <?php if ($rowStatus === TaskMonitorRowStatus::Rejected && ($skipLater || $skipStands) && $origFileId > 0): ?>
            <button class="btn btn--sm btn--quiet tmr-allow-again-btn" type="button"
                    data-tooltip="Let this task process the file again on its next run"
                    hx-post="/ui/tasks/<?= $jobId ?>/allow-again"
                    hx-vals="<?= ViewEscape::jsonAttribute(['media_file_id' => (string) $origFileId]) ?>"
                    hx-swap="none"
                    data-hx-after-request="task-monitor.allowed-again">
                <i class="<?= Icon::Undo->classes() ?>" aria-hidden="true"></i> Allow Again
            </button>
        <?php endif; ?>
        <?php // A skip that left a timeline, such as a split that found no break for a cut, opens it to set the cuts by hand.?>
        <?php $skipTimeline = $status === 'skipped' && $origFileId > 0 && $report !== null && ($report->adjustment['kind'] ?? null) === 'timeline' ? Cast::toString($report->adjustment['label'] ?? '') : ''; ?>
        <?php if ($skipTimeline !== ''): ?>
            <button class="btn btn--sm btn--quiet" type="button" data-action="timeline.open-skipped" data-job-id="<?= $jobId ?>" data-file-id="<?= $origFileId ?>"
                    data-tooltip="Set the cuts on a timeline of the file, and split it there">
                <i class="<?= Icon::StagedAdjust->classes() ?>" aria-hidden="true"></i> <?= ViewEscape::escape($skipTimeline) ?>
            </button>
        <?php endif; ?>
        <?php if ($compareUrl !== ''): ?>
            <button class="btn btn--ghost btn--icon btn--quiet" type="button"
                    data-tooltip="<?= ViewEscape::escape($compareTitle) ?>"
                    aria-label="<?= ViewEscape::escape($compareTitle) ?>"<?= $compareAttributes ?>>
                <?= Icon::CompareVersions->html() ?>
            </button>
        <?php endif; ?>
        <?php if ($hasLog && $origFileId > 0): ?>
            <button class="btn btn--ghost btn--icon btn--quiet" type="button"
                    data-tooltip="View this file's task log"
                    aria-label="View log"
                    <?= TaskLogLink::attributes($jobId, $origFileId, $fileHistId, stacked: true) ?>>
                <?= Icon::ViewLog->html(); ?>
            </button>
        <?php endif; ?>
    </div>
</div>
