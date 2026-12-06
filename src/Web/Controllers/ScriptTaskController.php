<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\AppDataRoot;
use App\Core\AppVersion;
use App\Core\DataFolder\HandFilledFolder;
use App\Core\Lifecycle\ContainerRuntime;
use App\Core\Lifecycle\InstallShape;
use App\Core\Lifecycle\LifecycleSupervision;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Scripts\ScriptTask;
use App\Tasks\Scripts\ScriptTaskKeyCheck;
use App\Tasks\Scripts\ScriptTaskMasterSwitch;
use App\Tasks\Scripts\ScriptTaskProbeLauncher;
use App\Tasks\Scripts\ScriptTaskRepository;
use App\Tasks\Scripts\ScriptTaskState;
use App\Tasks\Scripts\ScriptTaskSwitch;
use App\Tools\Provisioning\HostPackageManager;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\ScriptTaskInstall;
use App\Web\Presenters\ScriptTaskRowPresenter;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;

/**
 * Settings → Script Tasks: the tasks folder's files, their switches, New Task Key and Check
 * Again.
 *
 * The page never loads a script. It reads `script_tasks` and fingerprints the folder's files,
 * and a file with no answer for its fingerprint starts the detached check, whose answers
 * arrive as `script_tasks.updated` events that make `app/settings-script-tasks` ask
 * {@see listPartial()} again. Every write is a CSRF-protected POST under `/ui/settings/`.
 *
 * While {@see ScriptTaskMasterSwitch} is off the page says so and gives this install's steps to turn
 * it on, reads no file and starts no check, and every write is refused.
 */
final class ScriptTaskController
{
    public function __construct(
        private readonly HandFilledFolder $folder,
        private readonly ScriptTaskRepository $repository,
        private readonly ScriptTaskSwitch $switch,
        private readonly ScriptTaskKeyCheck $keyCheck,
        private readonly ScriptTaskProbeLauncher $launcher,
        private readonly ViewRenderer $viewRenderer,
        private readonly CsrfService $csrfService,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly MercureSettings $mercureSettings,
        private readonly ScriptTaskMasterSwitch $masterSwitch,
        private readonly HostPackageManager $host,
    ) {}

    /** GET /settings/script-tasks renders the page, and starts a check of any file without an answer. */
    public function index(Request $request): Response
    {
        if ($this->masterSwitch->isOn()) {
            $data = $this->listData();
            if ($data['unanswered']) {
                $this->launcher->start()->log($this->resultHandler, __METHOD__);
            }
            $content = $this->viewRenderer->render('pages/settings/script-tasks.php', [
                ...$data,
                'folderPath'  => PathNormalizer::forDisplay($this->folder->path()),
                'isContainer' => $this->install()->isContainer(),
            ]);
        } else {
            $content = $this->viewRenderer->render('partials/settings/script-tasks/off.php', [
                'install'        => $this->install(),
                'configJsonPath' => PathNormalizer::forDisplay(AppDataRoot::configJsonPath()),
                'dataRoot'       => PathNormalizer::forDisplay(dirname(AppDataRoot::configJsonPath())),
                'canRestart'     => LifecycleSupervision::isSupervised(),
            ]);
        }

        return Response::html($this->viewRenderer->render('layout.php', [
            'pageTitle'   => 'Script Tasks',
            'activeNav'   => 'script-tasks',
            'contentHtml' => $content,
            'csrfToken'   => $this->csrfService->ensureSessionToken(),
            'mercureUrl'  => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem(), MercureTopics::scriptTasks()]),
        ]));
    }

    /** GET /settings/script-tasks/list renders the list section again. */
    public function listPartial(Request $request): Response
    {
        if (!$this->masterSwitch->isOn()) {
            return Response::html('');
        }

        return Response::html($this->viewRenderer->render('partials/settings/script-tasks/script-task-list.php', $this->listData()));
    }

    /**
     * POST /ui/settings/script-tasks/switch switches a file on or off. Switching on names the
     * fingerprint the user confirmed, so a file that changed since the page rendered stays off.
     */
    public function setSwitch(Request $request): Response
    {
        if (!$this->masterSwitch->isOn()) {
            return $this->offRefusal('switch');
        }

        $fileName = trim($request->getStringInput('file_name'));
        $on = $request->getBoolInput('on');
        $written = $on
            ? $this->switch->switchOn($fileName, trim($request->getStringInput('sha256')))
            : $this->switch->switchOff($fileName);
        $written->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return $this->writeRefusal('switch ' . $fileName, $written);
        }
        if (!$written->isSuccess()) {
            $this->logger->notice('switch ' . LogText::name($fileName) . ' refused: ' . $written->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($written), 409, 'script_task_unchanged');
        }

        return ApiResponder::ok(['file_name' => $fileName, 'on' => $on]);
    }

    /** POST /ui/settings/script-tasks/remove deletes the record of a file that left the folder. */
    public function remove(Request $request): Response
    {
        if (!$this->masterSwitch->isOn()) {
            return $this->offRefusal('remove');
        }

        $fileName = trim($request->getStringInput('file_name'));
        $removed = $this->switch->remove($fileName)->log($this->resultHandler, __METHOD__);
        if ($removed->isFailure()) {
            return $this->writeRefusal('remove ' . $fileName, $removed);
        }
        if (!$removed->isSuccess()) {
            $this->logger->notice('remove ' . LogText::name($fileName) . ' refused: ' . $removed->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($removed), 409, 'script_task_present');
        }

        return ApiResponder::ok(['file_name' => $fileName, 'removed' => true]);
    }

    /**
     * POST /ui/settings/script-tasks/check starts a check of every file, answered or not. It
     * answers whether a check was already running, which then checks again before it ends.
     */
    public function checkAgain(Request $request): Response
    {
        if (!$this->masterSwitch->isOn()) {
            return $this->offRefusal('checkAgain');
        }

        $running = $this->launcher->isRunning();
        $started = $this->launcher->start(again: true)->log($this->resultHandler, __METHOD__);
        if ($started->isFailure()) {
            return $this->writeRefusal('checkAgain', $started);
        }

        return ApiResponder::ok(['started' => true, 'running' => $running]);
    }

    /** POST /ui/settings/script-tasks/new-key answers a task key no task holds. */
    public function newKey(Request $request): Response
    {
        if (!$this->masterSwitch->isOn()) {
            return $this->offRefusal('newKey');
        }

        $minted = $this->keyCheck->mint()->log($this->resultHandler, __METHOD__);
        if ($minted->isFailure()) {
            return $this->writeRefusal('newKey', $minted);
        }

        return ApiResponder::ok(['key' => $minted->getValue()]);
    }

    private function install(): ScriptTaskInstall
    {
        return ScriptTaskInstall::of(
            $this->host,
            InstallShape::current(),
            ContainerRuntime::current(),
            AppVersion::isPackaged(),
            LifecycleSupervision::isSupervised(),
        );
    }

    /** Answers a write while script tasks are off. No request can change that, so it is a 403. */
    private function offRefusal(string $operation): Response
    {
        $this->logger->notice($operation . ' refused: ' . ScriptTaskMasterSwitch::OFF_REQUEST, LogCategory::forClass(self::class));

        return ApiResponder::error(ScriptTaskMasterSwitch::OFF_REQUEST, 403, 'script_tasks_off');
    }

    /**
     * Answers a refused write: 400 for an invalid field and 500 for anything else.
     *
     * @param Result<mixed> $result
     */
    private function writeRefusal(string $operation, Result $result): Response
    {
        if ($result->isInvalidArgumentFailure()) {
            $this->logger->notice($operation . ' refused: ' . $result->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($result), 400, 'validation_error');
        }
        $this->logger->error($operation . ' failed: ' . $result->getMessage(), LogCategory::forClass(self::class));

        return ApiResponder::error(ReaderMessage::of($result), 500, 'script_task_write_failed');
    }

    /**
     * The list section's rows, the read failure, and whether any file still lacks an answer for
     * its fingerprint.
     *
     * @return array{rows: list<array<string, mixed>>, error: string, unanswered: bool}
     */
    private function listData(): array
    {
        $read = $this->repository->all()->log($this->resultHandler, __METHOD__);
        $rows = $read->isSuccess() ? $read->getValue() : [];
        $fingerprints = $this->fingerprints();

        return [
            'rows'       => ScriptTaskRowPresenter::rows($rows, $fingerprints),
            'error'      => $read->isFailure() ? ReaderMessage::of($read) : '',
            'unanswered' => $read->isSuccess() && self::unanswered($rows, $fingerprints),
        ];
    }

    /**
     * Each `.php` file the folder holds, with its fingerprint or null when it cannot be read.
     *
     * @return array<string, string|null>
     */
    private function fingerprints(): array
    {
        $fingerprints = [];
        foreach ($this->folder->names() as $name) {
            if (preg_match('/\.php$/iD', $name) === 1) {
                $fingerprint = $this->folder->fingerprint($name);
                $fingerprints[$name] = $fingerprint->isSuccess() ? $fingerprint->getValue() : null;
            }
        }

        return $fingerprints;
    }

    /**
     * Whether a file has no answer for how it reads now, a row's file left the folder, or a
     * Missing row's file is back. A file the app cannot read needs an answer too, which records
     * why.
     *
     * @param list<ScriptTask>          $rows
     * @param array<string, string|null> $fingerprints
     */
    private static function unanswered(array $rows, array $fingerprints): bool
    {
        $byName = [];
        foreach ($rows as $row) {
            $byName[$row->fileName] = $row;
            if ($row->state !== ScriptTaskState::Missing && !array_key_exists($row->fileName, $fingerprints)) {
                return true;
            }
        }
        foreach ($fingerprints as $name => $fingerprint) {
            $row = $byName[$name] ?? null;
            if ($row === null || !$row->answers($fingerprint)) {
                return true;
            }
        }

        return false;
    }
}
