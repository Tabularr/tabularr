<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Files\MediaWriteTransaction;
use App\Web\Http\Request;
use App\Web\Presenters\TagPaneIsland;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\TagSyncFixture;

/** The pane of the Title Tags page, and the answer an action on it gets, over the real partials. */
final class TagPaneIslandTest extends TestCase
{
    private SqliteConnection $db;
    private TagPaneIsland $pane;
    /** @var list<array{string, array<string, mixed>}> */
    private array $rendered = [];

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(15);
        $fixture = TagSyncFixture::create($main, $logger, $factory, new MediaWriteTransaction($main, $logger, $factory), $config);
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('token');
        $record = function (string $template, array $data): void {
            /** @var array<string, mixed> $data */
            $this->rendered[] = [$template, $data];
        };
        $renderer = new class (dirname(__DIR__, 4) . '/src/Web/Views', $record) extends ViewRenderer {
            public function __construct(string $viewsPath, private readonly \Closure $record)
            {
                parent::__construct($viewsPath);
            }

            /** @param array<string, mixed> $data */
            public function render(string $template, array $data = []): string
            {
                ($this->record)($template, $data);

                return parent::render($template, $data);
            }
        };
        $this->pane = $fixture->paneIsland($renderer, $csrf);

        $now = '2026-09-28 00:00:00';
        for ($id = 1; $id <= 3; $id++) {
            self::assertTrue($this->db->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at)
                VALUES ({$id}, 'tag-{$id}', 'Tag {$id}', 'tag {$id}', '{$now}', '{$now}')"));
        }
        self::assertTrue($this->db->exec("INSERT INTO ui_presets (id, kind, name, config_json, created_at, updated_at)
            VALUES (41, 'tag_workspace', 'Tag 2 workspace', '{\"tag_key\":\"tag-2\",\"view\":\"tree\"}', '{$now}', '{$now}')"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** The state keeps the view always and every other key only where it differs from the default. */
    public function testTheStateLeavesOutWhatTheViewOpensWith(): void
    {
        $defaults = TagPaneIsland::query(new Request('GET', '/partials/tags/view', ['page' => '1', 'state' => 'imported', 'per' => (string) SettingsRegistry::TITLE_TAG_VIEW_PAGE_SIZE]));
        $changed = TagPaneIsland::query(new Request('POST', '/ui/tags/delete', body: ['view' => 'app:4', 'state' => 'skipped', 'q' => ' anime ', 'page' => '3', 'app' => '2']));

        self::assertSame(['view' => 'all'], $defaults);
        self::assertSame(['view' => 'app:4', 'q' => 'anime', 'state' => 'skipped', 'app' => '2', 'page' => '3'], $changed);
        self::assertSame('/settings/tags?view=app%3A4&page=3', TagPaneIsland::pageUrl(['view' => 'app:4', 'page' => '3']));
    }

    public function testATagViewCarriesEachTagsWorkspaceForItsMenu(): void
    {
        [$html] = $this->pane->render(new Request('GET', '/partials/tags/view'));

        self::assertStringContainsString('data-ttag-workspace-id="41"', $html);
        self::assertStringContainsString('data-ttag-workspace-view="tree"', $html);
        $data = $this->lastPaneData();
        self::assertIsArray($data['workspaces']);
        self::assertSame(['tag-2'], array_keys($data['workspaces']));
    }

    /** The last page's rows were archived, so the pane shows the page before it and says so in its state. */
    public function testAPagePastTheEndShowsTheLastPage(): void
    {
        [, $query] = $this->pane->render(new Request('GET', '/partials/tags/view', ['page' => '4', 'per' => '2']));

        self::assertSame(['view' => 'all', 'per' => '2', 'page' => '2'], $query);
    }

    public function testAnHtmxAnswerReplacesThePageUrlAndAPlainOneDoesNot(): void
    {
        $htmx = $this->pane->response(new Request('GET', '/partials/tags/view', ['view' => 'local'], ['HX-Request' => 'true']));
        $plain = $this->pane->response(new Request('GET', '/partials/tags/view', ['view' => 'local']));

        self::assertSame('/settings/tags?view=local', $htmx->getHeaders()['HX-Replace-Url'] ?? null);
        self::assertArrayNotHasKey('HX-Replace-Url', $plain->getHeaders());
    }

    public function testAnActionsAnswerCarriesThePaneTheNavAndTheCards(): void
    {
        $response = $this->pane->answer(new Request('POST', '/ui/tags/rules/delete', body: ['view' => 'rules']), 'Rule deleted.');

        $html = $response->getBody();
        self::assertStringContainsString('id="ttag-pane"', $html);
        self::assertStringContainsString('Rule deleted.', $html);
        self::assertMatchesRegularExpression('/<nav id="ttag-nav"[^>]*hx-swap-oob="true"/', $html);
        self::assertMatchesRegularExpression('/id="ttag-apps"[^>]*hx-swap-oob="true"/', $html);
        self::assertSame('/settings/tags?view=rules', $response->getHeaders()['HX-Replace-Url'] ?? null);
    }

    /** New rule and New policy open static dialogs from the pane header, and a tag view offers New tag instead. */
    public function testEachDefinitionPaneOffersItsOwnNewButton(): void
    {
        [$rules] = $this->pane->render(new Request('GET', '/partials/tags/view', ['view' => 'rules']));
        [$policies] = $this->pane->render(new Request('GET', '/partials/tags/view', ['view' => 'policies']));
        [$tags] = $this->pane->render(new Request('GET', '/partials/tags/view'));

        self::assertStringContainsString('data-ttag-new-rule', $rules);
        self::assertStringNotContainsString('data-ttag-new-policy', $rules);
        self::assertStringContainsString('data-ttag-new-policy', $policies);
        self::assertStringNotContainsString('data-ttag-new-rule', $tags);
        self::assertStringContainsString('New Tag', $tags);
    }

    public function testAnUnknownConnectionRendersAnErrorPane(): void
    {
        [$html] = $this->pane->render(new Request('GET', '/partials/tags/view', ['view' => 'app:99']));

        self::assertStringContainsString('callout callout--danger', $html);
    }

    /** @return array<string, mixed> */
    private function lastPaneData(): array
    {
        foreach (array_reverse($this->rendered) as [$template, $data]) {
            if ($template === 'partials/settings/tags/pane.php') {
                return $data;
            }
        }
        self::fail('No pane was rendered.');
    }

    public function testPaneDataCarriesExplicitSortSearchAndActionState(): void
    {
        [$html, $query] = $this->pane->render(new Request('GET', '/partials/tags/view', ['sort' => 'titles', 'dir' => 'DESC', 'q' => ' Tag 2 ', 'per' => '1']), 'Saved <tag>.', true, true);
        $data = $this->lastPaneData();
        self::assertSame('titles', $data['activeSort']);
        self::assertSame('desc', $data['activeDir']);
        self::assertTrue($data['sortChanged']);
        self::assertSame('Tag 2', $data['q']);
        self::assertSame('Tag 2', $query['q']);
        self::assertTrue($data['noticeIsError']);
        self::assertTrue($data['afterAction']);
        self::assertStringContainsString('Saved &lt;tag&gt;.', $html);
        $this->pane->response(new Request('GET', '/partials/tags/view'), 'Saved.');
        $default = $this->lastPaneData();
        self::assertFalse($default['noticeIsError']);
        self::assertFalse($default['afterAction']);
        self::assertSame('tag', $default['activeSort']);
        self::assertSame('asc', $default['activeDir']);
        self::assertFalse($default['sortChanged']);
        self::assertInstanceOf(\App\Web\Query\TagPageSummary::class, $default['summary']);
        $this->pane->render(new Request('GET', '/partials/tags/view', ['dir' => 'ASC']));
        self::assertFalse($this->lastPaneData()['sortChanged']);
        $this->pane->render(new Request('GET', '/partials/tags/view', ['dir' => 'desc']));
        self::assertTrue($this->lastPaneData()['sortChanged']);
    }

    public function testEveryPaneKindKeepsItsDefaultSortAndExplicitOverride(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (12, 'sonarr-test', 'Sonarr Test', 'sonarr')"));
        foreach (['app:12' => ['titles', 'desc'], 'review' => ['titles', 'desc'], 'unlinked' => ['remote', 'asc'], 'rules' => ['name', 'asc'], 'policies' => ['name', 'asc'], 'all' => ['tag', 'asc']] as $view => [$sort, $dir]) {
            $this->pane->render(new Request('GET', '/partials/tags/view', ['view' => $view]));
            $data = $this->lastPaneData();
            self::assertArrayNotHasKey('error', $data);
            self::assertSame($sort, $data['activeSort']);
            self::assertSame($dir, $data['activeDir']);
            self::assertFalse($data['sortChanged']);
            $this->pane->render(new Request('GET', '/partials/tags/view', ['view' => $view, 'sort' => $sort, 'dir' => strtoupper($dir)]));
            self::assertFalse($this->lastPaneData()['sortChanged']);
        }
        $this->pane->render(new Request('GET', '/partials/tags/view', ['view' => 'unlinked', 'sort' => 'titles', 'dir' => 'desc']));
        self::assertSame('titles', $this->lastPaneData()['activeSort']);
        self::assertSame('desc', $this->lastPaneData()['activeDir']);
        self::assertTrue($this->lastPaneData()['sortChanged']);
        self::assertSame('tag', TagPaneIsland::defaultTagSort('all'));
        self::assertSame('asc', TagPaneIsland::defaultTagDir('all'));
    }

    public function testFirstPageClampingAndEmptyViewsKeepCanonicalState(): void
    {
        [, $query] = $this->pane->render(new Request('GET', '/partials/tags/view', ['page' => '8', 'per' => '10']));
        self::assertSame(['view' => 'all', 'per' => '10'], $query);
        [, $empty] = $this->pane->render(new Request('GET', '/partials/tags/view', ['view' => 'archived', 'page' => '3', 'per' => '1']));
        self::assertSame(['view' => 'archived', 'page' => '3', 'per' => '1'], $empty);
        self::assertSame(['view' => 'all'], TagPaneIsland::query(new Request('GET', '/', ['per' => '0'])));
    }

    public function testInvalidWorkspaceKeysNeverEnterTheRowMenu(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO ui_presets (id, kind, name, config_json, created_at, updated_at) VALUES
            (42, 'tag_workspace', 'Empty', '{\"tag_key\":\"\"}', '', ''),
            (43, 'tag_workspace', 'Number', '{\"tag_key\":42}', '', '')"));
        $this->pane->render(new Request('GET', '/partials/tags/view'));
        $data = $this->lastPaneData();
        self::assertIsArray($data['workspaces']);
        self::assertSame(['tag-2'], array_keys($data['workspaces']));
    }

    public function testFailedRowsAndSummaryRenderTheirReasonInTheRealPane(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE tag_definitions'));
        [$rows] = $this->pane->render(new Request('GET', '/partials/tags/view', ['view' => 'rules']));
        self::assertStringContainsString('callout--danger', $rows);
        self::assertSame('error', $this->lastPaneData()['kind']);
        self::assertNull($this->lastPaneData()['summary']);
        self::assertIsString($this->lastPaneData()['error']);
        self::assertNotSame('', $this->lastPaneData()['error']);
        [$summary] = $this->pane->render(new Request('GET', '/partials/tags/view'));
        self::assertStringContainsString('callout--danger', $summary);
        self::assertSame('error', $this->lastPaneData()['kind']);
    }

    public function testAnswerDefaultsKeepTheDialogOpenAndAppendCardsAfterThePane(): void
    {
        $html = $this->pane->answer(new Request('POST', '/', body: ['view' => 'all']), 'Saved.')->getBody();
        self::assertStringNotContainsString('<div id="ctx-dialog-anchor" hx-swap-oob="innerHTML"></div>', $html);
        self::assertMatchesRegularExpression('/id="ttag-pane".*id="ttag-nav".*id="ttag-apps"/s', $html);
    }
}
