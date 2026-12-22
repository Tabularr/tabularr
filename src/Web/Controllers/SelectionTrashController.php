<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\SettingsRegistry;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashLocations;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\DeleteTitle;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalArt;
use App\Web\Security\CsrfService;
use App\Web\Services\FileTrashLauncher;
use App\Web\Services\NewSubtitleTrashWarning;
use App\Web\Services\SelectionCeiling;
use App\Web\Services\SelectionRequest;
use App\Web\Services\SelectionTrashDialog;
use App\Web\Services\TitleModalArt;
use App\Web\Templating\ViewRenderer;

/**
 * The Delete dialog for a media selection, in Files, Folders or Titles mode.
 *
 * Files launches Move to Trash on the checked files the table shows, and Folders on every file
 * of the folders, the ones the filters hide included. Titles launches
 * {@see DeleteTitle}, and its removal from the media manager needs Confirm Removal checked.
 * Every post resolves the selection again and refuses one that changed since the preview.
 *
 * @phpstan-import-type Description from SelectionTrashDialog
 */
final class SelectionTrashController
{
    /** The boxes of the dialog that a post sends and Edit Options opens it with. */
    private const array CHOICES = ['ask_connections_to_rescan', 'unmonitor_in_media_manager', 'remove_from_media_manager', 'add_list_exclusion', 'confirm_removal', 'dry_run'];

    public function __construct(
        private readonly SelectionTrashDialog $trashDialog,
        private readonly AppSettingsRepository $settings,
        private readonly FileTrashLauncher $fileTrashLauncher,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly CsrfService $csrfService,
        private readonly ViewRenderer $viewRenderer,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly TrashLocations $locations,
        private readonly TitleModalArt $titleArt,
        private readonly NewSubtitleTrashWarning $newSubtitles,
    ) {}

    /** GET /partials/ctx-dialog/trash?files[]=N&folders[]=P&titles[]=T&mode=files, plus the table's filters. */
    public function dialog(Request $request): Response
    {
        $selection = SelectionRequest::input($request, $this->settings);
        if ($selection['files'] === [] && $selection['folders'] === [] && $selection['titles'] === []) {
            $this->logger->notice(NameMark::fromStars('The *Delete* dialog was opened with nothing selected.'), LogCategory::forClass(self::class));
            return Response::html(InlineStatus::error('Select files, folders, or a title to delete.'));
        }
        // The dialog describes every selected file, so a larger selection is refused before any read.
        $tooMany = (new SelectionCeiling('Delete', SettingsRegistry::SELECTION_PATHS_MAX, 'select their folders, which go to the trash whole'))
            ->refusal(count($selection['files']));
        if ($tooMany !== '') {
            return Response::html(InlineStatus::error($tooMany));
        }

        $titleLocked = $request->getBoolQuery('title_locked');
        $mode = $titleLocked ? 'titles' : (self::filesLocked($request) ? 'files' : $request->getStringQuery('mode'));
        $description = $this->describe($request, $selection, $mode, true);
        if ($description->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($description)));
        }

        // Edit Options on a dry run opens the dialog on the run's choices, and its Dry Run button starts the next one.
        return $this->render($request, $selection, $description->getValue(), '', $request->getBoolQuery('edit') ? self::editedChoices($request) : [], $titleLocked);
    }

    /**
     * The choices Edit Options opens the dialog with, which the dry run made, each read from the
     * query, with Confirm Removal off, so a removal asks to be confirmed again. The dialog keeps no
     * Dry Run state, because its Dry Run button posts `dry_run` itself.
     *
     * @return array<string, bool>
     */
    private static function editedChoices(Request $request): array
    {
        $choices = [];
        foreach (self::CHOICES as $name) {
            $choices[$name] = $request->getBoolQuery($name);
        }

        return ['confirm_removal' => false] + $choices;
    }

    /** POST /partials/ctx-dialog/trash */
    public function submit(Request $request): Response
    {
        $selection = SelectionRequest::input($request, $this->settings);
        $titleLocked = $request->getBoolInput('title_locked', false);
        $mode = match (true) {
            $titleLocked => 'titles',
            self::filesLocked($request) => 'files',
            default => SelectionTrashDialog::normalizeMode($request->getStringInput('operation_mode')),
        };
        $choices = self::choices($request);
        if ($mode === '' || ($selection['files'] === [] && $selection['folders'] === [] && $selection['titles'] === [])) {
            $this->logger->notice(sprintf(NameMark::fromStars('The *Delete* dialog posted mode "%s" with %s.'), $mode, self::selectionText($selection)), LogCategory::forClass(self::class));
            return Response::html(InlineStatus::error('Select files, folders, or a title to delete.'));
        }
        if ($this->includesTrashDirectory($selection['folders'])) {
            $this->logger->notice(NameMark::fromStars('The *Delete* dialog refused the trash folder.'), LogCategory::forClass(self::class));
            return Response::html(InlineStatus::error('The trash folder cannot go to the trash.'));
        }

        $described = $this->describe($request, $selection, $mode, false);
        if ($described->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($described)));
        }
        $description = $described->getValue();
        $refusal = $this->refusal($request, $description, $mode, $choices);
        if ($refusal !== '') {
            $this->logger->notice(NameMark::fromStars('The *Delete* dialog refused a post: ') . $refusal, LogCategory::forClass(self::class));
            $description['mode'] = $mode;
            // The re-render shows the selection as it is now, which may hold other titles, so
            // a removal waits for a Confirm Removal given to that list.
            $choices['confirm_removal'] = false;
            return $this->render($request, $selection, $description, $refusal, $choices, $titleLocked);
        }

        return $mode === 'titles'
            ? $this->deleteTitles($request, $selection, $description, $choices)
            : $this->trash($request, $selection, $description, $mode, $choices);
    }

    /**
     * Launches Move to Trash on the files the table shows in Files mode, or on every file of the
     * folders in Folders mode.
     *
     * @param array{files: list<int>, folders: list<string>, titles: list<int>} $selection
     * @param Description $description
     * @param 'files'|'folders' $mode
     * @param array<string, bool> $choices
     */
    private function trash(Request $request, array $selection, array $description, string $mode, array $choices): Response
    {
        $resolution = $mode === 'files' ? $description['files']['resolution'] : $description['folders']['resolution'];
        $ids = $resolution === null ? [] : $resolution[self::part($mode)]['ids'];
        if ($ids === []) {
            return $this->success($mode, $selection, [], [], 0, 0);
        }

        $launch = $this->fileTrashLauncher->launch(
            $ids,
            $choices['ask_connections_to_rescan'],
            $choices['unmonitor_in_media_manager'],
            'manual',
            $choices['dry_run'],
        );
        if ($launch->isFailureOrNoOp()) {
            $description['mode'] = $mode;
            return $this->render($request, $selection, $description, ReaderMessage::of($launch), $choices);
        }

        $this->logger->info(sprintf(NameMark::fromStars('The *Delete* dialog queued %s%s for the trash in %s mode.'), $choices['dry_run'] ? 'a dry run of ' : '', CountFormatter::withNoun(count($ids), 'file', 'files'), $mode), LogCategory::forClass(self::class));
        if ($choices['dry_run']) {
            return $this->dryRunStarted($mode, self::jobId($launch->getValue()));
        }
        // A folder leaves the table when the run empties it, which Files does only to a folder the
        // table shows whole.
        $folders = match (true) {
            $mode === 'folders' => $description['folders']['folders'],
            $description['files']['resolution']['hidden']['count'] === 0 => $selection['folders'],
            default => [],
        };
        $fileIds = $mode === 'files' ? $ids : $selection['files'];

        return $this->success($mode, $selection, $fileIds, $folders, count($ids), self::jobId($launch->getValue()));
    }

    /**
     * Launches Delete Title for every live file of the selection's titles.
     *
     * @param array{files: list<int>, folders: list<string>, titles: list<int>} $selection
     * @param Description $description
     * @param array<string, bool> $choices
     */
    private function deleteTitles(Request $request, array $selection, array $description, array $choices): Response
    {
        $titles = $description['titles'];
        $remove = $choices['remove_from_media_manager'] && $titles['removal']['enabled'];
        $launch = $this->taskHandler->launch([
            'task_key' => $this->taskRegistry->keyFor(DeleteTitle::class),
            // The titles' files rather than their folders, so nothing untracked under a folder moves.
            'media_file_ids' => $titles['fileIds'],
            'options' => [
                'remove_from_media_manager' => $remove,
                'add_list_exclusion' => $remove && $choices['add_list_exclusion'],
                'ask_connections_to_rescan' => $choices['ask_connections_to_rescan'],
                'dry_run' => $choices['dry_run'],
            ],
            'trigger_source' => 'manual',
        ])->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($launch->isFailureOrNoOp()) {
            $description['mode'] = 'titles';
            return $this->render($request, $selection, $description, ReaderMessage::of($launch), $choices, $request->getBoolInput('title_locked', false));
        }

        $this->logger->info(sprintf(
            NameMark::fromStars('The *Delete* dialog queued %s%s with %s%s.'),
            $choices['dry_run'] ? 'a dry run of ' : '',
            CountFormatter::withNoun(count($titles['titles']), 'title', 'titles'),
            CountFormatter::withNoun(count($titles['fileIds']), 'file', 'files'),
            $remove ? ', removing them from ' . LogText::name($titles['removal']['label']) : '',
        ), LogCategory::forClass(self::class));
        if ($choices['dry_run']) {
            return $this->dryRunStarted('titles', self::jobId($launch->getValue()));
        }

        return $this->success('titles', $selection, $selection['files'], array_column($titles['titles'], 'path'), count($titles['fileIds']), self::jobId($launch->getValue()), count($titles['titles']));
    }

    /**
     * Why a post cannot run as sent, or empty.
     *
     * @param Description $description
     * @param 'files'|'folders'|'titles' $mode
     * @param array<string, bool> $choices
     */
    private function refusal(Request $request, array $description, string $mode, array $choices): string
    {
        if ($description[$mode]['reason'] !== '') {
            return $description[$mode]['reason'];
        }
        if ($mode === 'titles') {
            if (!hash_equals($description['titles']['hash'], $request->getStringInput('titles_hash'))) {
                return 'The titles changed after this dialog opened. Close it and try again.';
            }
            $removing = $choices['remove_from_media_manager'] && $description['titles']['removal']['enabled'];
            if ($removing && !$choices['confirm_removal']) {
                return NameMark::fromStars('Check *Confirm Removal* to remove the titles from ') . self::product($description['titles']['removal']['label']) . '.';
            }
            return '';
        }

        if ($mode === 'folders' && $this->includesTrashDirectory($description['folders']['folders'])) {
            return 'The trash folder cannot go to the trash.';
        }
        $resolution = $mode === 'files' ? $description['files']['resolution'] : $description['folders']['resolution'];
        $hash = $request->getStringInput($mode . '_hash');
        if ($resolution === null || !hash_equals($resolution[self::part($mode)]['hash'], $hash)) {
            return 'The selection changed after this dialog opened. Close it and try again.';
        }

        return '';
    }

    /**
     * @param array{files: list<int>, folders: list<string>, titles: list<int>} $selection
     * @return Result<Description>
     */
    private function describe(Request $request, array $selection, string $mode, bool $includeUntracked): Result
    {
        return $this->trashDialog
            ->describe($request, $selection['files'], $selection['folders'], $selection['titles'], $mode, $includeUntracked)
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * Whether the dialog is locked to Files, which New Subtitles asks for with `files_locked`,
     * because Folders or Titles there would also trash the videos beside the subtitles. The
     * dialog then offers Files alone, and a post runs Files whatever mode it names.
     */
    private static function filesLocked(Request $request): bool
    {
        return $request->getBoolQuery('files_locked') || $request->getBoolInput('files_locked', false);
    }

    /**
     * @param array{files: list<int>, folders: list<string>, titles: list<int>} $selection
     * @param Description $description
     * @param array<string, bool> $choices What the user checked, kept through a re-render. Empty on first render.
     */
    private function render(Request $request, array $selection, array $description, string $errorMessage, array $choices, bool $titleLocked = false): Response
    {
        if ($titleLocked) {
            // Delete Title deletes the title or nothing, so a title with no file to delete shows
            // why in Titles rather than offering its files.
            $description['mode'] = 'titles';
        }
        $filesLocked = self::filesLocked($request);
        if ($filesLocked) {
            $description['mode'] = 'files';
        }
        $filters = $request->getQueryParams();
        unset($filters['files'], $filters['folders'], $filters['titles'], $filters['mode'], $filters['title_locked'], $filters['files_locked'], $filters['edit']);
        foreach (self::CHOICES as $name) {
            unset($filters[$name]);
        }
        $modeSwitch = SelectionTrashDialog::modeSwitch($description);
        if ($filesLocked) {
            $modeSwitch['options'] = array_values(array_filter($modeSwitch['options'], static fn(array $option): bool => $option['value'] === 'files'));
        }
        // A subtitle a subtitle manager downloaded stays wanted there, which the dialog warns about
        // for each file whose New Subtitles row offers Delete and Blacklist.
        $fromBazarr = $this->newSubtitles->managerDownloads($selection['files']);

        return Response::html($this->viewRenderer->render('partials/ctx-dialog-trash.php', [
            'selection' => $selection,
            'description' => $description,
            'art' => $this->art($description),
            'operationModeData' => ['locked' => $titleLocked, 'filesLocked' => $filesLocked] + $modeSwitch,
            'filterQuery' => http_build_query($filters),
            'choices' => $choices,
            'errorMessage' => $errorMessage,
            'csrfToken' => $this->csrfService->ensureSessionToken(),
            'bazarrFiles' => $fromBazarr,
        ]));
    }

    /**
     * The artwork header when every file the dialog covers belongs to one title, else null.
     *
     * @param array<string, mixed> $description
     */
    private function art(array $description): ?ModalArt
    {
        $titles = (array) ($description['titles'] ?? []);
        $rows = array_values((array) ($titles['titles'] ?? []));
        if (count($rows) !== 1 || Cast::toInt($titles['outside'] ?? 0) !== 0) {
            return null;
        }
        $row = (array) $rows[0];

        return $this->titleArt->forTitle(Cast::toInt($row['id'] ?? 0), Cast::toString($row['name'] ?? ''));
    }

    /**
     * Fires `ctx:selectionTrashed`, which drops the selection and marks the rows as leaving.
     * `fileIds` and `folderPaths` are the rows that leave, and `selectedFolders` the checked
     * folders the selection drops, which stay on the table when the filters hide files of them.
     * The three lists go in the body, so the header stays one size for any selection.
     *
     * @param array{files: list<int>, folders: list<string>, titles: list<int>} $selection
     * @param list<int> $fileIds
     * @param list<string> $folderPaths
     */
    private function success(string $mode, array $selection, array $fileIds, array $folderPaths, int $fileCount, int $jobId, int $titleCount = 0): Response
    {
        return JsonResponseHeader::withRowsInBody('ctx:selectionTrashed', [
            'mode' => $mode,
            'fileCount' => $fileCount,
            'titleCount' => $titleCount,
            'jobId' => $jobId,
        ], [
            'fileIds' => $fileIds,
            'folderPaths' => array_values(array_filter($folderPaths, static fn(string $path): bool => $path !== '')),
            'selectedFolders' => $selection['folders'],
        ], $this->logger);
    }

    /**
     * Fires `ctx:selectionTrashed` for a dry run, which moves nothing, so no row leaves the table
     * and the selection stays, and the page opens the dry run's Task Monitor.
     */
    private function dryRunStarted(string $mode, int $jobId): Response
    {
        return JsonResponseHeader::withRowsInBody('ctx:selectionTrashed', [
            'mode' => $mode,
            'dryRun' => true,
            'jobId' => $jobId,
        ], ['fileIds' => [], 'folderPaths' => [], 'selectedFolders' => []], $this->logger);
    }

    /** @return array<string, bool> */
    private static function choices(Request $request): array
    {
        $choices = [];
        foreach (self::CHOICES as $name) {
            // An unchecked box posts nothing, so absence is a no rather than a default.
            $choices[$name] = $request->getBoolInput($name, false);
        }

        return $choices;
    }

    /**
     * The part of a resolution a mode acts on: the files the table shows for Files, and every
     * file for Folders.
     *
     * @return 'shown'|'all'
     */
    private static function part(string $mode): string
    {
        return $mode === 'files' ? 'shown' : 'all';
    }

    /** The job id in a task launch's answer, or 0. */
    private static function jobId(mixed $launched): int
    {
        return Cast::toInt(((array) $launched)['job_id'] ?? 0);
    }

    /** "Radarr" from "Remove from Radarr", or "the media manager" from the role label. */
    private static function product(string $removalLabel): string
    {
        $product = trim((string) preg_replace('/^Remove from\s+/', '', $removalLabel));

        return $product === '' || $product === 'Media Manager' ? 'the media manager' : $product;
    }

    /** @param array{files: list<int>, folders: list<string>, titles: list<int>} $selection */
    private static function selectionText(array $selection): string
    {
        return sprintf(
            '%s, %s, and %s',
            CountFormatter::withNoun(count($selection['files']), 'file', 'files'),
            CountFormatter::withNoun(count($selection['folders']), 'folder', 'folders'),
            CountFormatter::withNoun(count($selection['titles']), 'title', 'titles'),
        );
    }

    /** @param list<string> $folders */
    private function includesTrashDirectory(array $folders): bool
    {
        foreach ($folders as $folder) {
            if (TrashDirectoryNames::isInsideTrash($folder) || $this->locations->rootOf($folder) !== null) {
                return true;
            }
        }
        return false;
    }
}
