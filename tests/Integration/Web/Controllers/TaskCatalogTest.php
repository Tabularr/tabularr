<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Auth\SessionLifetime;
use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Config\AppDestination;
use App\Web\Controllers\LibraryMaintenanceController;
use App\Web\Controllers\MediaDetailController;
use App\Web\Controllers\MediaTableController;
use App\Web\Controllers\MediaTablePresetController;
use App\Web\Controllers\MediaTreeController;
use App\Web\Controllers\SelectionTrashController;
use App\Web\Controllers\StyleRangeController;
use App\Web\Controllers\TasksController;
use App\Web\Controllers\ValueCatalogController;
use App\Web\Http\Request;
use App\Web\Presenters\TaskDefinitionPresenter;
use App\Web\Routing\MediaRoutes;
use App\Web\Routing\Router;
use App\Web\Security\AuthGuard;
use App\Web\Security\AuthPolicyFactory;
use Tests\Support\Web\ControllerDatabaseTest;

/** The page summaries and the session-protected panel catalog share one presenter. */
final class TaskCatalogTest extends ControllerDatabaseTest
{
    public function testBothPagesEmitOnlyTheSummaryFields(): void
    {
        $this->replaceService(LibraryRegistry::class, self::createStub(LibraryRegistry::class));
        $registry = $this->service(TaskRegistry::class);
        $presenter = $this->service(TaskDefinitionPresenter::class);
        $full = $presenter->presentAll($registry->all());
        self::assertGreaterThan(20, count($full));

        $pages = [
            $this->service(MediaTableController::class)->index(new Request('GET', '/media')),
            $this->service(TasksController::class)->dashboard(new Request('GET', AppDestination::Tasks->value)),
        ];
        foreach ($pages as $response) {
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(1, preg_match('/(?:taskDefinitions: |taskDefinitions = )(\[.+\])[,;]/', $response->getBody(), $match));
            $json = $match[1] ?? '';
            self::assertNotSame('', $json);
            $summaries = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($summaries);
            self::assertCount(count($full), $summaries);
            foreach ($full as $index => $definition) {
                $expected = array_intersect_key($definition, array_flip([
                    'key', 'label', 'icon', 'task_picker_eligible', 'requires_plan',
                    'supports_multi_select', 'writes_files', 'labels', 'connection_refusal', 'connection_fix',
                    'targets_table_view', 'fixed_target', 'setting_refusal', 'setting_refusal_link',
                    // A tool that cannot run turns the tile off, and a missing tool or model is named on it.
                    'tool_refusal', 'tool_fix', 'needs_notice',
                ]));
                $expected['has_options'] = $definition['options_schema'] !== [];
                self::assertSame($expected, $summaries[$index]);
            }
        }
    }

    public function testTheCatalogRouteReturnsTheFullPanelListForASignedInSession(): void
    {
        $this->enableAuthentication();
        $_SESSION[SessionLifetime::KEY_USER_ID] = 1;
        $_SESSION[SessionLifetime::KEY_GENERATION] = 0;
        $request = new Request('GET', '/ui/media/task-definitions');
        self::assertTrue($this->service(AuthGuard::class)->guard($request)->allowed);

        $router = new Router();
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
            $this->service(\App\Web\Services\Files\CurrentFile::class),
        );
        $response = $router->dispatch($request);
        self::assertNotNull($response);
        self::assertSame(200, $response->getStatusCode());
        $expected = $this->service(TaskDefinitionPresenter::class)->presentAll($this->service(TaskRegistry::class)->all());
        self::assertSame(json_decode(json_encode($expected, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR), $this->responseValue($response, 'data'));
        self::assertTrue($this->responseValue($response, 'ok'));
    }

    public function testTheCatalogRouteRefusesAnAnonymousSessionAndAnApiToken(): void
    {
        $this->enableAuthentication();
        $request = new Request('GET', '/ui/media/task-definitions', headers: ['Authorization' => 'Bearer external-token']);
        $decision = $this->service(AuthGuard::class)->guard($request);
        self::assertFalse($decision->allowed);
        self::assertStringStartsWith('/login', $decision->loginUrl);
    }

    /** Enables forms authentication over the isolated controller database. */
    private function enableAuthentication(): void
    {
        $path = $this->root . '/config.json';
        $document = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['global_config']);
        $document['global_config']['security_authentication_method'] = 'forms';
        $document['global_config']['security_authentication_required'] = 'enabled';
        file_put_contents($path, json_encode($document, JSON_THROW_ON_ERROR));
        $this->replaceService(AuthPolicyFactory::class, new AuthPolicyFactory(new Config([], $path)));
        $this->db->exec("INSERT INTO users (id, username, password_hash, session_generation) VALUES (1, 'catalog-owner', 'unused', 0)");
    }
}
