<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Presets\MediaControlRegistry;
use App\Web\Controllers\MediaTableController;
use App\Web\Controllers\TaskPartialsController;
use App\Web\Http\Request;
use App\Web\Models\MediaQueryState;
use App\Web\Repositories\PathNavRepository;
use App\Web\Services\MediaTableService;
use App\Web\Services\MediaTreeService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsResults;
use Tests\Support\Web\ControllerDatabaseTest;

/** Web preferences retain their normalization after repository casting and hydration. */
final class WebSettingsCompatibilityTest extends ControllerDatabaseTest
{
    use AssertsResults;

    /** @return iterable<string, array{?string, string, bool, int, int, int}> */
    public static function storedValues(): iterable
    {
        yield 'unset' => [null, 'last_used', true, 1, 50, 25];
        yield 'empty' => ['', 'last_used', true, 1, 50, 25];
        yield 'space' => [' ', '', false, 0, 50, 25];
        yield 'padded gate' => [' last_used ', 'last_used', false, 0, 50, 25];
        yield 'zero' => ['0', '0', false, 0, 50, 25];
        yield 'one' => ['1', '1', true, 1, 1, 10];
        yield 'padded true' => [' TRUE ', 'TRUE', true, 0, 50, 25];
        yield 'unrecognized bool' => ['maybe', 'maybe', false, 0, 50, 25];
        yield 'invalid int' => ['abc', 'abc', false, 0, 50, 25];
        yield 'negative int' => ['-3', '-3', false, -3, 50, 25];
        yield 'positive int' => ['3', '3', false, 3, 3, 10];
        yield 'large int' => ['900', '900', false, 900, 900, 500];
    }

    #[DataProvider('storedValues')]
    public function testTheFourWebReadersRetainStoredValues(
        ?string $stored,
        string $gate,
        bool $bool,
        int $depth,
        int $limit,
        int $pageSize,
    ): void {
        $settings = $this->service(AppSettingsRepository::class);
        $handler = $this->service(ResultHandler::class);
        if ($stored !== null) {
            foreach ([
                'ui.default_view_mode', 'ui.table_grid_lines', 'ui.media_panel_ratings', 'ui.media_panel_sheet_keep_open',
                'ui.tree_title_pre_expand_depth', 'ui.tags_all_libraries',
                'path_nav.favorites_max', 'path_nav.recent_paths_max', 'task_dashboard.page_size',
            ] as $key) {
                self::assertSucceeded($settings->upsertRaw($key, $stored)->log($handler, __METHOD__));
            }
        }
        $view = MediaControlRegistry::descriptor('view');
        self::assertNotNull($view);
        self::assertSucceeded($settings->upsertRaw((string) $view['settingKey'], 'flat')->log($handler, __METHOD__));
        $detail = MediaControlRegistry::descriptor('detail_visible');
        self::assertNotNull($detail);
        if ($stored !== null) {
            self::assertSucceeded($settings->upsertRaw((string) $detail['settingKey'], $stored)->log($handler, __METHOD__));
        }
        self::assertSucceeded($this->service(ConfigSettingsHydrator::class)->hydrate($this->service(Config::class))->log($handler, __METHOD__));

        $rendered = [];
        $renderer = self::createStub(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(static function (string $template, array $data = []) use (&$rendered): string {
            $rendered[$template] = $data;
            return $template;
        });
        $this->replaceService(ViewRenderer::class, $renderer);
        $browser = self::createStub(MediaTableService::class);
        $browser->method('fetchRows')->willReturn(Result::successWithArray([]));
        $browser->method('fetchPageShell')->willReturn(Result::successWithArray([]));
        $browser->method('fetchTitleByPath')->willReturn(Result::successWithArray(['id' => 1]));
        $browser->method('fetchAllDescendants')->willReturn(Result::successWithArray([
            'rows' => [['id' => 99, 'file_path' => $this->libraryPath . '/Example/episode.mkv']],
        ]));
        $browser->method('fetchDirectChildren')->willReturn(Result::successWithArray(['rows' => [['id' => 11]]]));
        $this->replaceService(MediaTableService::class, $browser);

        $controller = $this->service(MediaTableController::class);
        self::assertSame(200, $controller->index(new Request('GET', '/media'))->getStatusCode());
        $gates = $rendered['pages/media-table.php']['controlGates'];
        self::assertIsArray($gates);
        self::assertSame($gate, $gates['ui.default_view_mode']);
        self::assertSame($bool, $rendered['pages/media-table.php']['tableGridLines']);
        $panelOptions = $rendered['pages/media-table.php']['mediaPanelOptions'];
        self::assertIsArray($panelOptions);
        self::assertSame($bool, $panelOptions['ratings']);
        self::assertSame($stored === null || $stored === '' ? false : $bool, $panelOptions['keep_open']);
        self::assertSame($stored === null || in_array(strtolower(trim($stored)), ['1', 'true', 'yes', 'on'], true), $rendered['pages/media-table.php']['mediaDetailShellVisible']);
        self::assertSame($depth, $rendered['pages/media-table.php']['treeTitlePreExpandDepth']);

        $state = MediaQueryState::fromRequest(new Request('GET', '/media'));
        (new \ReflectionMethod($controller, 'applyUiSettingsToState'))->invoke($controller, $state, []);
        self::assertSame($gate === 'last_used' ? 'flat' : 'folder', $state->view);

        $navigation = $this->service(PathNavRepository::class);
        self::assertSame($bool, $navigation->tagsAllLibraries());
        self::assertSame($limit, $navigation->favoritesMax());
        self::assertSame($limit, $navigation->recentPathsMax());

        $treeState = MediaQueryState::fromRequest(new Request('GET', '/media', ['view' => 'tree', 'path' => $this->libraryPath . '/Example']));
        $tree = self::assertSucceeded($this->service(MediaTreeService::class)->buildTreeRootPayload($treeState)->log($handler, __METHOD__));
        $treeVars = $tree['tree_table_vars'];
        self::assertIsArray($treeVars);
        $treeRows = $treeVars['treeRows'];
        self::assertIsArray($treeRows);
        $childRow = $treeRows[1];
        self::assertIsArray($childRow);
        self::assertSame($depth > 0 ? 99 : 11, $childRow['id']);

        self::assertSame(200, $this->service(TaskPartialsController::class)->taskDashboardPartial(new Request('GET', '/partials/task-dashboard'))->getStatusCode());
        self::assertSame($pageSize, $rendered['partials/task-dashboard-content.php']['pageSize']);
    }
}
