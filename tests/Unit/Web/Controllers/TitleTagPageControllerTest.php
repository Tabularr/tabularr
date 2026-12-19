<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\LibraryRepository;
use App\Library\TitleTags\Sync\TagSkipRepository;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TagGroupService;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Web\Controllers\TitleTagPageController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\TagAppsIsland;
use App\Web\Presenters\TagRowMenu;
use App\Web\Query\TagPageSummaryQuery;
use App\Web\Query\TagViewQuery;
use App\Web\Security\CsrfService;
use App\Web\Services\FilterVocabularyProvider;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\MediaTableContextResolver;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\TagSyncFixture;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\TitleTagControllerState;

/**
 * {@see TitleTagPageController} over the real sync services and the real partials. The
 * layout is the one template recorded rather than rendered, because it needs the whole web
 * runtime.
 */
final class TitleTagPageControllerTest extends TestCase
{
    use TitleTagControllerState;

    private const string NOW = '2026-09-28 00:00:00';

    private SqliteConnection $db;
    private TitleTagPageController $controller;
    private TagSyncSettingsService $settings;
    /** @var list<array<mixed>> */
    private array $launched = [];
    /** @var list<array<string, mixed>> the data each layout render was given */
    private array $layouts = [];
    /** @var list<array<string, mixed>> the events published on the title tags topic */
    private array $published = [];

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $transaction = new MediaWriteTransaction($main, $logger, $factory);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(15);
        $fixture = TagSyncFixture::create($main, $logger, $factory, $transaction, $config);
        $this->settings = $fixture->settings;
        $resultHandler = new ResultHandler($logger);
        $groups = new TagGroupService(new TagGroupRepository($main, $logger, $factory), $transaction);

        $taskHandler = self::createStub(TaskHandler::class);
        $taskHandler->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launched[] = $input;

            return Result::successWithArray(['job_id' => 1]);
        });
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('token');
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listLibraries')->willReturn(Result::successWithArray([]));
        $layouts = function (array $data): void {
            /** @var array<string, mixed> $data */
            $this->layouts[] = $data;
        };
        // The layout needs the whole web runtime, so its data is recorded and the page's own
        // content stands in for it. Every other template renders for real.
        $renderer = new class (dirname(__DIR__, 4) . '/src/Web/Views', $layouts) extends ViewRenderer {
            public function __construct(string $viewsPath, private readonly \Closure $recordLayout)
            {
                parent::__construct($viewsPath);
            }

            /** @param array<string, mixed> $data */
            public function render(string $template, array $data = []): string
            {
                if ($template === 'layout.php') {
                    ($this->recordLayout)($data);
                    return is_string($data['contentHtml'] ?? null) ? $data['contentHtml'] : '';
                }

                return parent::render($template, $data);
            }
        };

        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(function (string $topic, MercureEvent $event): Result {
            $this->published[] = $event->toArray();

            return Result::successWithBool(true);
        });
        $review = $fixture->review();

        $summaryQuery = new TagPageSummaryQuery($main, $logger, $factory, $fixture->settings, $fixture->engine, $groups, $resultHandler);
        $this->controller = new TitleTagPageController(
            $summaryQuery,
            new TagViewQuery(
                $main,
                $logger,
                $factory,
                $fixture->engine,
                $fixture->settings,
                $review,
                new TagSkipRepository($main, $logger, $factory),
                $resultHandler,
                $fixture->ruleTagSends(),
            ),
            $fixture->settings,
            $taskHandler,
            new TagAppsIsland($summaryQuery, $renderer, $csrf, $resultHandler),
            $renderer,
            $csrf,
            $resultHandler,
            $logger,
            new MercureSettings(hubUrl: '', jwt: null, publisherKey: null, enabled: false),
            new FilterVocabularyProvider(
                $libraries,
                self::createStub(MediaTableContextResolver::class),
                $resultHandler,
                new MediaServerGroupVisibility(StubConnectionRegistry::empty()->providers()),
                self::createConfiguredStub(LibraryRegistry::class, ['hasMusicLibraries' => true, 'hasSeriesLibraries' => true]),
            ),
            $groups,
            $fixture->tags,
            $review,
            $publisher,
            $fixture->paneIsland($renderer, $csrf),
            $fixture->links(),
            new TaskRegistry(),
        );

        $now = self::NOW;
        // Two Sonarr connections whose remote tag ids collide, so a card reading the wrong
        // instance shows the other one's counts.
        $this->write("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'sa', 'Sonarr A', 'sonarr'), (2, 'sb', 'Sonarr B', 'sonarr'), (3, 'td', 'Tdarr', 'tdarr')");
        $this->write("INSERT INTO tag_groups (id, name, name_normalized, color, join_filters_json, created_at, updated_at)
            VALUES (1, 'Release Groups', 'release groups', 'style-slate', '[]', '{$now}', '{$now}')");
        $this->write("INSERT INTO tags (id, tag_key, label, label_normalized, group_id, is_archived, created_at, updated_at) VALUES
            (1, 'kids', 'Kids', 'kids', 1, 0, '{$now}', '{$now}'),
            (2, 'mine', 'Mine', 'mine', NULL, 0, '{$now}', '{$now}')");
        $this->write("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count) VALUES
            (1, 'sonarr', '7', 'kids', 4), (1, 'sonarr', '8', '-rawr', 2),
            (2, 'sonarr', '7', 'anime', 9), (2, 'sonarr', '8', 'dual', 1), (2, 'sonarr', '9', 'hdr', 1)");
        $this->write("INSERT INTO tag_mappings
            (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at) VALUES
            (10, 'inbound', 1, '7', 'kids', 1, 1, '{$now}', '{$now}')");
    }

    /**
     * Refused skip actions never record or remove a skip.
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidSkipActions')]
    public function testInvalidSkipActions(string $method, array $input, string $message): void
    {
        $before = $this->databaseRows($this->db);
        /** @var Response $response */
        $response = $this->controller->{$method}(new Request('POST', '/tags', body: $input + ['view' => 'all']));

        self::assertSame([200, [$message], null], [
            $response->getStatusCode(), $this->responseErrors($response), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function invalidSkipActions(): iterable
    {
        yield 'restore missing' => ['restoreSkip', [], 'Choose a connection tag.'];
        yield 'unblock missing' => ['unblockSkip', [], 'Choose a connection tag to unblock.'];
        yield 'unblock stale' => ['unblockSkip', ['connection_id' => '1', 'remote_key' => '7'], 'This connection tag is no longer unlinked.'];
        foreach (['restoreSkip', 'unblockSkip'] as $method) {
            foreach (['malformed' => 'bad', 'unknown' => '999'] as $kind => $id) {
                yield $method . ' ' . $kind => [$method, ['connection_id' => $id, 'remote_key' => '7'],
                    $id === 'bad' && $method === 'restoreSkip' ? 'Choose a connection tag.'
                        : 'Connection ' . ($id === '999' ? '999' : '0') . ' is not an enabled Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection.'];
            }
        }
    }

    /** A link removed after its confirm opens remains removed on submit, and the pane says so. */
    public function testUnlinkOfDeletedMapping(): void
    {
        $this->controller->unlinkPreview(new Request('GET', '/tags', ['connection_id' => '1', 'remote_key' => '7']));
        $this->write('DELETE FROM tag_mappings WHERE id = 10');
        $before = $this->databaseRows($this->db);
        $response = $this->controller->unlink(new Request('POST', '/tags', body: ['connection_id' => '1', 'remote_key' => '7']));

        self::assertSame([200, ['This connection tag is not linked.'], null], [
            $response->getStatusCode(), $this->responseErrors($response),
            $response->getHeaders()['HX-Retarget'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    /** Invalid connection ids answer the reason without changing links. */
    #[DataProvider('invalidUnlinkConnections')]
    public function testInvalidUnlinkConnections(string $method, mixed $id): void
    {
        $before = $this->databaseRows($this->db);
        /** @var Response $response */
        $response = $this->controller->{$method}(new Request('POST', '/tags', body: ['connection_id' => $id, 'remote_key' => '7']));

        $message = $method === 'reviewLinkDialog' ? 'This connection tag no longer waits for review.'
            : 'Connection ' . ($id === '999' ? '999' : '0') . ' is not an enabled Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection.';
        self::assertSame([$method === 'unlinkPreview' ? 404 : 200, [$message]], [
            $response->getStatusCode(), $this->responseErrors($response),
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidUnlinkConnections(): iterable
    {
        foreach (['unlinkPreview', 'unlink', 'reviewLinkDialog'] as $method) {
            foreach (['missing' => null, 'malformed' => 'bad', 'unknown' => '999'] as $kind => $id) {
                yield $method . ' ' . $kind => [$method, $id];
            }
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** Invalid selected ids return the selection error without modifying any tag. */
    #[DataProvider('invalidSelections')]
    public function testInvalidSelections(string $method, mixed $ids, string $message): void
    {
        $before = $this->databaseRows($this->db);
        /** @var Response $response */
        $response = $this->controller->{$method}(new Request('POST', '/tags', body: [
            'tag_ids' => $ids, 'view' => 'all', 'show_in_media_panel' => '1',
            'color_action' => 'set', 'color' => 'style-red', 'icon_action' => 'keep',
        ]));

        self::assertSame([200, [$message], null], [
            $response->getStatusCode(), $this->responseErrors($response), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    /** @return iterable<string, array{string, mixed, string}> */
    public static function invalidSelections(): iterable
    {
        foreach (['assignGroup', 'setAppearance', 'setPanelVisibility', 'appearanceDialog'] as $method) {
            foreach (['missing' => null, 'malformed' => 'bad', 'negative' => '-1'] as $kind => $ids) {
                yield $method . ' ' . $kind => [$method, $ids, 'Choose at least one tag.'];
            }
        }
        foreach (['missing' => null, 'malformed' => 'bad', 'negative' => '-1'] as $kind => $ids) {
            yield 'archive ' . $kind => ['setArchived', $ids, 'Choose at least one title tag.'];
        }
    }

    /** A deleted group cannot receive selected tags. */
    public function testAssignDeletedGroup(): void
    {
        $this->controller->view(new Request('GET', '/tags', ['view' => 'group:1']));
        $this->write('UPDATE tags SET group_id = NULL WHERE group_id = 1');
        $this->write('DELETE FROM tag_groups WHERE id = 1');
        $before = $this->databaseRows($this->db);
        $response = $this->controller->assignGroup($this->selection('/tags', [2], ['group_id' => '1']));

        self::assertSame([200, ['The group no longer exists.'], null], [
            $response->getStatusCode(), $this->responseErrors($response), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    /**
     * Link direction changes refuse missing, foreign and deleted mappings atomically.
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidDirections')]
    public function testInvalidDirections(array $input, string $message): void
    {
        $before = $this->databaseRows($this->db);
        $response = $this->controller->setLinkDirections(new Request('POST', '/tags', body: $input + [
            'view' => 'app:1', 'state' => 'imported', 'connection_id' => '1', 'direction' => 'bidirectional',
        ]));

        self::assertSame([200, [$message], null], [
            $response->getStatusCode(), $this->responseErrors($response), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidDirections(): iterable
    {
        yield 'wrong view' => [['view' => 'all', 'mapping_ids' => ['10']], 'Choose links from the Imported list of one connection.'];
        yield 'wrong state' => [['state' => 'skipped', 'mapping_ids' => ['10']], 'Choose links from the Imported list of one connection.'];
        yield 'no ids' => [[], 'Choose links and Pull or Both Ways.'];
        yield 'malformed id' => [['mapping_ids' => ['bad']], 'Choose links and Pull or Both Ways.'];
        yield 'direction' => [['mapping_ids' => ['10'], 'direction' => 'bad'], 'Choose links and Pull or Both Ways.'];
        yield 'unknown id' => [['mapping_ids' => ['999']], 'This link no longer exists.'];
        yield 'stale second id' => [['mapping_ids' => ['10', '999']], 'This link no longer exists.'];
        yield 'foreign id' => [['view' => 'app:2', 'connection_id' => '2', 'mapping_ids' => ['10']], 'A selected link no longer belongs to this connection. Reload and try again.'];
    }

    /**
     * Invalid review rows never create a tag, link or remembered skip.
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidReviews')]
    public function testInvalidReviews(array $input, string $message): void
    {
        $before = $this->databaseRows($this->db);
        $response = $this->controller->review(new Request('POST', '/tags', body: $input + ['view' => 'review']));

        self::assertSame([200, [$message], null], [
            $response->getStatusCode(), $this->responseErrors($response), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidReviews(): iterable
    {
        foreach ([null, 'bad', ['0:7', '1:', 'bad', []]] as $i => $rows) {
            yield 'rows ' . $i => [['rows' => $rows, 'action' => 'import'], 'No connection tag waits for review here.'];
        }
        yield 'action' => [['rows' => ['2:7'], 'action' => 'bad'], 'Choose Import or Skip.'];
        yield 'connection' => [['rows' => ['999:7'], 'action' => 'import'], 'Connection 999 is not an enabled Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection.'];
        yield 'not review' => [['rows' => ['2:7'], 'action' => 'skip'], 'The connection is not on Review.'];
    }

    /** A tag deleted after Link to opens cannot receive the remote assignment. */
    public function testReviewLinkToDeletedTag(): void
    {
        self::assertTrue($this->settings->save(2, ['mode' => 'review'])->isSuccess());
        $this->controller->reviewLinkDialog(new Request('GET', '/tags', ['connection_id' => '2', 'remote_key' => '7']));
        $this->write('DELETE FROM tags WHERE id = 2');
        $before = $this->databaseRows($this->db);
        $response = $this->controller->review(new Request('POST', '/tags', body: [
            'view' => 'review', 'rows' => ['2:7'], 'action' => 'import', 'link_to_tag_id' => '2',
        ]));

        self::assertSame([200, ['Choose a tag here that is not archived.'], '#ctx-dialog-anchor', 'innerHTML'], [
            $response->getStatusCode(), $this->responseErrors($response),
            $response->getHeaders()['HX-Retarget'] ?? null, $response->getHeaders()['HX-Reswap'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    public function testThePageRendersTheCardsTheNavAndTheRequestedPane(): void
    {
        $response = $this->controller->index(new Request('GET', '/settings/tags', ['view' => 'app:2']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('title-tags', $this->layouts[0]['activeNav'] ?? null);
        $html = $response->getBody();
        self::assertStringContainsString('id="ttag-apps"', $html);
        self::assertStringContainsString('id="ttag-nav"', $html);
        self::assertStringContainsString('id="ttag-header-sub" class="settings-header-sub">2 tags, and no connection looks for new tags', $html);
        self::assertMatchesRegularExpression('/class="section-nav-item ttag-nav-item is-off is-active"[^>]*data-view="app:2" aria-current="page"/', $html);
        self::assertSame(1, preg_match_all('/ is-active"/', $html));
        self::assertStringContainsString('id="ttag-pane" class="ttag-pane" data-view="app:2"', $html);
        // Each card counts its own instance's catalog: 1 of 2 on A, 0 of 3 on B.
        self::assertStringContainsString('1 of 2 tags', $html);
        self::assertStringContainsString('>3 tags<', $html);
        self::assertStringNotContainsString('Tdarr', $html);
    }

    public function testEveryNavItemLoadsItsPane(): void
    {
        self::assertTrue($this->settings->save(2, ['mode' => 'review'])->isSuccess());
        $nav = $this->controller->nav(new Request('GET', '/partials/tags/nav'))->getBody();
        preg_match_all('/data-view="([^"]+)"/', $nav, $matches);
        $views = $matches[1];
        self::assertSame(
            ['all', 'local', 'archived', 'app:1', 'app:2', 'review', 'unlinked', 'group:1', 'ungrouped', 'panel:shown', 'panel:hidden', 'rules', 'sets', 'policies'],
            $views,
        );

        foreach ($views as $view) {
            $pane = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => $view]))->getBody();

            self::assertStringContainsString('data-view="' . $view . '"', $pane, $view);
            self::assertStringNotContainsString('callout--danger', $pane, $view);
            self::assertStringContainsString('<input type="hidden" name="view" value="' . $view . '">', $pane, $view);
        }
    }

    public function testAppAndGroupNavItemsSortByNameBeforeTheirSpecialItems(): void
    {
        $this->write("UPDATE connections SET name = 'Zeta' WHERE id = 1");
        $this->write("UPDATE connections SET name = 'Alpha' WHERE id = 2");
        $now = self::NOW;
        $this->write("INSERT INTO tag_groups (id, name, name_normalized, color, join_filters_json, created_at, updated_at)
            VALUES (2, 'Archive groups', 'archive groups', 'style-slate', '[]', '{$now}', '{$now}')");

        $nav = $this->controller->nav(new Request('GET', '/partials/tags/nav'))->getBody();
        preg_match_all('/data-view="([^"]+)"/', $nav, $matches);

        self::assertSame(
            ['all', 'local', 'archived', 'app:2', 'app:1', 'review', 'unlinked', 'group:2', 'group:1', 'ungrouped', 'panel:shown', 'panel:hidden', 'rules', 'sets', 'policies'],
            $matches[1],
        );
    }

    public function testAPaneCarriesItsStateSoARefreshKeepsTheSortSearchAndPage(): void
    {
        $pane = $this->controller->view(new Request('GET', '/partials/tags/view', [
            'view' => 'all', 'sort' => 'tag', 'dir' => 'asc', 'q' => 'ki', 'page' => '1',
        ]))->getBody();

        self::assertStringContainsString('hx-get="/partials/tags/view" hx-include="#ttag-pane-state, #ttag-pane-search" hx-disinherit="hx-include hx-target"', $pane);
        self::assertMatchesRegularExpression(
            '/<div id="ttag-pane-state" hidden>\s*<input type="hidden" name="view" value="all">\s*<input type="hidden" name="sort" value="tag">\s*<input type="hidden" name="dir" value="asc">\s*<\/div>/',
            $pane,
        );
        self::assertStringContainsString('id="ttag-pane-search" class="search-field-input" type="search" name="q" value="ki"', $pane);
        self::assertStringContainsString('Kids', $pane);
        self::assertStringNotContainsString('Mine', $pane);
    }

    public function testASearchSwapsTheResultsAloneAndStartsOnTheFirstPage(): void
    {
        $pane = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => 'all']))->getBody();

        self::assertMatchesRegularExpression(
            '/id="ttag-pane-search"[^>]*hx-get="\/partials\/tags\/view" hx-include="#ttag-pane-state" hx-vals=\'\{"page":"1"\}\''
            . '[^>]*hx-target="#ttag-pane-results" hx-select="#ttag-pane-results" hx-swap="outerHTML"/s',
            $pane,
        );
        self::assertStringContainsString('<div id="ttag-pane-results" class="ttag-pane-results">', $pane);
    }

    /**
     * A refresh of a group's pane after the group was deleted shows Ungrouped, where its tags
     * went, and the page address follows, so the pane is never an empty view of nothing.
     */
    public function testThePaneOfADeletedGroupShowsUngroupedWhereItsTagsWent(): void
    {
        $this->write('UPDATE tags SET group_id = NULL WHERE group_id = 1');
        $this->write('DELETE FROM tag_groups WHERE id = 1');

        $response = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => 'group:1', 'sort' => 'tag', 'q' => 'k', 'page' => '2'], ['HX-Request' => 'true']));

        self::assertSame('/settings/tags?view=ungrouped&sort=tag&q=k', $response->getHeaders()['HX-Replace-Url'] ?? null);
        self::assertStringContainsString('data-view="ungrouped"', $response->getBody());
    }

    public function testAnHtmxPaneReplacesThePageUrlWithItsState(): void
    {
        $htmx = $this->controller->view(new Request('GET', '/partials/tags/view', [
            'view' => 'group:1', 'sort' => 'tag', 'dir' => 'asc', 'q' => 'k i', 'page' => '2', 'per' => '50',
        ], ['HX-Request' => 'true']));
        $plain = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => 'all']));

        self::assertSame(
            '/settings/tags?view=group%3A1&sort=tag&dir=asc&q=k%20i&page=2&per=50',
            $htmx->getHeaders()['HX-Replace-Url'] ?? null,
        );
        self::assertArrayNotHasKey('HX-Replace-Url', $plain->getHeaders());
    }

    public function testASortHeaderLoadsTheFirstPageAndReversesTheSortedColumn(): void
    {
        $pane = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => 'all', 'q' => 'i', 'page' => '2']))->getBody();

        // All tags opens on Tag, alphabetically, so its header offers the reverse. The rows
        // are in their default order, so no head shows its arrow.
        self::assertMatchesRegularExpression(
            '/<th class="data-table__fit[^"]*" aria-sort="ascending"><button type="button" class="data-table__sort"'
            . ' hx-get="\/partials\/tags\/view\?view=all&amp;q=i&amp;sort=tag&amp;dir=desc" hx-target="#ttag-pane" hx-swap="outerHTML">Tag/',
            $pane,
        );
        self::assertMatchesRegularExpression(
            '/aria-sort="none"><button type="button" class="data-table__sort" hx-get="\/partials\/tags\/view\?view=all&amp;q=i&amp;sort=linked&amp;dir=asc"/',
            $pane,
        );
        self::assertStringContainsString('sort=group&amp;dir=asc', $pane);
        self::assertStringNotContainsString('is-sorted', $pane);

        $local = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => 'local']))->getBody();
        self::assertMatchesRegularExpression('/aria-sort="ascending"><button type="button" class="data-table__sort" hx-get="[^"]*sort=tag&amp;dir=desc"/', $local);

        // Sorted another way, the sorted head shows its arrow and the others do not.
        $byTitles = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => 'all', 'sort' => 'titles', 'dir' => 'desc']))->getBody();
        self::assertMatchesRegularExpression('/aria-sort="descending"><button type="button" class="data-table__sort is-sorted" hx-get="[^"]*sort=titles&amp;dir=asc"/', $byTitles);
        self::assertSame(1, substr_count($byTitles, 'is-sorted'));
    }

    public function testTheHeadHoldsTheViewsButtonAndEveryGroupItsName(): void
    {
        $pane = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => 'all']))->getBody();

        self::assertMatchesRegularExpression('/<button type="button" class="btn ttag-views" data-ttag-views aria-expanded="false" aria-controls="ttag-nav">/', $pane);
        self::assertStringContainsString('<span class="ttag-views-label"><bdi>All tags</bdi></span>', $pane);
        self::assertMatchesRegularExpression('~<span class="ttag-group-name"><bdi>([^<]+)</bdi></span><button type="button" class="ttag-group-peek" data-help data-help-title="\\1" aria-expanded="false" aria-label="Group: \\1">[^<]+</button><span data-help-body hidden>\d+ tags? (is|are) in this group\.</span>~', $pane);
    }

    public function testATagWithManyLinksOffersTheRest(): void
    {
        for ($i = 0; $i < 9; $i++) {
            $this->write("INSERT INTO tag_mappings (connection_id, remote_key, remote_name, direction, tag_id, created_at, updated_at)
                SELECT connection_id, 'many-$i', 'many-$i', 'inbound', tag_id, created_at, updated_at FROM tag_mappings ORDER BY id LIMIT 1");
        }
        $pane = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => 'all']))->getBody();

        self::assertStringContainsString('ttag-cell-links-list is-long', $pane);
        self::assertMatchesRegularExpression('~data-ttag-more-links aria-expanded="false"\s+aria-label="Show \d+ more linked connection tags of [^"]+">\d+ More</button>~', $pane);
        self::assertStringContainsString('many-8', $pane, 'Every link is on the page, so opening the rest asks the server for nothing.');
    }

    public function testThePagerCarriesTheStateToEveryPage(): void
    {
        $pane = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => 'all', 'sort' => 'tag', 'per' => '1']))->getBody();

        self::assertStringContainsString('1–1 of 2 rows', $pane);
        self::assertStringContainsString('hx-get="/partials/tags/view?view=all&amp;sort=tag&amp;per=1&amp;page=2"', $pane);
        self::assertStringContainsString('hx-get="/partials/tags/view?view=all&amp;sort=tag" hx-include="#ttag-page-size" hx-trigger="change"', $pane);
    }

    public function testTheTagPagerOffersLargeBoundedPagesAndOnlyTheTagStartsDrag(): void
    {
        $pane = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => 'all']))->getBody();

        self::assertStringContainsString('&quot;value&quot;:&quot;250&quot;', $pane);
        self::assertStringContainsString('&quot;value&quot;:&quot;500&quot;', $pane);
        self::assertStringNotContainsString('&quot;value&quot;:&quot;All&quot;', $pane);
        self::assertMatchesRegularExpression('/<tr data-tag-id="1"[^>]*>/', $pane);
        self::assertDoesNotMatchRegularExpression('/<tr data-tag-id="1"[^>]*draggable=/', $pane);
        self::assertMatchesRegularExpression('/<button type="button" class="ttag-tag-open"[^>]*draggable="true" data-ttag-drag/', $pane);
    }

    public function testAPagePastTheEndShowsTheLastPage(): void
    {
        $response = $this->controller->view(new Request('GET', '/partials/tags/view', [
            'view' => 'all', 'sort' => 'tag', 'dir' => 'asc', 'per' => '1', 'page' => '5',
        ], ['HX-Request' => 'true']));

        self::assertStringContainsString('2–2 of 2 rows', $response->getBody());
        self::assertStringContainsString('Mine', $response->getBody());
        self::assertStringContainsString('<input type="hidden" name="page" value="2">', $response->getBody());
        self::assertSame('/settings/tags?view=all&sort=tag&dir=asc&per=1&page=2', $response->getHeaders()['HX-Replace-Url'] ?? null);
    }

    /**
     * Every view that lists tags drags each tag onto a group by the tag's own id. A connection's
     * row keeps its link's id in `data-tag-id`, so its chip names the tag, and a row with no tag
     * here carries no handle.
     */
    public function testEveryViewThatListsTagsDragsEachTagByItsOwnId(): void
    {
        $dragged = static function (string $pane): array {
            preg_match_all('/data-ttag-drag="(\d+)"/', $pane, $ids);

            return $ids[1];
        };
        foreach (['all' => ['1', '2'], 'group:1' => ['1'], 'ungrouped' => ['2'], 'local' => ['2'], 'panel:shown' => ['1', '2']] as $view => $tags) {
            self::assertSame($tags, $dragged($this->pane(['view' => $view])), $view);
        }
        $this->write("UPDATE tags SET is_archived = 1, archive_kind = 'user' WHERE id = 2");
        self::assertSame(['2'], $dragged($this->pane(['view' => 'archived'])), 'archived');

        $imported = $this->pane(['view' => 'app:1']);
        self::assertSame(['1'], $dragged($imported));
        self::assertMatchesRegularExpression('/<tr data-tag-id="10"[^>]*>.*?<span class="title-tag-chip"[^>]* draggable="true" data-ttag-drag="1"/s', $imported);

        $all = $this->pane(['view' => 'app:1', 'state' => 'all']);
        self::assertStringContainsString('-rawr', $all);
        self::assertSame(['1'], $dragged($all), 'only the row linked to a tag here drags');
        self::assertSame([], $dragged($this->pane(['view' => 'app:1', 'state' => 'skipped'])));
    }

    public function testOnlyAllTagsAGroupAndUngroupedCarryTheSelectionAndTheBulkBar(): void
    {
        $this->write("UPDATE tags SET is_archived = 1, archive_kind = 'user' WHERE id = 2");
        foreach (['all' => true, 'group:1' => true, 'ungrouped' => false, 'local' => false, 'archived' => false] as $view => $hasRows) {
            $pane = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => $view]))->getBody();
            $selectable = in_array($view, ['all', 'group:1', 'ungrouped'], true) && $hasRows;

            self::assertSame($selectable, str_contains($pane, 'data-ttag-select name="tag_ids[]"'), $view);
            self::assertSame($selectable, str_contains($pane, 'data-ttag-bulk>'), $view);
        }
    }

    public function testSetGroupSetsTheSelectedTagsAndAnswersWithTheClearedPane(): void
    {
        $response = $this->controller->assignGroup($this->selection('/ui/tags/groups/assign', [1, 2], ['group_id' => '1'], [
            'view' => 'group:1', 'sort' => 'tag', 'dir' => 'asc',
        ]));

        self::assertSame('1,1', $this->scalar('SELECT group_concat(COALESCE(group_id, 0)) FROM tags ORDER BY id'));
        $html = $response->getBody();
        self::assertStringContainsString('1&nbsp;tag is now in Release Groups.', $html);
        self::assertStringContainsString('data-view="group:1" data-selection="clear"', $html);
        self::assertStringContainsString('Mine', $html, 'the pane is the group the action was taken on');
        self::assertStringContainsString('<input type="hidden" name="sort" value="tag">', $html);
        self::assertSame('{"ttag-tags-changed":null}', $response->getHeaders()['HX-Trigger'] ?? null);
        self::assertSame('/settings/tags?view=group%3A1&sort=tag&dir=asc', $response->getHeaders()['HX-Replace-Url'] ?? null);
        self::assertStringContainsString('id="ttag-header-sub" class="settings-header-sub" hx-swap-oob="true">2 tags', $html);
        self::assertCount(1, $this->published);

        $none = $this->controller->assignGroup($this->selection('/ui/tags/groups/assign', [1, 2], ['group_id' => '']));
        self::assertStringContainsString('2&nbsp;tags are now in no group.', $none->getBody());
        self::assertSame('0,0', $this->scalar('SELECT group_concat(COALESCE(group_id, 0)) FROM tags ORDER BY id'));

        $already = $this->controller->assignGroup($this->selection('/ui/tags/groups/assign', [1], ['group_id' => '']));
        self::assertStringContainsString('The tag was already in no group.', $already->getBody());
    }

    /**
     * A tag dragged onto the group it is in already was never selected, so the answer speaks of the
     * tag or the tags that were moved, counted, and a group's name of any characters reads as written.
     */
    public function testATagDroppedOnItsOwnGroupIsNamedAsOneTagAndTheGroupNameIsEscaped(): void
    {
        $this->write("UPDATE tag_groups SET name = '<b>Groups & \"More\"</b>' WHERE id = 1");
        $this->controller->assignGroup($this->selection('/ui/tags/groups/assign', [1, 2], ['group_id' => '1']));

        $one = $this->controller->assignGroup($this->selection('/ui/tags/groups/assign', [1], ['group_id' => '1']))->getBody();
        self::assertStringContainsString('The tag was already in &lt;b&gt;Groups &amp; &quot;More&quot;&lt;/b&gt;.', $one);
        self::assertStringNotContainsString('<b>Groups', $one);
        self::assertStringNotContainsString('selected', $one);

        $two = $this->controller->assignGroup($this->selection('/ui/tags/groups/assign', [1, 2], ['group_id' => '1']))->getBody();
        self::assertStringContainsString('The 2&nbsp;tags were already in &lt;b&gt;Groups &amp; &quot;More&quot;&lt;/b&gt;.', $two);
    }

    public function testSetAppearanceMovesTagsBetweenPanelViewsAndKeepsPostedChoicesOnError(): void
    {
        $all = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => 'all']))->getBody();
        self::assertStringNotContainsString('data-ttag-panel-visibility', $all);
        $dialog = $this->controller->appearanceDialog($this->selection('/partials/tags/appearance', [2], []))->getBody();
        self::assertStringContainsString('ttag-appearance-panel-action', $dialog);
        self::assertStringContainsString('Keep Current', $dialog);
        self::assertStringContainsString('<input type="hidden" name="color" value="" data-ttag-editor-color>', $dialog);
        self::assertStringNotContainsString('ttag-swatch is-selected', $dialog);

        $response = $this->controller->setAppearance($this->selection('/ui/tags/appearance', [2], [
            'color_action' => 'keep', 'icon_action' => 'keep', 'panel_action' => 'hidden',
        ], ['view' => 'panel:shown']));
        self::assertSame(0, $this->scalarInt('SELECT show_in_media_panel FROM tags WHERE id = 2'));
        self::assertStringContainsString('data-view="panel:shown" data-selection="clear"', $response->getBody());
        self::assertStringNotContainsString('<tr data-tag-id="2"', $response->getBody());
        self::assertStringContainsString('id="ctx-dialog-anchor" hx-swap-oob="innerHTML"', $response->getBody());
        self::assertSame('{"ttag-tags-changed":null}', $response->getHeaders()['HX-Trigger'] ?? null);
        $hidden = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => 'panel:hidden']))->getBody();
        self::assertStringContainsString('<tr data-tag-id="2"', $hidden);
        self::assertStringContainsString('data-ttag-appearance', $hidden);

        $invalid = $this->controller->setAppearance($this->selection('/ui/tags/appearance', [2], [
            'color_action' => 'set', 'color' => 'invalid', 'icon_action' => 'keep', 'panel_action' => 'shown',
        ]));
        self::assertSame('#ctx-dialog-anchor', $invalid->getHeaders()['HX-Retarget'] ?? null);
        self::assertStringContainsString('&quot;value&quot;:&quot;shown&quot;', $invalid->getBody());
        self::assertSame(0, $this->scalarInt('SELECT show_in_media_panel FROM tags WHERE id = 2'));
    }

    public function testBulkPanelVisibilitySavesAndPublishesTheCatalogChange(): void
    {
        $response = $this->controller->setPanelVisibility($this->selection('/ui/tags/panel-visibility', [2], ['show_in_media_panel' => '0']));
        self::assertSame(0, $this->scalarInt('SELECT show_in_media_panel FROM tags WHERE id = 2'));
        self::assertStringContainsString('Hidden in panel', $response->getBody());
        self::assertStringContainsString('data-selection="clear"', $response->getBody());
        self::assertSame('{"ttag-tags-changed":null}', $response->getHeaders()['HX-Trigger'] ?? null);
        self::assertCount(1, $this->published);

        $invalid = $this->controller->setPanelVisibility($this->selection('/ui/tags/panel-visibility', [2], ['show_in_media_panel' => 'invalid']));
        self::assertStringContainsString('Choose <span class="option-name">Shown</span> or <span class="option-name">Hidden</span>', $invalid->getBody());
        self::assertSame(0, $this->scalarInt('SELECT show_in_media_panel FROM tags WHERE id = 2'));
        self::assertCount(1, $this->published);
    }

    public function testArchiveAndRestoreAnswerWithThePaneAndTheArchivedViewSaysWhy(): void
    {
        $this->write("UPDATE tags SET is_archived = 1, archived_at = '2026-09-20 10:00:00', archive_kind = 'remote_deleted', archive_connection_id = 2 WHERE id = 1");

        $archive = $this->controller->setArchived($this->selection('/ui/tags/archive-many', [2], ['archived' => '1']));

        self::assertStringContainsString('1&nbsp;tag archived.', $archive->getBody());
        self::assertSame('{"ttag-tags-changed":null}', $archive->getHeaders()['HX-Trigger'] ?? null);
        self::assertSame('1:user', $this->scalar('SELECT is_archived || \':\' || archive_kind FROM tags WHERE id = 2'));

        $archived = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => 'archived']))->getBody();
        self::assertMatchesRegularExpression('/<span class="ttag-archive-why">\s*<span class="settings-mark[^"]*"[^>]*><span class="logo settings-mark__logo" data-logo="sonarr"[^>]*><\/span><\/span>\s*Deleted in <bdi>Sonarr B<\/bdi>/', $archived);
        self::assertStringContainsString('Archived by you', $archived);
        self::assertStringNotContainsString('data-ttag-select name=', $archived);
        self::assertMatchesRegularExpression('/hx-post="\/ui\/tags\/archive-many" hx-vals="\{&quot;archived&quot;:&quot;0&quot;,&quot;tag_ids\[\]&quot;:&quot;1&quot;\}"/', $archived);

        $restore = $this->controller->setArchived($this->selection('/ui/tags/archive-many', [1], ['archived' => '0'], ['view' => 'archived']));
        self::assertStringContainsString('1&nbsp;tag restored.', $restore->getBody());
        self::assertSame('0:-', $this->scalar('SELECT is_archived || \':\' || COALESCE(archive_kind, \'-\') FROM tags WHERE id = 1'));
        self::assertStringNotContainsString('Deleted in Sonarr B', $restore->getBody());
    }

    public function testASelectionActionWithNoTagIsRefusedInThePane(): void
    {
        $response = $this->controller->setArchived($this->selection('/ui/tags/archive-many', [], ['archived' => '1']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('callout--danger', $response->getBody());
        self::assertStringContainsString('Choose at least one title tag.', $response->getBody());
        self::assertStringNotContainsString('data-selection="clear"', $response->getBody());
        self::assertArrayNotHasKey('HX-Trigger', $response->getHeaders());
        self::assertSame([], $this->published);
    }

    public function testAGroupPaneWordsItsJoinFilters(): void
    {
        $this->write("UPDATE tag_groups SET join_filters_json = '[{\"field\":\"name\",\"operator\":\"starts_with\",\"value\":\"-\"}]' WHERE id = 1");

        $pane = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => 'group:1']))->getBody();

        self::assertStringContainsString(
            '<p class="ttag-pane-sub">1 tag, and new tags whose name starts with <code class="code-token">-</code> join this group</p>',
            $pane,
        );
        self::assertStringContainsString('placeholder="Find a tag in this group"', $pane);
    }

    public function testAnUnknownViewRendersAnErrorPane(): void
    {
        $pane = $this->controller->view(new Request('GET', '/partials/tags/view', ['view' => 'bogus']))->getBody();

        self::assertStringContainsString('callout--danger', $pane);
        self::assertStringContainsString('Choose a tag view.', $pane);
    }

    public function testTheReviewBadgeAndTheCardCountTheWaitingTagsOfEachReviewConnection(): void
    {
        self::assertTrue($this->settings->save(2, ['mode' => 'review'])->isSuccess());

        $nav = $this->controller->nav(new Request('GET', '/partials/tags/nav'))->getBody();
        $apps = $this->controller->apps(new Request('GET', '/partials/tags/apps'))->getBody();

        self::assertMatchesRegularExpression('/<span class="badge badge--sm badge--info"[^>]*>3<\/span>/', $nav);
        self::assertStringContainsString('>3 waiting</a>', $apps);
    }

    public function testSyncNowQueuesTheReconcileOfThatConnectionAlone(): void
    {
        $response = $this->controller->runSync(new Request('POST', '/ui/tags/sync/2/run', routeParams: ['connectionId' => '2']));

        self::assertSame([[
            'task_key' => TaskKeys::of(SyncTitleTagsSystemTask::class),
            'trigger_source' => 'manual',
            'options' => ['connection_ids' => [2]],
        ]], $this->launched);
        self::assertMatchesRegularExpression('/data-connection-id="2">.*?Sync queued/s', $response->getBody());
    }

    public function testSyncNowRefusesAConnectionThatSyncsNoTags(): void
    {
        $response = $this->controller->runSync(new Request('POST', '/ui/tags/sync/3/run', routeParams: ['connectionId' => '3']));

        self::assertSame([], $this->launched);
        self::assertStringNotContainsString('Sync queued', $response->getBody());
    }

    public function testAnAppPaneCountsEachStateAndOffersEachRowItsAction(): void
    {
        $this->filterDashes(1);

        $imported = $this->pane(['view' => 'app:1']);
        $skipped = $this->pane(['view' => 'app:1', 'state' => 'skipped']);

        foreach ([$imported, $skipped] as $pane) {
            self::assertMatchesRegularExpression('/Imported <span class="ttag-state-count">1<\/span>/', $pane);
            self::assertMatchesRegularExpression('/Skipped <span class="ttag-state-count">1<\/span>/', $pane);
            self::assertMatchesRegularExpression('/All <span class="ttag-state-count">2<\/span>/', $pane);
        }
        self::assertStringContainsString(
            'data-mapping-id="10" data-connection-id="1" data-remote-key="7"',
            $imported,
        );
        self::assertStringContainsString('Filter 1: name starts with <code class="code-token">-</code>', $skipped);
        self::assertMatchesRegularExpression('/hx-post="\/ui\/tags\/skips\/restore"[^>]*remote_key&quot;:&quot;8&quot;[^>]*>.*? Import<\/button>/', $skipped);
        self::assertStringNotContainsString('Sync is off', $imported);
    }

    public function testAnOffAppPaneOffersToTurnItOnAboveItsRows(): void
    {
        $pane = $this->pane(['view' => 'app:2', 'state' => 'all']);

        self::assertStringContainsString('New tags are not imported from <bdi>Sonarr B</bdi>.', $pane);
        self::assertStringContainsString('3&nbsp;tags in Sonarr B, none linked here.', $pane);
        self::assertStringContainsString('hx-post="/ui/tags/sync/2/mode"', $pane);
        self::assertStringContainsString('Not imported, sync is off', $pane);
    }

    public function testAnImportedRowShowsItsGroupInTheGroupsColor(): void
    {
        $pane = $this->pane(['view' => 'app:1']);

        self::assertMatchesRegularExpression(
            '/<span class="ttag-group-ref"><span class="ttag-group-dot" style="--ttag-group-color:var\(--style-slate\)" aria-hidden="true"><\/span><span class="ttag-group-name" title="Release Groups" data-title-value><bdi>Release Groups<\/bdi><\/span><\/span>/',
            $pane,
        );
    }

    /** The Off card already says nothing is linked, so the empty Imported list adds no line of its own. */
    public function testAnOffAppPaneWithNothingLinkedLeavesTheEmptyLineToItsCard(): void
    {
        $imported = $this->pane(['view' => 'app:2']);
        $searched = $this->pane(['view' => 'app:2', 'q' => 'nothing-by-this-name']);

        self::assertStringContainsString('3&nbsp;tags in Sonarr B, none linked here.', $imported);
        self::assertStringNotContainsString('No Sonarr tag is linked here yet.', $imported);
        self::assertStringContainsString('No Sonarr tag matches the search.', $searched);
    }

    public function testAPlexPaneFindsLabels(): void
    {
        $this->write("INSERT INTO connections (id, config_key, name, type) VALUES (4, 'pm', 'Plex Main', 'plex')");

        $pane = $this->pane(['view' => 'app:4']);

        self::assertStringContainsString('placeholder="Find a Plex label"', $pane);
        self::assertStringContainsString('0&nbsp;labels in Plex Main, none linked here.', $pane);
    }

    /**
     * A second click on a card aborts the first request, whose answer would replace the card the
     * second click came from and leave htmx no element to place that answer by.
     */
    public function testEveryControlThatAnswersWithTheCardsSyncsOnThemWithReplace(): void
    {
        $html = $this->controller->index(new Request('GET', '/settings/tags', ['view' => 'app:2']))->getBody();

        $targets = preg_match_all('/<button[^>]*hx-target="#ttag-apps"[^>]*>/', $html, $buttons);
        self::assertGreaterThan(6, $targets, 'the cards, the Off card and Sync now all answer with the cards');
        foreach ($buttons[0] as $button) {
            self::assertStringContainsString('hx-sync="#ttag-apps:replace"', $button);
        }
    }

    public function testTheSortHeadersSwitchAndPagerKeepThePaneQuery(): void
    {
        $pane = $this->pane(['view' => 'app:2', 'state' => 'all', 'sort' => 'remote', 'dir' => 'asc', 'per' => '1', 'page' => '2']);

        self::assertStringContainsString('<th class="data-table__fit data-table__stack-head" aria-sort="ascending">', $pane);
        self::assertStringContainsString('hx-get="/partials/tags/view?view=app%3A2&amp;sort=remote&amp;dir=desc&amp;state=all&amp;per=1"', $pane);
        self::assertStringContainsString('hx-get="/partials/tags/view?view=app%3A2&amp;sort=remote&amp;dir=asc&amp;per=1"', $pane);
        self::assertStringContainsString('hx-get="/partials/tags/view?view=app%3A2&amp;sort=remote&amp;dir=asc&amp;state=all&amp;per=1&amp;page=3"', $pane);
        self::assertStringContainsString('><bdi>dual</bdi></code>', $pane);
        self::assertStringNotContainsString('>anime</code>', $pane);
    }

    public function testTheUnlinkConfirmCountsWhatGoesAndOffersTheRemoteClearOnlyToAPushingLink(): void
    {
        $this->pulledTitles(2);

        $confirm = $this->unlinkConfirm('1');
        self::assertSame('Unlink from Sonarr A', $confirm['title'] ?? null);
        self::assertSame(NameMark::fromStars('The next sync leaves “kids” out until you restore it under Sonarr A → *Skipped*.'), $confirm['detail'] ?? null);
        self::assertSame(['unlink-tag', null], [$confirm['helpDialog'] ?? null, $confirm['checkbox'] ?? null]);

        $this->write("UPDATE tag_mappings SET direction = 'bidirectional' WHERE id = 10");
        $pushing = $this->unlinkConfirm('1');
        self::assertIsArray($pushing['checkbox'] ?? null);
        self::assertSame('Also remove it from the titles in Sonarr', $pushing['checkbox']['label'] ?? null);

        $gone = $this->controller->unlinkPreview(new Request('GET', '/ui/tags/unlink-preview', [
            'connection_id' => '2', 'remote_key' => '7',
        ]));
        self::assertSame([404, ['This connection tag is not linked.']], [$gone->getStatusCode(), $this->responseErrors($gone)]);
    }

    /**
     * Unlinking leaves the titles their tags (decision 4 A), so the confirm says only that the link
     * is skipped, however many titles the link turned the tag on for.
     */
    public function testTheUnlinkConfirmSaysTheSameWhateverTheLinkTurnedOn(): void
    {
        $none = $this->unlinkConfirm('1');
        $this->pulledTitles(1);

        self::assertSame($none, $this->unlinkConfirm('1'));
        self::assertSame('Kids stays on its titles here, with its other links.', $none['message'] ?? null);
    }

    /** @return array<array-key, mixed> the confirm options the unlink preview answers */
    private function unlinkConfirm(string $connectionId): array
    {
        $response = $this->controller->unlinkPreview(new Request('GET', '/ui/tags/unlink-preview', [
            'connection_id' => $connectionId, 'remote_key' => '7',
        ]));
        self::assertSame(200, $response->getStatusCode());
        $confirm = Json::decodeArrayOrEmpty($response->getBody())['confirm'] ?? null;
        self::assertIsArray($confirm);

        return $confirm;
    }

    public function testUnlinkAnswersWithThePaneAndTheNavAndCardsOutOfBand(): void
    {
        $this->pulledTitles(2);

        $response = $this->controller->unlink(new Request('POST', '/ui/tags/links/unlink', body: [
            'connection_id' => '1', 'remote_key' => '7', 'view' => 'app:1', 'state' => 'all',
        ]));

        $html = $response->getBody();
        self::assertArrayNotHasKey('HX-Retarget', $response->getHeaders());
        self::assertMatchesRegularExpression('/callout--success[^"]* ttag-pane-notice" role="status">.*?<span>Connection tag unlinked\.<\/span>/s', $html);
        self::assertStringContainsString('id="ttag-pane" class="ttag-pane" data-view="app:1"', $html);
        self::assertStringContainsString('Unlinked by you', $html);
        self::assertMatchesRegularExpression('/data-view="unlinked"[^>]*>.*?Unlinked<\/span><span class="ttag-nav-count">1<\/span>/s', $html);
        self::assertStringContainsString('<nav id="ttag-nav" class="ttag-nav" aria-label="Tag views" hx-swap-oob="true"', $html);
        self::assertStringContainsString('<div id="ttag-apps" class="ttag-apps" hx-swap-oob="true"', $html);
        // Sonarr A is Off and links nothing now, so its card counts its catalog alone.
        self::assertStringContainsString('<span class="ttag-sync-app-count">2 tags</span>', $html);
        self::assertStringContainsString('<div id="ctx-dialog-anchor" hx-swap-oob="innerHTML"></div>', $html);
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        // Unlinking leaves the titles their tags (decision 4 A).
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM media_title_tags'));
        self::assertSame(1, $this->scalarInt("SELECT COUNT(*) FROM tag_remote_skips WHERE skip_kind = 'unlinked'"));
        self::assertSame([['media_title_ids' => [], 'catalog_changed' => true]], $this->publishedPayloads());
    }

    public function testARefusedUnlinkAnswersThePaneWithItsReason(): void
    {
        $response = $this->controller->unlink(new Request('POST', '/ui/tags/links/unlink', body: [
            'connection_id' => '1', 'remote_key' => '7', 'clear_remote' => '1', 'view' => 'app:1',
        ]));

        self::assertArrayNotHasKey('HX-Retarget', $response->getHeaders());
        self::assertSame(['Only a link that pushes to the linked connection can clear its remote tags.'], $this->responseErrors($response));
        self::assertStringContainsString('id="ttag-pane" class="ttag-pane" data-view="app:1"', $response->getBody());
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame([], $this->published);
    }

    public function testReviewImportsSkipsAndImportsAllOnePaneAtATime(): void
    {
        self::assertTrue($this->settings->save(2, ['mode' => 'review'])->isSuccess());

        $imported = $this->reviewPost(['action' => 'import', 'rows' => ['2:7'], 'view' => 'review']);
        self::assertStringContainsString('anime is linked to the new tag anime.', $imported);
        self::assertMatchesRegularExpression('/<span class="badge badge--sm badge--info"[^>]*>2<\/span>/', $imported);
        self::assertStringContainsString('>2 waiting</a>', $imported);

        $skipped = $this->reviewPost(['action' => 'skip', 'rows' => ['2:8'], 'view' => 'review']);
        self::assertStringContainsString('1&nbsp;connection tag skipped. The&nbsp;sync leaves it out until you restore it.', $skipped);
        self::assertSame(1, $this->scalarInt("SELECT COUNT(*) FROM tag_remote_skips WHERE skip_kind = 'skipped'"));

        $all = $this->reviewPost(['action' => 'import', 'all' => '1', 'view' => 'review']);
        self::assertStringContainsString('hdr is linked to the new tag hdr.', $all);
        self::assertStringContainsString('No connection tag waits for review.', $all);
        self::assertSame(['7', '9'], $this->column("SELECT remote_key FROM tag_mappings WHERE connection_id = 2 ORDER BY remote_key"));
        self::assertCount(2, $this->published);
    }

    public function testImportAllActsOnlyOnTheRowsTheSwitchAndSearchList(): void
    {
        self::assertTrue($this->settings->save(1, ['mode' => 'review'])->isSuccess());
        self::assertTrue($this->settings->save(2, ['mode' => 'review'])->isSuccess());

        $pane = $this->pane(['view' => 'review']);
        self::assertMatchesRegularExpression('/All <span class="ttag-state-count">4<\/span>/', $pane);
        self::assertMatchesRegularExpression('/<bdi>Sonarr A<\/bdi> <span class="ttag-state-count">1<\/span>/', $pane);
        self::assertMatchesRegularExpression('/<bdi>Sonarr B<\/bdi> <span class="ttag-state-count">3<\/span>/', $pane);

        $html = $this->reviewPost(['action' => 'import', 'all' => '1', 'view' => 'review', 'app' => '2', 'q' => 'd']);

        self::assertStringContainsString('2&nbsp;connection tags imported, 2&nbsp;as new tags.', $html);
        self::assertSame(['8', '9'], $this->column('SELECT remote_key FROM tag_mappings WHERE connection_id = 2 ORDER BY remote_key'));
        self::assertSame(['7'], $this->column('SELECT remote_key FROM tag_mappings WHERE connection_id = 1'));
        self::assertStringContainsString('data-view="review"', $html);
        self::assertStringContainsString('hx-get="/partials/tags/view?view=review&amp;q=d&amp;app=2"', $html);
    }

    /**
     * Once the chosen connection has no row left, its switch stays chosen with 0, and the list says
     * that no tag of that connection waits, rather than that none waits while another connection's do.
     */
    public function testTheChosenConnectionStaysChosenOnceItsLastRowIsImported(): void
    {
        self::assertTrue($this->settings->save(1, ['mode' => 'review'])->isSuccess());
        self::assertTrue($this->settings->save(2, ['mode' => 'review'])->isSuccess());

        $html = $this->reviewPost(['action' => 'import', 'all' => '1', 'view' => 'review', 'app' => '1']);

        self::assertMatchesRegularExpression('/All <span class="ttag-state-count">3<\/span>/', $html);
        self::assertMatchesRegularExpression('/aria-pressed="true"[^>]*><bdi>Sonarr A<\/bdi> <span class="ttag-state-count">0<\/span>/', $html);
        self::assertStringContainsString('No tag of <bdi>Sonarr A</bdi> waits for review.', $html);
        self::assertStringNotContainsString('No connection tag waits for review.', $html);
    }

    public function testLinkToOffersEveryTagAndLinksTheRowToTheChosenOne(): void
    {
        self::assertTrue($this->settings->save(2, ['mode' => 'review'])->isSuccess());

        $dialog = $this->controller->reviewLinkDialog(new Request('GET', '/partials/tags/review/link', [
            'connection_id' => '2', 'remote_key' => '7', 'view' => 'review',
        ]))->getBody();
        self::assertStringContainsString('Link <bdi>anime</bdi>', $dialog);
        self::assertStringContainsString('Every title that carries <bdi>anime</bdi> in <bdi>Sonarr B</bdi> gets this tag.', $dialog, 'Each name in the sentence keeps its own direction.');
        self::assertStringContainsString('name="rows[]" value="2:7"', $dialog);
        self::assertStringContainsString('&quot;label&quot;:&quot;Kids&quot;', $dialog);
        self::assertStringContainsString('&quot;label&quot;:&quot;Mine&quot;', $dialog);

        $refused = $this->controller->review(new Request('POST', '/ui/tags/review', body: [
            'action' => 'import', 'rows' => ['2:7'], 'link_to_tag_id' => '99', 'view' => 'review',
        ]));
        self::assertSame('#ctx-dialog-anchor', $refused->getHeaders()['HX-Retarget'] ?? null);
        self::assertStringContainsString('Choose a tag here that is not archived.', $refused->getBody());

        $linked = $this->reviewPost(['action' => 'import', 'rows' => ['2:7'], 'link_to_tag_id' => '2', 'view' => 'review']);
        self::assertStringContainsString('anime is linked to Mine.', $linked);
        self::assertStringContainsString('<div id="ctx-dialog-anchor" hx-swap-oob="innerHTML"></div>', $linked);
        self::assertSame(['2'], $this->column("SELECT tag_id FROM tag_mappings WHERE connection_id = 2 AND remote_key = '7'"));
    }

    public function testRestoreBringsASkippedTagInOnTheSpot(): void
    {
        $this->filterDashes(1);

        $response = $this->controller->restoreSkip(new Request('POST', '/ui/tags/skips/restore', body: [
            'connection_id' => '1', 'remote_key' => '8', 'view' => 'app:1', 'state' => 'skipped',
        ]));

        $html = $response->getBody();
        self::assertStringContainsString('-rawr is linked to the new tag -rawr.', $html);
        self::assertStringContainsString('The sync leaves no Sonarr tag out.', $html);
        self::assertSame(['7', '8'], $this->column('SELECT remote_key FROM tag_mappings WHERE connection_id = 1 ORDER BY remote_key'));

        $again = $this->controller->restoreSkip(new Request('POST', '/ui/tags/skips/restore', body: [
            'connection_id' => '1', 'remote_key' => '8', 'view' => 'app:1', 'state' => 'skipped',
        ]))->getBody();
        self::assertMatchesRegularExpression('/callout--danger[^"]* ttag-pane-notice".*?<span>The connection tag &quot;8&quot; is already linked\.<\/span>/s', $again);
        self::assertStringNotContainsString('hx-swap-oob', $again);
    }

    public function testUnlinkedPaneRemovesTheBlockWithoutImportingImmediately(): void
    {
        $this->write("INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at)
            VALUES (2, '7', 'unlinked', '" . self::NOW . "')");

        $pane = $this->pane(['view' => 'unlinked']);
        self::assertStringContainsString('data-view="unlinked"', $pane);
        self::assertStringContainsString('><bdi>Unlinked</bdi></h2>', $pane);
        self::assertStringContainsString('><bdi>anime</bdi></code>', $pane);
        self::assertStringContainsString('Remove Block', $pane);
        self::assertStringContainsString('hx-post="/ui/tags/skips/unblock"', $pane);

        $response = $this->controller->unblockSkip(new Request('POST', '/ui/tags/skips/unblock', body: [
            'connection_id' => '2', 'remote_key' => '7', 'view' => 'unlinked',
        ]));
        self::assertStringContainsString('Import block removed.', $response->getBody());
        self::assertStringContainsString('No connection tags are unlinked.', $response->getBody());
        self::assertStringContainsString('data-view="unlinked"', $response->getBody());
        self::assertMatchesRegularExpression('/data-view="unlinked"[^>]*>.*?Unlinked<\/span><span class="ttag-nav-count">0<\/span>/s', $response->getBody());
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_remote_skips'));
        self::assertSame(0, $this->scalarInt("SELECT COUNT(*) FROM tag_mappings WHERE connection_id = 2"));
        self::assertStringContainsString('><bdi>anime</bdi></code>', $this->pane(['view' => 'app:2', 'state' => 'all']));

        $again = $this->controller->unblockSkip(new Request('POST', '/ui/tags/skips/unblock', body: [
            'connection_id' => '2', 'remote_key' => '7', 'view' => 'unlinked',
        ]));
        self::assertStringContainsString('This connection tag is no longer unlinked.', $again->getBody());

        $this->write("INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at)
            VALUES (2, '7', 'skipped', '" . self::NOW . "')");
        $notUnlinked = $this->controller->unblockSkip(new Request('POST', '/ui/tags/skips/unblock', body: [
            'connection_id' => '2', 'remote_key' => '7', 'view' => 'unlinked',
        ]));
        self::assertStringContainsString('This connection tag is no longer unlinked.', $notUnlinked->getBody());
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM tag_remote_skips'));
    }


    public function testTheReviewPaneListsAFailingConnectionAsARowAboveTheRest(): void
    {
        $failed = \App\Web\Query\TagViewRemoteRow::failed(4, 'Plex Main', 'plex', 'The label catalog could not be read.');
        $html = (new \Tests\Support\Web\CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/tags/pane.php', [
            'view' => 'review',
            'kind' => 'review',
            'rows' => new \App\Web\Query\TagViewPage([], 0, 1, 25, ['all' => 0], [$failed]),
            'summary' => null,
        ]);

        self::assertMatchesRegularExpression('/<tr class="ttag-row--error">.*Plex Main.*role="alert">Could not list its tags\. The label catalog could not be read\./s', $html);
        self::assertStringNotContainsString('No connection tag waits for review.', $html);
    }

    /** Leaves Sonarr A's tags that start with a dash out, and syncs the rest automatically. */
    private function filterDashes(int $connectionId): void
    {
        $saved = $this->settings->save($connectionId, [
            'mode' => 'automatic',
            'scope' => 'except',
            'filters' => [['field' => 'name', 'operator' => 'starts_with', 'value' => '-']],
        ]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
    }

    /** Gives link 10 the assignments its pull would have written on `$count` titles. */
    private function pulledTitles(int $count): void
    {
        $now = self::NOW;
        for ($id = 1; $id <= $count; $id++) {
            $this->write("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                VALUES ({$id}, 'T{$id}', 't{$id}', '/t{$id}', 'series', '{$now}', '{$now}')");
            $this->write("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
                VALUES ({$id}, 1, 'connection', COALESCE((SELECT CAST(connection_id AS TEXT) FROM tag_mappings WHERE id = 10), ''), '{$now}')");
        }
    }

    /** The Imported list shows each link's direction, and its rows check the tag and the link at once. */
    public function testTheImportedListShowsEachLinksDirection(): void
    {
        $this->secondLink();

        $pane = $this->pane(['view' => 'app:1']);

        self::assertMatchesRegularExpression('/<th class="data-table__fit[^"]*"[^>]*>.*?Direction.*?<\/th>/s', $pane);
        self::assertMatchesRegularExpression('/<tr data-tag-id="10"[^>]*>.*?<td class="data-table__fit ttag-link-dir" data-label="Direction">Pull<\/td>/s', $pane);
        self::assertMatchesRegularExpression('/<tr data-tag-id="11"[^>]*>.*?<td class="data-table__fit ttag-link-dir" data-label="Direction">Both Ways<\/td>/s', $pane);
        self::assertStringContainsString('data-ttag-select name="mapping_ids[]" value="10"', $pane);
        self::assertStringContainsString('data-ttag-select name="tag_ids[]" value="1" hidden', $pane);
        self::assertSame(['Both Ways', 'Pull'], $this->directionsInOrder($this->pane(['view' => 'app:1', 'sort' => 'direction', 'dir' => 'asc'])));
    }

    /**
     * The Imported list's selection bar is the one All tags draws, with the Direction menu and
     * Unlink added, and the two buttons that set a direction with no word of it are gone.
     */
    public function testTheImportedListSharesTheSelectionBarOfAllTags(): void
    {
        $all = $this->pane(['view' => 'all']);
        $app = $this->pane(['view' => 'app:1']);

        foreach (['data-ttag-set-group', 'data-ttag-appearance', 'data-ttag-archive', 'data-ttag-clear-selection', 'id="ttag-set-group"'] as $control) {
            self::assertStringContainsString($control, $all, $control);
            self::assertStringContainsString($control, $app, $control);
        }
        self::assertSame($this->setGroupPopup($all), $this->setGroupPopup($app), 'both views draw the same Set Group menu');
        self::assertStringNotContainsString('data-ttag-link-direction', $app);
        self::assertStringNotContainsString('data-ttag-set-direction', $all);
        self::assertStringContainsString('data-ttag-set-direction', $app);
        self::assertStringContainsString('data-ttag-unlink-selected', $app);
        self::assertMatchesRegularExpression('/<span class="menu-item-label">Pull<span class="menu-item-description">Reads the tag from Sonarr A\.<\/span><\/span>/', $app);
        self::assertMatchesRegularExpression(
            '/<span class="menu-item-label">Both Ways<span class="menu-item-description">Also adds the tag in Sonarr A to each of its titles that has it here from you, a rule, or another connection\.<\/span><\/span>/',
            $app,
        );
    }

    /** A direction set from the bar or a row menu says which links changed and how, and refreshes the nav and the cards. */
    public function testSettingTheDirectionNamesWhatChanged(): void
    {
        $this->secondLink();

        $one = $this->controller->setLinkDirections($this->linkSelection('/ui/tags/links/direction-many', [10], ['direction' => 'bidirectional']));
        self::assertStringContainsString('The kids link now syncs both ways with Sonarr A.', $one->getBody());
        self::assertStringContainsString('data-view="app:1" data-selection="clear"', $one->getBody());
        self::assertStringContainsString('<nav id="ttag-nav" class="ttag-nav" aria-label="Tag views" hx-swap-oob="true"', $one->getBody());
        self::assertStringContainsString('<div id="ttag-apps" class="ttag-apps" hx-swap-oob="true"', $one->getBody());

        $two = $this->controller->setLinkDirections($this->linkSelection('/ui/tags/links/direction-many', [10, 11], ['direction' => 'inbound']));
        self::assertStringContainsString('2&nbsp;links now pull from Sonarr A.', $two->getBody());
        self::assertSame('inbound,inbound', $this->scalar('SELECT group_concat(direction) FROM tag_mappings ORDER BY id'));

        $none = $this->controller->setLinkDirections($this->linkSelection('/ui/tags/links/direction-many', [10, 11], ['direction' => 'inbound']));
        self::assertStringContainsString('The selected links already pull from Sonarr A.', $none->getBody());
    }

    /** Unlink for the selected links asks through the unlink confirmation and unlinks each one. */
    public function testUnlinkingTheSelectedLinksConfirmsThenUnlinksEach(): void
    {
        $this->secondLink();

        $one = $this->controller->unlinkPreview(new Request('GET', '/ui/tags/unlink-preview', ['connection_id' => '1', 'mapping_ids' => ['10']]));
        $single = Json::decodeArrayOrEmpty($one->getBody())['confirm'] ?? null;
        self::assertIsArray($single);
        self::assertSame($this->unlinkConfirm('1'), $single, 'one selected link asks the question of its own row');

        $many = Json::decodeArrayOrEmpty($this->controller->unlinkPreview(new Request('GET', '/ui/tags/unlink-preview', [
            'connection_id' => '1', 'mapping_ids' => ['10', '11'],
        ]))->getBody())['confirm'] ?? null;
        self::assertIsArray($many);
        self::assertSame('Unlink 2 Tags from Sonarr A', $many['title'] ?? null);
        self::assertSame('Kids and Mine stay on their titles here, with their other links.', $many['message'] ?? null);
        self::assertSame(['kids', '-rawr'], $many['list'] ?? null);
        self::assertSame('Also remove them from the titles in Sonarr', is_array($many['checkbox'] ?? null) ? ($many['checkbox']['label'] ?? null) : null);

        $response = $this->controller->unlink(new Request('POST', '/ui/tags/links/unlink', headers: ['HX-Request' => 'true'], body: [
            'connection_id' => '1', 'mapping_ids' => ['10', '11'], 'view' => 'app:1',
        ]));
        self::assertStringContainsString('Unlinked kids and -rawr from Sonarr A.', $response->getBody());
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame(2, $this->scalarInt("SELECT COUNT(*) FROM tag_remote_skips WHERE skip_kind = 'unlinked'"));
        self::assertStringContainsString('<nav id="ttag-nav" class="ttag-nav" aria-label="Tag views" hx-swap-oob="true"', $response->getBody());
    }

    /**
     * Every view of the page that lists tags gives each row the one tag menu, and an Imported
     * row gives its tag that menu with Direction and Unlink for the link itself.
     */
    public function testEveryViewThatListsTagsUsesTheOneRowMenu(): void
    {
        $this->write('UPDATE tags SET show_in_media_panel = 0 WHERE id = 2');
        $expected = TagRowMenu::config(null);
        foreach (['all', 'group:1', 'ungrouped', 'local', 'panel:shown', 'panel:hidden'] as $view) {
            $menus = $this->rowMenus($this->pane(['view' => $view]));
            self::assertNotSame([], $menus, $view);
            foreach ($menus as [$kind, $config]) {
                self::assertSame(['tag', $expected], [$kind, $config], $view);
            }
        }
        $this->write("UPDATE tags SET is_archived = 1, archive_kind = 'user' WHERE id = 2");
        self::assertSame([['tag', TagRowMenu::config(null, archived: true)]], $this->rowMenus($this->pane(['view' => 'archived'])));

        $app = $this->pane(['view' => 'app:1']);
        self::assertStringNotContainsString('data-action="ttag.unlink"', $app);
        [[$kind, $config]] = $this->rowMenus($app);
        self::assertSame('link', $kind);
        $options = is_array($config['options'] ?? null) ? $config['options'] : [];
        $values = array_column($options, 'value');
        self::assertSame(array_column(is_array($expected['options'] ?? null) ? $expected['options'] : [], 'value'), array_values(array_filter($values, static fn(mixed $value): bool => !in_array($value, ['direction:inbound', 'direction:bidirectional', 'unlink'], true))));
        self::assertContains('unlink', $values);
        self::assertContains('direction:bidirectional', $values);
        self::assertMatchesRegularExpression('/<tr data-tag-id="10" data-ttag-tag-id="1" data-ttag-key="kids" data-ttag-label="Kids"[^>]* data-connection-id="1" data-remote-key="7"/', $app);
    }

    /** An action taken from a connection pane answers with that pane, its counts, and the nav. */
    public function testATagActionFromAConnectionPaneAnswersWithThatPane(): void
    {
        $response = $this->controller->assignGroup($this->selection('/ui/tags/groups/assign', [1], ['group_id' => ''], ['view' => 'app:1']));

        $html = $response->getBody();
        self::assertStringContainsString('1&nbsp;tag is now in no group.', $html);
        self::assertStringContainsString('id="ttag-pane" class="ttag-pane" data-view="app:1" data-selection="clear"', $html);
        self::assertMatchesRegularExpression('/Imported <span class="ttag-state-count">1<\/span>/', $html);
        self::assertStringContainsString('<nav id="ttag-nav" class="ttag-nav" aria-label="Tag views" hx-swap-oob="true"', $html);
        self::assertMatchesRegularExpression('/data-view="app:1"[^>]* aria-current="page"/', $html, 'the nav marks the connection');
        self::assertStringContainsString('<div id="ttag-apps" class="ttag-apps" hx-swap-oob="true"', $html);
    }

    /** Links mapping 11, Sonarr A's "-rawr", to Mine both ways. */
    private function secondLink(): void
    {
        $now = self::NOW;
        $this->write("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at)
            VALUES (11, 'bidirectional', 1, '8', '-rawr', 2, 1, '{$now}', '{$now}')");
    }

    /**
     * @param list<int> $mappingIds
     * @param array<string, string> $values
     */
    private function linkSelection(string $path, array $mappingIds, array $values): Request
    {
        return new Request('POST', $path, headers: ['HX-Request' => 'true'], body: [
            'mapping_ids' => array_map('strval', $mappingIds),
            'connection_id' => '1',
            'view' => 'app:1',
        ] + $values);
    }

    /** @return list<string> the Direction cells of an Imported list, top to bottom */
    private function directionsInOrder(string $pane): array
    {
        preg_match_all('/data-label="Direction">([^<]+)<\/td>/', $pane, $cells);

        return $cells[1];
    }

    private function setGroupPopup(string $pane): string
    {
        self::assertSame(1, preg_match('/<div id="ttag-set-group".*?<\/button>\s*<\/div>/s', $pane, $popup));

        return $popup[0] ?? '';
    }

    /** @return list<array{string, array<array-key, mixed>}> each row menu's kind and options */
    private function rowMenus(string $pane): array
    {
        preg_match_all('/data-ttag-menu="([a-z]+)"\s+data-ttag-combo="([^"]*)"/', $pane, $menus, PREG_SET_ORDER);

        return array_map(
            static fn(array $menu): array => [$menu[1], Json::decodeArrayOrEmpty(html_entity_decode($menu[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'))],
            $menus,
        );
    }

    /** @param array<string, string> $query */
    private function pane(array $query): string
    {
        return $this->controller->view(new Request('GET', '/partials/tags/view', $query))->getBody();
    }

    /** @param array<string, mixed> $body */
    private function reviewPost(array $body): string
    {
        $response = $this->controller->review(new Request('POST', '/ui/tags/review', body: $body));
        self::assertArrayNotHasKey('HX-Retarget', $response->getHeaders());
        self::assertStringNotContainsString('callout--danger', $response->getBody());

        return $response->getBody();
    }

    /** @return list<array<string, mixed>> */
    private function publishedPayloads(): array
    {
        return array_map(
            static fn(array $payload): array => array_intersect_key($payload, ['media_title_ids' => true, 'catalog_changed' => true]),
            $this->published,
        );
    }

    private function scalarInt(string $sql): int
    {
        return RowCast::int($this->db->querySingle($sql));
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $query = $this->db->query($sql);
        self::assertNotFalse($query);
        $values = [];
        while (is_array($row = $query->fetchArray(SQLITE3_NUM))) {
            $values[] = RowCast::string($row[0] ?? null);
        }
        $query->finalize();

        return $values;
    }

    /**
     * A selection action as htmx posts it: the checked ids, the action's own value, and the
     * pane's state.
     *
     * @param list<int> $tagIds
     * @param array<string, string> $values
     * @param array<string, string> $state
     */
    private function selection(string $path, array $tagIds, array $values, array $state = ['view' => 'all']): Request
    {
        return new Request(
            'POST',
            $path,
            headers: ['HX-Request' => 'true'],
            body: ['tag_ids' => array_map('strval', $tagIds)] + $values + $state,
        );
    }

    private function scalar(string $sql): string
    {
        return RowCast::string($this->db->querySingle($sql));
    }

    private function write(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
