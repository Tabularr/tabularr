<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Routing;

use App\Core\Models\Result;
use App\Tasks\Execution\TaskHandler;
use App\Web\Controllers\FileDialogController;
use App\Web\Controllers\FileMediaInfoController;
use App\Web\Controllers\FileServeController;
use App\Web\Controllers\FolderPickerController;
use App\Web\Controllers\ImportController;
use App\Web\Controllers\LibraryMaintenanceController;
use App\Web\Controllers\MediaDetailController;
use App\Web\Controllers\MediaTableController;
use App\Web\Controllers\MediaTablePresetController;
use App\Web\Controllers\MediaTreeController;
use App\Web\Controllers\PathActionController;
use App\Web\Controllers\ReceivedSubtitleController;
use App\Web\Controllers\ReleaseInfoController;
use App\Web\Controllers\SelectionTrashController;
use App\Web\Controllers\StyleRangeController;
use App\Web\Controllers\TaskPartialsController;
use App\Web\Controllers\TasksController;
use App\Web\Controllers\TitleActionController;
use App\Web\Controllers\UploadController;
use App\Web\Controllers\ValueCatalogController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\FileActionRoutes;
use App\Web\Routing\MediaRoutes;
use App\Web\Routing\Router;
use App\Web\Routing\TaskRoutes;
use App\Web\Services\Files\CurrentFile;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A dialog that an open page opens on a file, and a run it starts, act on the file that took the
 * place of one a run replaced, as the player, MediaInfo, and Edit Subtitles do.
 *
 * The library holds `old.mkv`, which a run replaced with `episode.mkv`: the old row left with the
 * reason `changed`, and `media_file_events` records the replacement. Each route is sent the ID of
 * `old.mkv`, as a page opened before the run still names it.
 */
final class ReplacedFileRoutesTest extends ControllerDatabaseTest
{
    private const int LEFT = 2;

    private const int LIVE = 1;

    /** @var list<array<mixed>> Every launch, in order. */
    private array $launched = [];

    private Router $router;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("UPDATE media_files SET deleted_reason = 'changed' WHERE id = " . self::LEFT);
        $this->insert('media_file_events', ['media_file_id' => self::LEFT, 'new_media_file_id' => self::LIVE, 'kind' => 'replaced']);
        $this->router = $this->router();
    }

    /** @return array<string, mixed> */
    #[\Override]
    protected function definitionOverrides(): array
    {
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launched[] = $input;

            return Result::successWithArray(['job_id' => 7, 'task_key' => 'k']);
        });

        return [TaskHandler::class => $handler];
    }

    public function testTheRenameDialogOpensOnTheFileThatTookThePlace(): void
    {
        $body = $this->dispatch(new Request('GET', '/partials/ctx-dialog/rename', ['file_id' => (string) self::LEFT]))->getBody();

        self::assertStringNotContainsString('File not found.', $body);
        self::assertStringContainsString('value="episode.mkv"', $body);
    }

    public function testRenameRenamesTheFileThatTookThePlace(): void
    {
        $this->dispatch(new Request('POST', '/partials/ctx-dialog/rename', body: ['kind' => 'file', 'file_id' => (string) self::LEFT, 'new_name' => 'renamed.mkv']));

        self::assertSame([['media_file_id' => self::LIVE, 'path' => $this->libraryPath . '/Example/episode.mkv', 'new_name' => 'renamed.mkv']], $this->launchedEntries());
    }

    public function testTheReleaseInfoDialogOpensOnTheFileThatTookThePlace(): void
    {
        $body = $this->dispatch(new Request('GET', '/partials/ctx-dialog/release-info', ['file_ids' => [(string) self::LEFT]]))->getBody();

        self::assertStringNotContainsString('None of the selected files is in the library.', $body);
        self::assertMatchesRegularExpression('/name="file_ids\[\]"[^>]*value="' . self::LIVE . '"/', $body);
    }

    public function testReleaseInfoSavesOnTheFileThatTookThePlace(): void
    {
        $this->dispatch(new Request('POST', '/partials/ctx-dialog/release-info', body: [
            'file_ids' => [(string) self::LEFT], 'changed' => ['release_group'], 'release_group' => 'HARBOR', 'update_remote' => '0',
        ]));

        $body = $this->dispatch(new Request('GET', '/partials/ctx-dialog/release-info', ['file_ids' => [(string) self::LIVE]]))->getBody();
        self::assertStringContainsString('HARBOR', $body);
    }

    public function testARunStartedOnTheFilesOfAPageRunsOnTheFileThatTookThePlace(): void
    {
        // Both addresses of a launch, the page's and the older one.
        $launches = array_values(array_filter($this->router->registeredRoutes(), static fn(array $route): bool => $route['method'] === 'POST' && str_ends_with($route['path'], 'tasks/launch')));
        self::assertCount(2, $launches);
        foreach (array_column($launches, 'path') as $path) {
            $this->launched = [];
            $this->dispatch(new Request('POST', $path, body: ['task_key' => 'k', 'media_file_ids' => [self::LEFT, 3]]));
            self::assertSame([self::LIVE, 3], $this->onlyLaunch()['media_file_ids'] ?? null, $path);

            $this->launched = [];
            $this->dispatch(new Request('POST', $path, body: ['task_key' => 'k', 'media_file_id' => (string) self::LEFT]));
            self::assertSame(self::LIVE, $this->onlyLaunch()['media_file_id'] ?? null, $path);
        }
    }

    public function testTheMoveAndCopyDialogsOpenOnAndActOnTheFileThatTookThePlace(): void
    {
        mkdir($this->libraryPath . '/Elsewhere');
        foreach (['move', 'copy'] as $dialog) {
            $body = $this->dispatch(new Request('GET', '/partials/ctx-dialog/' . $dialog, ['file_ids' => [(string) self::LEFT]]))->getBody();
            self::assertStringContainsString('episode.mkv', $body, $dialog);
            self::assertStringNotContainsString('old.mkv', $body, $dialog);

            $this->launched = [];
            $this->dispatch(new Request('POST', '/partials/ctx-dialog/' . $dialog, body: [
                'file_ids' => [(string) self::LEFT], 'destination_path' => $this->libraryPath . '/Elsewhere', 'operation_mode' => 'files',
            ]));
            self::assertSame([self::LIVE], array_column($this->launchedEntries(), 'media_file_id'), $dialog);
        }
    }

    public function testBulkRenameOpensOnAndRenamesTheFileThatTookThePlace(): void
    {
        $body = $this->dispatch(new Request('GET', '/partials/ctx-dialog/bulk-rename', ['file_ids' => [(string) self::LEFT]]))->getBody();
        self::assertStringContainsString('episode.mkv', $body);
        self::assertStringNotContainsString('old.mkv', $body);

        $this->dispatch(new Request('POST', '/partials/ctx-dialog/bulk-rename', body: [
            'mode' => 'name_list', 'file_ids' => [(string) self::LEFT], 'ordered_file_ids' => [(string) self::LEFT], 'name_list' => 'renamed.mkv',
        ]));

        self::assertSame([['media_file_id' => self::LIVE, 'path' => $this->libraryPath . '/Example/episode.mkv', 'new_name' => 'renamed.mkv']], $this->launchedEntries());
    }

    public function testTheDeleteDialogOpensOnAndDeletesTheFileThatTookThePlace(): void
    {
        $body = $this->dispatch(new Request('GET', '/partials/ctx-dialog/trash', ['files' => [(string) self::LEFT], 'mode' => 'files', 'library_ids' => '__all__']))->getBody();
        self::assertStringContainsString('episode.mkv', $body);
        self::assertStringNotContainsString('old.mkv', $body);
        self::assertSame(1, preg_match('/name="files_hash" value="([^"]+)"/', $body, $hash), 'the dialog names the files it shows');

        $this->dispatch(new Request('POST', '/partials/ctx-dialog/trash', ['library_ids' => '__all__'], body: [
            'files' => [(string) self::LEFT], 'operation_mode' => 'files', 'files_hash' => $hash[1] ?? '',
        ]));

        self::assertSame([self::LIVE], $this->onlyLaunch()['media_file_ids'] ?? null);
    }

    private function dispatch(Request $request): Response
    {
        $response = $this->router->dispatch($request);
        self::assertNotNull($response, $request->getMethod() . ' ' . $request->getPath());

        return $response;
    }

    /** @return array<mixed> */
    private function onlyLaunch(): array
    {
        self::assertCount(1, $this->launched, 'one run was started');

        return $this->launched[0];
    }

    /** @return array<mixed> The entries of the plan of the one run that was started. */
    private function launchedEntries(): array
    {
        $plan = $this->onlyLaunch()['plan'] ?? null;
        self::assertIsArray($plan);
        self::assertIsArray($plan['entries'] ?? null);

        return $plan['entries'];
    }

    private function router(): Router
    {
        $router = new Router();
        $current = $this->service(CurrentFile::class);
        FileActionRoutes::register(
            $router,
            $this->service(ImportController::class),
            $this->service(UploadController::class),
            $this->service(ReceivedSubtitleController::class),
            $this->service(FileMediaInfoController::class),
            $this->service(FileDialogController::class),
            $this->service(FolderPickerController::class),
            $this->service(PathActionController::class),
            $this->service(TitleActionController::class),
            $this->service(\App\Web\Controllers\TrackEditorController::class),
            $this->service(\App\Web\Controllers\TrackPresetController::class),
            $this->service(ReleaseInfoController::class),
            $current,
        );
        MediaRoutes::register(
            $router,
            $this->service(MediaTableController::class),
            $this->service(MediaDetailController::class),
            $this->service(MediaTreeController::class),
            $this->service(MediaTablePresetController::class),
            $this->service(LibraryMaintenanceController::class),
            $this->service(SelectionTrashController::class),
            $this->service(ValueCatalogController::class),
            $this->service(StyleRangeController::class),
            $this->service(\App\Web\Controllers\FolderEventsController::class),
            $this->service(\App\Web\Controllers\TitleHistoryController::class),
            $this->service(\App\Web\Controllers\OnlinePresetController::class),
            $this->service(\App\Web\Controllers\PresetBrowserController::class),
            $this->service(\App\Web\Controllers\PresetFlowController::class),
            $this->service(\App\Web\Setup\NewInstallLanding::class),
            $current,
        );
        TaskRoutes::register(
            $router,
            $this->service(TasksController::class),
            $this->service(TaskPartialsController::class),
            $this->service(FileServeController::class),
            $this->service(FileMediaInfoController::class),
            $this->service(\App\Web\Controllers\StagedFilesController::class),
            $this->service(\App\Web\Controllers\StagedFilesPageController::class),
            $this->service(\App\Web\Controllers\TaskPinsController::class),
            $this->service(\App\Web\Controllers\MediaTitleFolderChoicesController::class),
            $this->service(\App\Web\Controllers\MatcherCalibrationController::class),
            $current,
        );

        return $router;
    }
}
