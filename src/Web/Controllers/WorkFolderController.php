<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Libraries\WorkFolderSummaryRepository;
use App\Library\Services\WorkFolderService;
use App\Tasks\System\PurgeScannedDataLauncher;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Templating\ViewRenderer;

/**
 * The browser's side of work folders: the Work Folders section of the Libraries settings
 * page and its Remove, which queues the purge of the work folder's rows, and the check the task picker makes on a folder outside every
 * library before it launches there.
 *
 * Nothing is memoized, because under FrankenPHP worker mode a work folder a launch created
 * since boot has to be listed by the next request. See docs/LIBRARY_ACCESS.md "Tasks outside
 * libraries".
 */
final class WorkFolderController
{
    public function __construct(
        private readonly WorkFolderService           $workFolderService,
        private readonly WorkFolderSummaryRepository $workFolderSummaryRepository,
        private readonly Config                      $config,
        private readonly ViewRenderer                $viewRenderer,
        private readonly ResultHandler               $resultHandler,
        private readonly LoggerInterface             $logger,
        private readonly PurgeScannedDataLauncher    $purgeLauncher,
    ) {}

    /**
     * The Work Folders section, for the Libraries settings page to include and for Remove to
     * read again once its purge ends. A failed read renders the section with its sentence rather than no list.
     */
    public function sectionHtml(string $error = ''): string
    {
        $summaries = [];
        $listResult = $this->workFolderSummaryRepository->listSummaries()->log($this->resultHandler, __METHOD__);
        if ($listResult->isSuccess()) {
            $summaries = $listResult->getValue();
        } elseif ($error === '') {
            $error = 'The work folders could not be read. ' . ReaderMessage::of($listResult);
        }

        return $this->viewRenderer->render('partials/settings/libraries/work-folders.php', [
            'work_folders'          => $summaries,
            'tasks_outside_allowed' => $this->config->fileSettingBool('tasks_outside_libraries'),
            'work_folder_error'     => $error,
        ]);
    }

    /**
     * POST /settings/libraries/work-folders/remove
     *
     * Queues Purge Scanned Data for the work folder whose config key is `id`, which removes
     * the work folder once its rows are gone, and answers the job's ID, which the dialog
     * follows. The files on disk stay.
     */
    public function remove(Request $request): Response
    {
        $id = trim(Cast::toString($request->getInputParam('id', '')));
        if ($id === '') {
            $this->logger->notice('remove: no work folder ID was posted', LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => 'Choose a work folder to remove.'], 400);
        }

        $path = $this->workFolderService->removalPath($id)->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($path->isFailure()) {
            $this->logger->notice('remove: the work folder ' . LogText::name($id) . ' cannot be removed: ' . $path->getMessage(), LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => 'The work folder was not removed. ' . ReaderMessage::of($path)], 400);
        }
        $launched = $this->purgeLauncher->workFolder($path->getValue(), $id);
        if ($launched->isFailureOrNoOp()) {
            $this->logger->warning(NameMark::fromStars('remove: *Purge Scanned Data* was not queued: ') . $launched->getMessage(), LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => 'The work folder was not removed. ' . ReaderMessage::of($launched)], 500);
        }

        return Response::json(['ok' => true, 'message' => NameMark::fromStars('*Purge Scanned Data* queued.'), 'data' => ['job_id' => $launched->getValue()]]);
    }

    /**
     * GET /ui/work-folders/check?path=<folder>
     *
     * What a launch on the folder would run in, in one sentence, before anything is written.
     * `ok` is false when the launch would be refused, and the sentence is the refusal.
     * `allowed` is the "Tasks Outside Libraries" setting, which the task picker asks for with
     * no path when its folder step opens.
     */
    public function check(Request $request): Response
    {
        $allowed = $this->config->fileSettingBool('tasks_outside_libraries');
        $path = trim($request->getStringQuery('path'));
        if ($path === '') {
            return Response::json(['ok' => false, 'allowed' => $allowed, 'status' => 'empty', 'message' => '']);
        }

        if (!$allowed) {
            return Response::json([
                'ok'      => false,
                'allowed' => false,
                'status'  => 'refused',
                'message' => NameMark::fromStars('*Tasks Outside Libraries* is *Refused* in ') . NameMark::of(SettingsPath::General->value) . '.',
            ]);
        }

        $previewResult = $this->workFolderService->preview($path);
        if ($previewResult->isFailure()) {
            $this->logger->debug('check: ' . LogText::path($path) . ' refused: ' . $previewResult->getMessage(), LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'allowed' => true, 'status' => 'refused', 'message' => ReaderMessage::of($previewResult)]);
        }

        $preview = $previewResult->getValue();
        $message = match ($preview['status']) {
            'library'     => 'Runs in the library "' . $preview['name'] . '".',
            'work_folder' => 'Runs in the work folder "' . $preview['name'] . '".',
            default       => 'Creates the work folder "' . $preview['name'] . '" at ' . PathNormalizer::forDisplay($preview['path']) . '.',
        };

        return Response::json(['ok' => true, 'allowed' => true, 'status' => $preview['status'], 'message' => $message]);
    }
}
