<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\DataFolder\HandFilledFolder;
use App\Core\Lifecycle\LifecycleSupervision;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Scripts\ScriptTaskKeyCheck;
use App\Tasks\Scripts\ScriptTaskProbe;
use App\Tasks\Scripts\ScriptTaskProbeAnswer;
use App\Tasks\Scripts\ScriptTaskProbeLauncher;
use App\Tasks\Scripts\ScriptTaskState;
use App\Tools\Provisioning\AppInstall;
use App\Tools\Provisioning\HostPackageManager;
use App\Web\Controllers\ScriptTaskController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\ViewEscape;
use App\Web\Security\CsrfGuard;
use App\Web\Security\CsrfService;
use PHPUnit\Framework\TestCase;
use Tests\Support\BuildsHostNameGuard;
use Tests\Support\Files\DeniesReads;
use Tests\Support\Tasks\UsesScriptTaskDatabase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Settings → Script Tasks over the real schema and a real tasks folder: the page lists every
 * state, starts a check for a file with no answer, and its writes switch, remove, check and
 * mint through the CSRF guard the kernel runs.
 */
final class ScriptTaskControllerTest extends TestCase
{
    use BuildsHostNameGuard;

    use CreatesTemporaryDirectories;
    use DeniesReads;
    use UsesScriptTaskDatabase;

    private string $directory;
    /** @var list<bool> */
    private array $starts = [];
    private bool $running = false;
    private ScriptTaskController $controller;
    private ScriptTaskProbeLauncher $launcher;
    private CsrfService $csrf;

    protected function setUp(): void
    {
        $_SESSION['_csrf_token'] = 'tok';
        $this->openScriptTaskDatabase();
        $this->directory = $this->createTemporaryDirectory('script-page');

        $launcher = self::createStub(ScriptTaskProbeLauncher::class);
        $launcher->method('isRunning')->willReturnCallback(fn(): bool => $this->running);
        $launcher->method('start')->willReturnCallback(function (bool $again = false): Result {
            $this->starts[] = $again;
            return Result::success();
        });
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('tok');

        $this->launcher = $launcher;
        $this->csrf = $csrf;
        $this->controller = $this->controllerOn(HostPackageManager::forHost(HostPlatform::Linux, '', false));
    }

    private function controllerOn(HostPackageManager $host): ScriptTaskController
    {
        $resultHandler = new ResultHandler($this->scriptLogger);

        return new ScriptTaskController(
            new HandFilledFolder($this->directory),
            $this->scripts,
            $this->scriptSwitch(),
            new ScriptTaskKeyCheck(new TaskRegistry(), $this->scripts, $resultHandler),
            $this->launcher,
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            $this->csrf,
            $resultHandler,
            $this->scriptLogger,
            new MercureSettings('', null, null, false),
            $this->scriptMasterSwitch(),
            $host,
        );
    }

    protected function tearDown(): void
    {
        LifecycleSupervision::overrideForTests(null);
        $this->liftReadDenials();
        $this->closeScriptTaskDatabase();
        unset($_SESSION['_csrf_token']);
    }

    /** Every state renders its row, and the page names the folder and what a script may do. */
    public function testThePageListsEveryStateAndTheFolder(): void
    {
        foreach (['NewTask', 'OnTask', 'OffTask', 'ChangedTask', 'GoneTask'] as $index => $name) {
            $this->write($name . '.php', $name);
            $this->recordScript($name . '.php', sprintf('%07da', $index), 'Find ' . $name, $this->sha($name . '.php'));
        }
        $this->write('FailedTask.php', 'FailedTask');
        self::assertTrue($this->scripts->recordProbe(ScriptTaskProbeAnswer::refused('FailedTask.php', $this->sha('FailedTask.php'), 'FailedTask.php declares the function helper, and a script declares only its class.'))->isSuccess());
        foreach (['OnTask', 'OffTask', 'ChangedTask'] as $name) {
            $this->switchOnScript($name . '.php');
        }
        self::assertTrue($this->scripts->switchOff('OffTask.php')->isSuccess());
        self::assertTrue($this->scripts->markChanged('ChangedTask.php')->isSuccess());
        unlink($this->directory . '/GoneTask.php');
        self::assertTrue($this->scripts->markMissing(['NewTask.php', 'OnTask.php', 'OffTask.php', 'ChangedTask.php', 'FailedTask.php'])->isSuccess());

        $html = $this->controller->index(new Request('GET', '/settings/script-tasks'))->getBody();

        self::assertStringContainsString("A script task runs as Tabularr's own account and can read, change, or delete anything Tabularr can. Add&nbsp;only files you trust to the tasks folder.", $html);
        $folder = htmlspecialchars(PathNormalizer::forDisplay((new HandFilledFolder($this->directory))->path()));
        self::assertStringContainsString('<code class="script-tasks-key">' . ViewEscape::shownPath($folder) . '</code>', $html);
        self::assertStringContainsString('data-copy-text="' . $folder . '"', $html);
        self::assertStringNotContainsString('This path is inside the container.', $html);
        self::assertStringContainsString('Waits for you to switch it on.', $html);
        self::assertStringContainsString('The file is gone from the tasks folder.', $html);
        foreach (['New', 'On', 'Off', 'Changed', 'Failed', 'Missing'] as $state) {
            self::assertMatchesRegularExpression('/<span class="script-tasks-state">.*?' . $state . '<\/span>/', $html, $state);
        }
        self::assertStringContainsString('declares the function helper', $html);
        // A missing file's record is removed for good, so its row action is the quiet danger button.
        self::assertStringContainsString('<button type="button" class="btn btn--danger-quiet btn--xs" data-action="script-tasks.remove">Remove</button>', $html);
        self::assertSame([], $this->starts, 'Every file has an answer, so the page starts no check.');
    }

    /** In a container the page says the path is inside it and what holds it outside. */
    public function testInAContainerThePageSaysWhereTheFolderIsOutside(): void
    {
        LifecycleSupervision::overrideForTests(true);
        $html = $this->controllerOn(HostPackageManager::forHost(HostPlatform::Linux, '', true, AppInstall::Podman))->index($this->get())->getBody();

        self::assertStringContainsString('This path is inside the container.', $html);
        self::assertStringContainsString('mounted at <code class="script-tasks-key">' . ViewEscape::shownPath(dirname(PathNormalizer::forDisplay((new HandFilledFolder($this->directory))->path()))) . '</code>', $html);
    }

    public function testAnEmptyListSaysWhenAFileAppears(): void
    {
        self::assertStringContainsString('appears here within a minute.', $this->controller->index($this->get())->getBody());
    }

    public function testThePageStartsACheckForAFileWithNoAnswer(): void
    {
        $this->write('FindSampleFiles.php', 'one');

        $html = $this->controller->index(new Request('GET', '/settings/script-tasks'))->getBody();

        self::assertSame([false], $this->starts);
        self::assertMatchesRegularExpression('/<span class="script-tasks-state">.*?Checking<\/span>/', $html);
    }

    /** A file the app cannot read starts a check, and once answered shows why it failed. */
    public function testThePageChecksAFileTheAppCannotReadAndThenShowsWhy(): void
    {
        $this->write('FindSampleFiles.php', 'one');
        $this->denyRead($this->directory . '/FindSampleFiles.php');

        $this->controller->index(new Request('GET', '/settings/script-tasks'));
        self::assertSame([false], $this->starts);

        $this->starts = [];
        self::assertTrue($this->scripts->recordProbe(ScriptTaskProbeAnswer::refused('FindSampleFiles.php', null, 'Could not read FindSampleFiles.php in the tasks folder. ' . ScriptTaskProbe::UNREADABLE))->isSuccess());
        $html = $this->controller->index(new Request('GET', '/settings/script-tasks'))->getBody();

        self::assertSame([], $this->starts, 'An unreadable file already answered starts no check.');
        self::assertMatchesRegularExpression('/<span class="script-tasks-state">.*?Failed<\/span>/', $html);
        self::assertStringContainsString(htmlspecialchars(ScriptTaskProbe::UNREADABLE, ENT_QUOTES), $html);
    }

    public function testTheSwitchTurnsAScriptOnWithTheConfirmedFingerprintAndOff(): void
    {
        $this->write('FindSampleFiles.php', 'one');
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files', $this->sha('FindSampleFiles.php'));

        $stale = $this->controller->setSwitch($this->post('/ui/settings/script-tasks/switch', ['file_name' => 'FindSampleFiles.php', 'on' => true, 'sha256' => 'older']));
        self::assertSame(409, $stale->getStatusCode());
        self::assertSame(ScriptTaskState::New, $this->state('FindSampleFiles.php'));

        $on = $this->controller->setSwitch($this->post('/ui/settings/script-tasks/switch', ['file_name' => 'FindSampleFiles.php', 'on' => true, 'sha256' => $this->sha('FindSampleFiles.php')]));
        self::assertSame(200, $on->getStatusCode());
        self::assertSame(ScriptTaskState::On, $this->state('FindSampleFiles.php'));

        $off = $this->controller->setSwitch($this->post('/ui/settings/script-tasks/switch', ['file_name' => 'FindSampleFiles.php', 'on' => false]));
        self::assertSame(200, $off->getStatusCode());
        self::assertSame(ScriptTaskState::Off, $this->state('FindSampleFiles.php'));
    }

    /** The kernel's guard refuses the switch without the session's token, and serves it with one. */
    public function testTheSwitchNeedsTheCsrfToken(): void
    {
        $guard = new CsrfGuard(new CsrfService(), self::createStub(LoggerInterface::class), $this->hostNameGuard());

        $forged = $guard->failureForRequest(new Request('POST', '/ui/settings/script-tasks/switch', body: ['file_name' => 'FindSampleFiles.php', 'on' => true]));
        $genuine = $guard->failureForRequest(new Request('POST', '/ui/settings/script-tasks/switch', headers: ['X-CSRF-Token' => 'tok'], body: ['file_name' => 'FindSampleFiles.php', 'on' => true]));

        self::assertInstanceOf(Response::class, $forged);
        self::assertSame(403, $forged->getStatusCode());
        self::assertNull($genuine);
    }

    public function testRemoveDeletesOnlyAMissingFilesRecord(): void
    {
        $this->recordScript('GoneTask.php', '5d117bce', 'Find Gone Files');

        $present = $this->controller->remove($this->post('/ui/settings/script-tasks/remove', ['file_name' => 'GoneTask.php']));
        self::assertTrue($this->scripts->markMissing([])->isSuccess());
        $removed = $this->controller->remove($this->post('/ui/settings/script-tasks/remove', ['file_name' => 'GoneTask.php']));

        self::assertSame(409, $present->getStatusCode());
        self::assertSame(200, $removed->getStatusCode());
        self::assertNull($this->state('GoneTask.php'));
    }

    public function testCheckAgainChecksEveryFile(): void
    {
        $response = $this->controller->checkAgain($this->post('/ui/settings/script-tasks/check', []));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([true], $this->starts);
        self::assertSame(['started' => true, 'running' => false], self::data($response->getBody()));
    }

    /** A check already running takes the request, and the answer says so for the toast. */
    public function testCheckAgainSaysWhenACheckIsAlreadyRunning(): void
    {
        $this->running = true;

        $response = $this->controller->checkAgain($this->post('/ui/settings/script-tasks/check', []));

        self::assertSame([true], $this->starts);
        self::assertSame(['started' => true, 'running' => true], self::data($response->getBody()));
    }

    /** @return array<mixed> */
    private static function data(string $body): array
    {
        $json = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertIsArray($json['data'] ?? null);

        return $json['data'];
    }

    /** New Task Key answers a key in the pattern that no built-in task or script row holds. */
    public function testNewTaskKeyAnswersAFreeKey(): void
    {
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files');
        $builtIn = array_keys((new TaskRegistry())->builtIn());

        $response = $this->controller->newKey($this->post('/ui/settings/script-tasks/new-key', []));

        $json = json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertIsArray($json['data'] ?? null);
        $key = $json['data']['key'] ?? null;
        self::assertIsString($key);
        self::assertMatchesRegularExpression(TaskDefinition::KEY_PATTERN, $key);
        self::assertNotContains($key, [...$builtIn, '5d117bce']);
    }

    /** Off, the page says so and how to turn it on, lists no file and starts no check. */
    public function testOffThePageShowsHowToTurnItOnAndReadsNoFile(): void
    {
        $this->write('FindSampleFiles.php', 'one');
        $this->scriptTasksOn = false;

        $html = $this->controller->index($this->get())->getBody();

        self::assertStringContainsString('Script tasks are off, and only someone', $html);
        self::assertStringContainsString('script_tasks_enabled', $html);
        self::assertStringContainsString('config.json', $html);
        self::assertStringNotContainsString('system.restart', $html, 'Nothing supervises a test, so the menu has no Restart either.');
        self::assertStringNotContainsString('FindSampleFiles', $html);
        self::assertStringNotContainsString('script-tasks.check-again', $html);
        self::assertStringNotContainsString('script-tasks.new-key', $html);
        self::assertSame([], $this->starts);
        self::assertSame('', $this->controller->listPartial($this->get())->getBody());
    }

    /** Off, a supervised container gets its own steps and a Restart that the same page's menu holds. */
    public function testOffThePageOffersTheMenusRestart(): void
    {
        $this->scriptTasksOn = false;
        LifecycleSupervision::overrideForTests(true);

        $html = $this->controllerOn(HostPackageManager::forHost(HostPlatform::Linux, '', true, AppInstall::Docker))->index($this->get())->getBody();

        self::assertStringContainsString('nano data/config.json', $html);
        self::assertSame(1, substr_count($html, 'data-action="system.restart"'));
        self::assertSame(1, substr_count($html, 'data-power-action="restart"'));
    }

    /** Off, each write answers 403 and changes nothing, whatever the request names. */
    public function testOffEveryWriteIsRefused(): void
    {
        $this->write('FindSampleFiles.php', 'one');
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files', $this->sha('FindSampleFiles.php'));
        $this->scriptTasksOn = false;
        $write = $this->post('/ui/settings/script-tasks/switch', ['file_name' => 'FindSampleFiles.php', 'on' => '1', 'sha256' => $this->sha('FindSampleFiles.php')]);

        foreach ([
            $this->controller->setSwitch($write),
            $this->controller->remove($write),
            $this->controller->checkAgain($write),
            $this->controller->newKey($write),
        ] as $response) {
            self::assertSame(403, $response->getStatusCode());
            self::assertStringContainsString('script_tasks_off', $response->getBody());
        }

        self::assertSame(ScriptTaskState::New, $this->state('FindSampleFiles.php'));
        self::assertSame([], $this->starts);
    }

    private function get(): Request
    {
        return new Request('GET', '/settings/script-tasks');
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body): Request
    {
        return new Request('POST', $path, body: $body);
    }

    private function state(string $fileName): ?ScriptTaskState
    {
        $row = $this->scripts->find($fileName);
        self::assertTrue($row->isSuccess(), $row->getMessage());

        return $row->getValue()?->state;
    }

    private function write(string $fileName, string $contents): void
    {
        file_put_contents($this->directory . '/' . $fileName, $contents);
    }

    private function sha(string $fileName): string
    {
        return (string) hash_file('sha256', $this->directory . '/' . $fileName);
    }
}
