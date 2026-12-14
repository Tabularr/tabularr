<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Sync\TagLinkService;
use App\Library\TitleTags\Sync\TagReviewService;
use App\Library\TitleTags\Sync\TagSkipRepository;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TagGroupService;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Web\Confirm\DeletedTagGroup;
use App\Web\Controllers\TitleTagEditorController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Query\TagEditorQuery;
use App\Web\Security\CsrfService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RemoteTagPushFixture;
use Tests\Support\TagSyncFixture;
use Tests\Support\TitleTagControllerState;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * {@see TitleTagEditorController} over the real tag, group, link and review services and the
 * real partials, with two Sonarr instances whose tag 7 is a different tag on each.
 */
final class TitleTagEditorControllerTest extends TestCase
{
    use TitleTagControllerState;

    private const string NOW = '2026-09-28 00:00:00';

    private SqliteConnection $db;
    private TitleTagEditorController $controller;

    /** @var list<array<string, mixed>> The events published to the hub, oldest first. */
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
        $groupRepository = new TagGroupRepository($main, $logger, $factory);
        $skips = new TagSkipRepository($main, $logger, $factory);
        $owedPushes = new TitleTagOwedPushRepository($main, $logger, $factory);
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('token');
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(function (string $topic, MercureEvent $event): Result {
            $this->published[] = $event->toArray();

            return Result::successWithBool(true);
        });

        $this->controller = new TitleTagEditorController(
            new TagEditorQuery($main, $logger, $factory),
            $fixture->tags,
            new TagGroupService($groupRepository, $transaction),
            new TagLinkService($main, $logger, $factory, $fixture->settings, $fixture->integration, $fixture->tagRepository, $skips, $owedPushes, $transaction),
            new TagReviewService(
                $fixture->settings,
                $fixture->engine,
                $skips,
                $fixture->integration,
                $fixture->tagRepository,
                $fixture->tags,
                $groupRepository,
                $transaction,
                RemoteTagPushFixture::drainer($main, $logger, $factory, $transaction),
                $owedPushes,
                new ResultHandler($logger),
            ),
            $fixture->settings,
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            $csrf,
            $publisher,
            new ResultHandler($logger),
            $logger,
        );

        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'sa', 'Sonarr A', 'sonarr'), (2, 'sb', 'Sonarr B', 'sonarr')");
        $this->exec("INSERT INTO tag_groups (id, name, name_normalized, color, join_filters_json, created_at, updated_at) VALUES
            (1, 'Release groups', 'release groups', 'style-slate', '[{\"field\":\"name\",\"operator\":\"starts_with\",\"value\":\"-\"}]', '{$now}', '{$now}')");
        $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, color, icon, group_id, is_archived, created_at, updated_at) VALUES
            (1, 'anime', 'Anime', 'anime', 'style-teal', 'fa-star', 1, 0, '{$now}', '{$now}'),
            (2, 'kids', 'Kids', 'kids', NULL, NULL, NULL, 0, '{$now}', '{$now}')");
        foreach ([10, 11, 12] as $id) {
            $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                VALUES ({$id}, 'T{$id}', 't{$id}', '/m/{$id}', 'series', '{$now}', '{$now}')");
        }
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count) VALUES
            (1, 'sonarr', '7', 'anime', 1), (1, 'sonarr', '8', 'kids', 1), (2, 'sonarr', '7', 'kids', 1)");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at) VALUES
            (10, 1, 'sonarr', '10', '[7]', '{$now}', '{$now}'),
            (11, 1, 'sonarr', '11', '[8]', '{$now}', '{$now}'),
            (12, 2, 'sonarr', '12', '[7]', '{$now}', '{$now}')");
        $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at)
            VALUES (30, 'bidirectional', 1, '7', 'anime', 1, 1, '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES
            (10, 1, 'connection', COALESCE((SELECT CAST(connection_id AS TEXT) FROM tag_mappings WHERE id = 30), ''), '{$now}'),
            (11, 1, 'person', '', '{$now}')");
    }

    /** A refused merge preserves the source tag and its dependencies. */
    #[DataProvider('invalidMergeTargets')]
    public function testInvalidMergeTargets(mixed $target, string $message): void
    {
        $before = $this->databaseRows($this->db);
        $response = $this->controller->merge(new Request('POST', '/tags', body: ['target_id' => $target], routeParams: ['id' => '1']));

        self::assertSame([200, [$message], null], [
            $response->getStatusCode(), $this->responseErrors($response), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function invalidMergeTargets(): iterable
    {
        yield 'missing' => [null, 'Choose the tag to merge into.'];
        yield 'malformed' => ['bad', 'Choose the tag to merge into.'];
        yield 'unknown' => ['999', 'The target title tag no longer exists.'];
        yield 'same tag' => ['1', 'Choose two different title tags to merge.'];
    }

    /** Invalid archive ids preserve the catalog and keep the editor open. */
    #[DataProvider('invalidArchiveIds')]
    public function testInvalidArchiveIds(mixed $id): void
    {
        $before = $this->databaseRows($this->db);
        $response = $this->controller->archive(new Request('POST', '/tags', routeParams: ['id' => $id]));

        self::assertSame([200, ['Choose a title tag.'], null], [
            $response->getStatusCode(), $this->responseErrors($response), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidArchiveIds(): iterable
    {
        yield 'missing' => [null];
        yield 'malformed' => ['bad'];
        yield 'negative' => ['-1'];
    }

    /** A pull-only link refuses a remote clear without dropping local assignments. */
    public function testUnlinkRefusesRemoteClearForPullOnlyLink(): void
    {
        $this->exec("UPDATE tag_mappings SET direction = 'inbound' WHERE id = 30");
        $before = $this->databaseRows($this->db);
        $response = $this->controller->unlink($this->routed('POST', '/tags', 1, ['mapping_id' => '30', 'clear_remote' => '1']));

        self::assertSame([200, ['Only a link that pushes to the linked connection can clear its remote tags.'], null], [
            $response->getStatusCode(), $this->responseErrors($response), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    /** A group deleted after its editor opens cannot be saved or deleted again. */
    #[DataProvider('missingGroupActions')]
    public function testMissingGroupActions(string $method): void
    {
        $this->controller->groupEditor(new Request('GET', '/tags', ['id' => '1']));
        $this->exec('UPDATE tags SET group_id = NULL');
        $this->exec('DELETE FROM tag_groups WHERE id = 1');
        $before = $this->databaseRows($this->db);
        /** @var Response $response */
        $response = $this->controller->{$method}(new Request('POST', '/tags', query: ['id' => '1'], body: ['id' => '1', 'name' => 'Changed']));

        self::assertSame([200, ['This group no longer exists.'], null, null], [
            $response->getStatusCode(), $this->responseErrors($response),
            $response->getHeaders()['HX-Trigger'] ?? null, $response->getHeaders()['HX-Redirect'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    /** @return iterable<string, array{string}> */
    public static function missingGroupActions(): iterable
    {
        yield 'editor' => ['groupEditor'];
        yield 'save' => ['saveGroup'];
        yield 'delete' => ['deleteGroup'];
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** Stale tag submissions retain the error and never notify another tab. */
    #[DataProvider('missingTagRequests')]
    public function testMissingTagRequests(string $method, mixed $id): void
    {
        $before = $this->databaseRows($this->db);
        $request = new Request('POST', '/tags', query: ['id' => $id], body: [
            'id' => $id, 'label' => 'Changed', 'target_id' => '2',
            'mapping_id' => '30', 'connection_id' => '1', 'remote_name' => 'anime', 'direction' => 'inbound',
        ], routeParams: ['id' => $id]);
        /** @var Response $response */
        $response = $this->controller->{$method}($request);

        self::assertSame([200, ['This tag no longer exists.'], null], [
            $response->getStatusCode(), $this->responseErrors($response), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function missingTagRequests(): iterable
    {
        foreach (['titlesDialog', 'mergeStep', 'merge', 'links', 'saveLink', 'unlink'] as $method) {
            foreach (['missing' => null, 'unknown' => '999', 'malformed' => 'bad', 'array' => ['1']] as $kind => $id) {
                yield $method . ' ' . $kind => [$method, $id];
            }
        }
        foreach (['editor', 'save'] as $method) {
            yield $method . ' unknown' => [$method, '999'];
        }
    }

    /** A link removed after the editor opens cannot change direction or unlink again. */
    #[DataProvider('staleLinkActions')]
    public function testStaleLinkActions(string $method, mixed $mappingId): void
    {
        $this->controller->editor(new Request('GET', '/tags', ['id' => '1']));
        $this->exec('DELETE FROM media_title_tags WHERE source_key = \'mapping:30\'');
        $this->exec('DELETE FROM tag_mappings WHERE id = 30');
        $before = $this->databaseRows($this->db);
        /** @var Response $response */
        $response = $this->controller->{$method}(new Request('POST', '/tags', body: [
            'mapping_id' => $mappingId, 'direction' => 'inbound',
        ], routeParams: ['id' => '1']));

        self::assertSame([200, ['This link changed. Open the tag again.'], null], [
            $response->getStatusCode(), $this->responseErrors($response), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function staleLinkActions(): iterable
    {
        yield 'direction deleted' => ['saveLink', '30'];
        foreach (['missing' => null, 'malformed' => 'bad', 'unknown' => '999', 'deleted' => '30'] as $kind => $id) {
            yield 'unlink ' . $kind => ['unlink', $id];
        }
    }

    /** A save of a tag deleted after page load cannot recreate it. */
    public function testSaveOfDeletedTag(): void
    {
        $this->controller->editor(new Request('GET', '/tags', ['id' => '2']));
        $this->exec('DELETE FROM tags WHERE id = 2');
        $before = $this->databaseRows($this->db);
        $response = $this->controller->save(new Request('POST', '/tags', body: ['id' => '2', 'label' => 'Recreated']));

        self::assertSame([200, ['This tag no longer exists.']], [$response->getStatusCode(), $this->responseErrors($response)]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    /**
     * Invalid edits keep the tag, assignments and app links unchanged.
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidTagEdits')]
    public function testInvalidTagEdits(array $input, string $message): void
    {
        $before = $this->databaseRows($this->db);
        $response = $this->controller->save(new Request('POST', '/tags', body: $input + [
            'id' => '1', 'label' => 'Changed', 'group_id' => '0',
        ]));

        self::assertSame([200, [$message], null], [
            $response->getStatusCode(), $this->responseErrors($response), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidTagEdits(): iterable
    {
        yield 'blank label' => [['label' => ' '], 'Title tag label is required.'];
        yield 'long label' => [['label' => str_repeat('x', 81)], 'Title tag labels must be 80 characters or fewer.'];
        yield 'label that is not UTF-8' => [['label' => "Caf\xe9"], 'Title tag labels must be valid UTF-8 text.'];
        yield 'control label beside a byte that is not UTF-8' => [['label' => "a\t\xe9"], 'Title tag labels must be valid UTF-8 text.'];
        yield 'control label' => [['label' => "a\tb"], 'Title tag labels cannot contain control characters.'];
        yield 'long description' => [['description' => str_repeat('x', 501)], 'Title tag descriptions must be 500 characters or fewer.'];
        yield 'color' => [['color' => 'not-a-color'], 'Title tag color must be a palette color, CSS color name, or six-digit hex.'];
        yield 'icon' => [['icon' => 'bad'], 'Title tag icons must be Font Awesome solid classes such as fa-shield.'];
        yield 'long icon' => [['icon' => str_repeat('x', 65)], 'Title tag icons must be 64 characters or fewer.'];
        yield 'visibility' => [['show_in_media_panel' => 'bad'], 'Choose Shown or Hidden for Media Panel.'];
        yield 'duplicate' => [['label' => 'Kids'], 'A title tag with that label already exists.'];
    }

    /**
     * Refused link edits preserve the existing link and its pulled assignments.
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidLinkEdits')]
    public function testInvalidLinkEdits(array $body, string $message): void
    {
        $before = $this->databaseRows($this->db);
        $response = $this->controller->saveLink(new Request('POST', '/tags', body: $body, routeParams: ['id' => '1']));

        self::assertSame([200, [$message], null], [
            $response->getStatusCode(), $this->responseErrors($response), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->published]);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidLinkEdits(): iterable
    {
        yield 'direction' => [['mapping_id' => '30', 'direction' => 'bad'], 'Choose Pull or Both Ways.'];
        yield 'foreign link' => [['mapping_id' => '999', 'direction' => 'inbound'], 'This link changed. Open the tag again.'];
        yield 'new direction' => [['connection_id' => '2', 'remote_name' => 'kids', 'direction' => 'bad'], 'Choose Pull or Both Ways.'];
        yield 'blank name' => [['connection_id' => '2', 'remote_name' => '', 'direction' => 'inbound'], 'Name the connection tag to link.'];
        foreach (['missing' => null, 'malformed' => 'bad', 'unknown' => '999'] as $kind => $id) {
            yield 'connection ' . $kind => [['connection_id' => $id, 'remote_name' => 'kids', 'direction' => 'inbound'],
                'Connection ' . ($id === '999' ? '999' : '0') . ' is not an enabled Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection.'];
        }
    }

    public function testTheEditorShowsTheTagItsLinksAndWhereItsTitlesComeFrom(): void
    {
        $html = $this->controller->editor(new Request('GET', '/partials/tags/editor', ['id' => '1']))->getBody();

        self::assertStringContainsString('Edit Tag', $html);
        self::assertStringContainsString('name="label" maxlength="80" required autocomplete="off"', $html);
        self::assertMatchesRegularExpression('/class="ttag-swatch is-selected"[^>]*aria-pressed="true"\s+data-action="ttag-editor\.color" data-color="style-teal"/', $html);
        self::assertSame(1, preg_match('/<div class="color-group-label">Adapts to the Theme<.*?<div class="color-group-label">Same in Every Theme<.*?data-color="#ffffff".*?data-color="#000000"/s', $html));
        self::assertStringContainsString('name="icon" value="fa-star"', $html);
        self::assertMatchesRegularExpression('/<button(?![^>]*hidden)[^>]*data-ttag-editor-no-color[^>]*>/', $html);
        self::assertStringContainsString('&quot;name&quot;:&quot;group_id&quot;,&quot;value&quot;:&quot;1&quot;', $html);
        self::assertStringContainsString('<span class="ttag-link-connection"><bdi>Sonarr A</bdi></span>', $html);
        self::assertStringContainsString('<code class="code-token code-token--clip"><bdi>anime</bdi></code>', $html);
        self::assertStringContainsString('<span class="ttag-link-titles">1 title</span>', $html);
        self::assertStringContainsString('1 from Sonarr A', $html);
        self::assertStringContainsString('1 added by hand', $html);
        self::assertStringContainsString('<b>2</b> titles', $html);
        self::assertStringContainsString('hx-post="/ui/tags/editor/1/archive"', $html);
        self::assertStringContainsString('Merge Into&hellip;', $html);
    }

    public function testANewTagHasNoLinksYetAndStartsInTheGroupItWasOpenedFrom(): void
    {
        $html = $this->controller->editor(new Request('GET', '/partials/tags/editor', ['group' => '1']))->getBody();

        self::assertStringContainsString('New Tag', $html);
        self::assertStringContainsString('Create Tag', $html);
        self::assertStringNotContainsString('Linked connection tags', $html);
        self::assertStringNotContainsString('/archive', $html);
        self::assertStringContainsString('&quot;value&quot;:&quot;1&quot;', $html);
        self::assertStringContainsString('<input type="hidden" name="color" value="" data-ttag-editor-color>', $html);
        self::assertStringNotContainsString('ttag-swatch is-selected', $html);
        self::assertMatchesRegularExpression('/<button[^>]*data-ttag-editor-no-color[^>]*hidden>/', $html);
    }

    public function testEditorSavesVisibilityAndKeepsItWhenTheFieldIsOmitted(): void
    {
        $body = ['id' => '2', 'label' => 'Kids', 'show_in_media_panel' => '0'];
        self::assertSame('', $this->controller->save(new Request('POST', '/ui/tags/editor/save', [], [], $body))->getBody());
        self::assertSame([['0']], $this->rows('SELECT show_in_media_panel FROM tags WHERE id = 2'));
        $html = $this->controller->editor(new Request('GET', '/partials/tags/editor', ['id' => '2']))->getBody();
        self::assertStringContainsString('&quot;name&quot;:&quot;show_in_media_panel&quot;,&quot;value&quot;:&quot;0&quot;', $html);

        unset($body['show_in_media_panel']);
        $this->controller->save(new Request('POST', '/ui/tags/editor/save', [], [], $body));
        self::assertSame([['0']], $this->rows('SELECT show_in_media_panel FROM tags WHERE id = 2'));
        $body['show_in_media_panel'] = '1';
        $this->controller->save(new Request('POST', '/ui/tags/editor/save', [], [], $body));
        self::assertSame([['1']], $this->rows('SELECT show_in_media_panel FROM tags WHERE id = 2'));
    }

    public function testSaveWritesTheFieldsAndTheGroupAndClosesTheDialog(): void
    {
        $response = $this->controller->save(new Request('POST', '/ui/tags/editor/save', [], [], [
            'id' => '2', 'label' => 'Kids Shows', 'color' => '#1aa3c2', 'icon' => 'fa-heart', 'description' => 'For the kids', 'group_id' => '1',
        ]));

        self::assertSame('', $response->getBody());
        self::assertSame('{"title-tags-refresh":null}', $response->getHeaders()['HX-Trigger'] ?? null);
        self::assertSame([['Kids Shows', '#1aa3c2', 'fa-heart', 'For the kids', '1']], $this->rows('SELECT label, color, icon, description, group_id FROM tags WHERE id = 2'));
        self::assertSame(['title.tags.changed'], array_column($this->published, 'event_type'), 'another open tab learns of the save');

        $cleared = $this->controller->save(new Request('POST', '/ui/tags/editor/save', [], [], [
            'id' => '2', 'label' => 'Kids Shows', 'color' => '', 'icon' => '', 'description' => '', 'group_id' => '0',
        ]));
        self::assertSame('', $cleared->getBody());
        self::assertSame([['', '', '']], $this->rows("SELECT COALESCE(color, ''), COALESCE(icon, ''), COALESCE(group_id, '') FROM tags WHERE id = 2"));
    }

    public function testUngroupedEditorDoesNotOfferInheritanceAndSaveIgnoresPostedFollowFlags(): void
    {
        $html = $this->controller->editor(new Request('GET', '/partials/tags/editor', ['id' => '2']))->getBody();
        self::assertStringContainsString('<label class="ttag-sync-check" hidden><input type="checkbox" name="follow_group_color"', $html);
        self::assertStringContainsString('data-action-change="ttag-editor.follow-group" disabled>', $html);
        self::assertStringNotContainsString('data-action-change="ttag-editor.follow-group" checked', $html);

        $saved = $this->controller->save(new Request('POST', '/ui/tags/editor/save', [], [], [
            'id' => '2', 'label' => 'Kids', 'color' => 'style-teal', 'icon' => 'fa-star', 'group_id' => '0',
            'follow_group_color' => '1', 'follow_group_icon' => '1',
        ]));
        self::assertSame('', $saved->getBody());
        self::assertSame([['style-teal', 'fa-star', '0', '0']], $this->rows('SELECT color, icon, follow_group_color, follow_group_icon FROM tags WHERE id = 2'));
    }

    public function testARefusedSaveRendersTheDialogAgainWithTheReasonAndThePostedValues(): void
    {
        $response = $this->controller->save(new Request('POST', '/ui/tags/editor/save', [], [], [
            'id' => '2', 'label' => 'Anime', 'color' => 'style-red', 'icon' => '', 'description' => 'typed', 'group_id' => '0',
        ]));

        $html = $response->getBody();
        self::assertStringContainsString('class="inline-status inline-status--error" role="alert"', $html);
        self::assertStringContainsString('value="Anime"', $html);
        self::assertStringContainsString('value="typed"', $html);
        self::assertStringContainsString('data-color="style-red"', $html);
        self::assertSame([['Kids']], $this->rows('SELECT label FROM tags WHERE id = 2'));
        self::assertSame([], $this->published, 'a refused save changes nothing another tab could show');
    }

    public function testCreatingATagClosesTheDialog(): void
    {
        $response = $this->controller->save(new Request('POST', '/ui/tags/editor/save', [], [], [
            'id' => '', 'label' => 'Keep forever', 'color' => 'style-violet', 'icon' => '', 'description' => '', 'group_id' => '0',
        ]));

        self::assertSame('', $response->getBody());
        self::assertSame([['Keep forever', 'style-violet']], $this->rows("SELECT label, color FROM tags WHERE label = 'Keep forever'"));
    }

    public function testArchiveAndMergeCloseTheDialogAndAnEmptyMergeIsRefused(): void
    {
        $step = $this->controller->mergeStep($this->routed('GET', '/partials/tags/editor/2/merge', 2))->getBody();
        self::assertStringContainsString('Merge and Delete <bdi>Kids</bdi>', $step);
        self::assertStringContainsString('&quot;label&quot;:&quot;Anime&quot;', $step);
        self::assertStringNotContainsString('&quot;label&quot;:&quot;Kids&quot;', $step);

        $refused = $this->controller->merge($this->routed('POST', '/ui/tags/editor/2/merge', 2))->getBody();
        self::assertStringContainsString('Choose the tag to merge into.', $refused);

        $merged = $this->controller->merge($this->routed('POST', '/ui/tags/editor/2/merge', 2, ['target_id' => '1']));
        self::assertSame('', $merged->getBody());
        self::assertSame([['1']], $this->rows('SELECT id FROM tags'));

        $archived = $this->controller->archive($this->routed('POST', '/ui/tags/editor/1/archive', 1));
        self::assertSame('', $archived->getBody());
        self::assertSame([['1', 'user']], $this->rows('SELECT is_archived, archive_kind FROM tags WHERE id = 1'));
    }

    public function testLinkAnAppTagOffersOnlyThatInstancesTagsAndPullsTheOneChosen(): void
    {
        $add = $this->controller->links($this->routed('GET', '/partials/tags/editor/2/links', 2, [], ['connection' => '2']))->getBody();
        self::assertStringContainsString('<span class="ttag-link-connection"><bdi>Sonarr B</bdi></span>', $add);
        // Sonarr B's tag 7 is kids, which is also the dashed form of the label, so it starts on Pull.
        self::assertStringContainsString('&quot;value&quot;:&quot;kids&quot;', $add);
        self::assertMatchesRegularExpression('/value="inbound" checked/', $add);

        $response = $this->controller->saveLink($this->routed('POST', '/ui/tags/editor/2/links', 2, [
            'connection_id' => '2', 'remote_name' => 'kids', 'direction' => 'inbound',
        ]));

        $html = $response->getBody();
        self::assertSame('{"title-tags-refresh":null}', $response->getHeaders()['HX-Trigger'] ?? null);
        self::assertStringContainsString('Linked. 1 title pulled.', $html);
        self::assertStringContainsString('id="ttag-editor-titles" class="modal-form-wide ttag-editor-titles" hx-swap-oob="true"', $html);
        self::assertSame([['2', '7', '2']], $this->rows('SELECT connection_id, remote_key, tag_id FROM tag_mappings WHERE tag_id = 2'));
        self::assertSame([['12']], $this->rows('SELECT media_title_id FROM media_title_tags WHERE tag_id = 2'));
    }

    public function testANameTheAppLacksNeedsBothWaysAndKeepsTheFormOpen(): void
    {
        $refused = $this->controller->saveLink($this->routed('POST', '/ui/tags/editor/1/links', 1, [
            'connection_id' => '2', 'remote_name' => 'Anime Shows', 'direction' => 'inbound',
        ]))->getBody();

        self::assertStringContainsString('Sonarr B has no tag named anime-shows. Choose Both Ways to create it there.', $refused);
        self::assertStringContainsString('name="connection_id" value="2"', $refused);

        $linked = $this->controller->saveLink($this->routed('POST', '/ui/tags/editor/1/links', 1, [
            'connection_id' => '2', 'remote_name' => 'Anime Shows', 'direction' => 'bidirectional',
        ]))->getBody();
        self::assertStringContainsString('Linked. anime-shows is created in the linked connection with the first title that has it here.', $linked);
    }

    /**
     * The confirm the link section's Unlink button carries for link 30.
     *
     * @return array<array-key, mixed>
     */
    private function unlinkConfirm(): array
    {
        $html = $this->controller->links($this->routed('GET', '/partials/tags/editor/1/links', 1))->getBody();
        self::assertSame(1, preg_match('/data-mapping-id="30"\s+data-confirm="([^"]*)"/', $html, $match));
        $confirm = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
        self::assertIsArray($confirm);

        return $confirm;
    }

    public function testDirectionAndUnlinkActOnTheTagsOwnLinkAlone(): void
    {
        $confirm = $this->unlinkConfirm();
        self::assertIsArray($confirm['checkbox'] ?? null);
        self::assertSame('Also remove it from the titles in Sonarr', $confirm['checkbox']['label'] ?? null);
        self::assertStringEndsWith('restore it from Sonarr A → Skipped.', RowCast::string($confirm['detail'] ?? null));

        $direction = $this->controller->saveLink($this->routed('POST', '/ui/tags/editor/1/links', 1, ['mapping_id' => '30', 'direction' => 'inbound']));
        self::assertStringContainsString('Pull only. The link writes nothing to the linked connection.', $direction->getBody());
        self::assertSame([['inbound']], $this->rows('SELECT direction FROM tag_mappings WHERE id = 30'));
        self::assertNull($this->unlinkConfirm()['checkbox'] ?? null);

        self::assertCount(1, $this->published);
        $foreign = $this->controller->unlink($this->routed('POST', '/ui/tags/editor/2/unlink', 2, ['mapping_id' => '30']))->getBody();
        self::assertStringContainsString('This link changed. Open the tag again.', $foreign);
        self::assertCount(1, $this->published);
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM tag_mappings'));

        $unlinked = $this->controller->unlink($this->routed('POST', '/ui/tags/editor/1/unlink', 1, ['mapping_id' => '30']));
        self::assertStringContainsString('Connection tag unlinked.', $unlinked->getBody());
        self::assertSame([], $this->rows('SELECT id FROM tag_mappings'));
        self::assertSame([['1', '7', 'unlinked']], $this->rows('SELECT connection_id, remote_key, skip_kind FROM tag_remote_skips'));
        self::assertCount(2, $this->published);
        self::assertSame([['11']], $this->rows('SELECT media_title_id FROM media_title_tags WHERE tag_id = 1'));
    }

    /**
     * A held link says what the app names its id now, offers Keep and Link Another Tag, and its
     * Unlink offers no clear. Keep takes the new name, and Link Another Tag replaces the link.
     */
    public function testAHeldLinkWaitsForKeepOrAnotherAppTag(): void
    {
        $this->exec("UPDATE mediamanager_tags SET name = 'decoy' WHERE connection_id = 1 AND remote_tag_id = '7'");

        $held = $this->controller->links($this->routed('GET', '/partials/tags/editor/1/links', 1))->getBody();
        $confirm = $this->unlinkConfirm();
        $another = $this->controller->links($this->routed('GET', '/partials/tags/editor/1/links', 1, [], ['connection' => '1', 'replace' => '30']))->getBody();

        self::assertStringContainsString('Sonarr A now names tag 7 “decoy” instead of “anime”. This link sends and pulls nothing until you keep it under the new name or link another connection tag.', $held);
        self::assertStringContainsString('<code class="code-token code-token--clip"><bdi>anime</bdi></code>', $held);
        self::assertMatchesRegularExpression('/hx-post="\/ui\/tags\/editor\/1\/links\/keep"\s+hx-vals="[^"]*decoy[^"]*"[^>]*>.*Keep New Name</s', $held);
        self::assertStringContainsString('Link Another Tag', $held);
        self::assertNull($confirm['checkbox'] ?? null);
        self::assertStringContainsString('name="replaces_mapping_id" value="30"', $another);

        $stale = $this->controller->keepLink($this->routed('POST', '/ui/tags/editor/1/links/keep', 1, ['mapping_id' => '30', 'name' => 'other']))->getBody();
        $kept = $this->controller->keepLink($this->routed('POST', '/ui/tags/editor/1/links/keep', 1, ['mapping_id' => '30', 'name' => 'decoy']));

        self::assertStringContainsString('Sonarr A now names tag 7 “decoy”. Open the tag again to see it.', $stale);
        self::assertStringContainsString('Kept as decoy. 0 titles pulled, 0 removed.', $kept->getBody());
        self::assertSame('{"title-tags-refresh":null}', $kept->getHeaders()['HX-Trigger'] ?? null);
        self::assertSame([['7', 'decoy']], $this->rows('SELECT remote_key, remote_name FROM tag_mappings WHERE id = 30'));
    }

    /**
     * A held link that sends says how many titles here Keep New Name would put into the app tag
     * that holds the number now: title 11 has Anime by hand and lacks tag 7 in Sonarr A. A link
     * that only pulls sends nothing, so it says nothing of the kind.
     */
    public function testAHeldLinkThatSendsSaysHowManyTitlesKeepNewNamePutsIntoTheOtherTag(): void
    {
        $this->exec("UPDATE mediamanager_tags SET name = 'decoy' WHERE connection_id = 1 AND remote_tag_id = '7'");

        $sends = $this->controller->links($this->routed('GET', '/partials/tags/editor/1/links', 1))->getBody();
        $this->exec("UPDATE tag_mappings SET direction = 'inbound' WHERE id = 30");
        $pulls = $this->controller->links($this->routed('GET', '/partials/tags/editor/1/links', 1))->getBody();

        self::assertStringContainsString('Keep New Name also adds “decoy” in Sonarr A to 1 title here that has this tag.', $sends);
        self::assertStringNotContainsString('Keep New Name also adds', $pulls);
        self::assertStringContainsString('Keep New Name</button>', $pulls);
    }

    /**
     * A link whose tag number left the catalog says so under the link and offers Link Another
     * Tag, and no Keep New Name, because the app shows no name for the number to keep. Its
     * Unlink offers no clear, and Keep is refused.
     */
    public function testALinkWhoseTagNumberLeftTheCatalogOffersLinkAnotherTagAlone(): void
    {
        $this->exec("DELETE FROM mediamanager_tags WHERE connection_id = 1 AND remote_tag_id = '7'");
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count) VALUES (1, 'sonarr', '9', 'other', 0)");

        $held = $this->controller->links($this->routed('GET', '/partials/tags/editor/1/links', 1))->getBody();
        $confirm = $this->unlinkConfirm();
        $kept = $this->controller->keepLink($this->routed('POST', '/ui/tags/editor/1/links/keep', 1, ['mapping_id' => '30', 'name' => '']))->getBody();

        self::assertStringContainsString('Sonarr A no longer has tag 7 “anime”. This link sends and pulls nothing until you link another connection tag or unlink it.', $held);
        self::assertStringContainsString('ttag-link-row--held', $held);
        self::assertStringContainsString('Link Another Tag', $held);
        self::assertStringNotContainsString('Keep New Name', $held);
        self::assertNull($confirm['checkbox'] ?? null);
        self::assertStringContainsString('Sonarr A no longer has tag 7, so there is no new name to keep. Link another connection tag instead.', $kept);
        self::assertSame([['7', 'anime']], $this->rows('SELECT remote_key, remote_name FROM tag_mappings WHERE id = 30'));
    }

    /**
     * A Sonarr that answered two tag refreshes in a row with no tags at all holds its link, and
     * the editor says why and how many titles wait for the tag to change there.
     */
    public function testALinkOfAnAppWithNoTagsSaysWhyItsChangesWait(): void
    {
        $this->exec('DELETE FROM mediamanager_tags WHERE connection_id = 1');
        $this->exec("INSERT INTO mediamanager_empty_tag_catalogs (connection_id, answers, answered_at) VALUES (1, 2, '2026-11-30 00:00:00')");
        $this->exec("INSERT INTO tag_owed_pushes (mapping_id, media_title_id, operation, attempts, last_error, available_at, created_at, updated_at) VALUES
            (30, 10, 'add', 0, 'held', '2026-11-30 00:00:00', '2026-11-30 00:00:00', '2026-11-30 00:00:00'),
            (30, 11, 'add', 0, 'held', '2026-11-30 00:00:00', '2026-11-30 00:00:00', '2026-11-30 00:00:00')");

        $held = $this->controller->links($this->routed('GET', '/partials/tags/editor/1/links', 1))->getBody();

        self::assertStringContainsString('ttag-link-row--held', $held);
        self::assertStringContainsString(
            'Sonarr A answered two tag refreshes in a row with no tags at all, so it no longer has tag 7 “anime”, as happens when it was set up again. This link sends nothing until you link another connection tag once Sonarr A has its tags again, or unlink it. The titles that had this tag here only from Sonarr A no longer have it. 2 titles wait for this tag to change in Sonarr A until then.',
            $held,
        );
        self::assertStringNotContainsString('Keep New Name', $held);
    }

    /**
     * A link the app refused a change for is not held, so the editor says how many titles wait
     * and what the last try said, rather than leaving the pushes to pile up unseen.
     */
    public function testALinkWhoseChangesWaitSaysWhatTheLastTrySaid(): void
    {
        $this->exec("INSERT INTO tag_owed_pushes (mapping_id, media_title_id, operation, attempts, last_error, available_at, created_at, updated_at) VALUES
            (30, 10, 'add', 1, 'Tag 7 no longer exists on Sonarr A. Point the mapping at a tag that does.', '2026-11-30 00:00:00', '2026-11-30 00:00:00', '2026-11-30 00:00:00'),
            (30, 11, 'add', 0, NULL, '2026-11-30 00:00:00', '2026-11-30 00:00:00', '2026-11-30 00:00:00')");

        $links = $this->controller->links($this->routed('GET', '/partials/tags/editor/1/links', 1))->getBody();

        self::assertStringNotContainsString('ttag-link-row--held', $links);
        self::assertStringContainsString(
            '1 title waits for this tag to change in Sonarr A, because the last try said: “Tag 7 no longer exists on Sonarr A. Point the mapping at a tag that does.”',
            $links,
        );
    }

    /** Link Another Tag replaces the held link with the chosen app tag. */
    public function testLinkAnotherTagReplacesTheHeldLink(): void
    {
        $this->exec("UPDATE mediamanager_tags SET name = 'decoy' WHERE connection_id = 1 AND remote_tag_id = '7'");
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count) VALUES (1, 'sonarr', '9', 'anime', 0)");

        $linked = $this->controller->saveLink($this->routed('POST', '/ui/tags/editor/1/links', 1, [
            'connection_id' => '1', 'remote_name' => 'anime', 'direction' => 'bidirectional', 'replaces_mapping_id' => '30',
        ]))->getBody();

        self::assertStringContainsString('Linked. 0 titles pulled.', $linked);
        self::assertSame([['1', '9', 'anime']], $this->rows('SELECT connection_id, remote_key, remote_name FROM tag_mappings WHERE tag_id = 1'));
    }

    public function testTheGroupDialogSavesItsFiltersAndKeepsARefusedOnesAsTyped(): void
    {
        $edit = $this->controller->groupEditor(new Request('GET', '/partials/tags/group-editor', ['id' => '1']))->getBody();
        self::assertStringContainsString('Edit Group', $edit);
        self::assertStringContainsString('&quot;name&quot;:&quot;filters[0][operator]&quot;,&quot;value&quot;:&quot;starts_with&quot;', $edit);
        self::assertStringContainsString('name="filters[0][value]" value="-"', $edit);
        self::assertStringContainsString('filters[__index__][field]', $edit);
        self::assertStringContainsString('<b>1</b> tag</span>', $edit);

        $refused = $this->controller->saveGroup(new Request('POST', '/ui/tags/groups/save', [], [], [
            'id' => '1', 'name' => 'Release groups', 'color' => 'style-slate',
            'filters' => [['field' => 'name', 'operator' => 'matches', 'value' => '(']],
        ]))->getBody();
        self::assertStringContainsString('invalid regular expression', $refused);
        self::assertStringContainsString('name="filters[0][value]" value="("', $refused);

        $saved = $this->controller->saveGroup(new Request('POST', '/ui/tags/groups/save', [], [], [
            'id' => '', 'name' => 'Big', 'color' => 'style-red',
            'filters' => [['field' => 'titles', 'operator' => 'more_than', 'value' => '500'], ['field' => 'name', 'operator' => 'is', 'value' => '']],
        ]));
        self::assertSame('', $saved->getBody());
        self::assertSame([['Big', 'style-red', '[{"field":"titles","operator":"more_than","value":500}]']], $this->rows("SELECT name, color, join_filters_json FROM tag_groups WHERE name = 'Big'"));
    }

    /**
     * New Group starts with no color, as New Tag does, so a group gets a color only when a person
     * chooses one. No Color is in the dialog and shows once a color is chosen.
     */
    public function testNewGroupStartsWithNoColorAndSavesNone(): void
    {
        $dialog = $this->controller->groupEditor(new Request('GET', '/partials/tags/group-editor'))->getBody();

        self::assertStringContainsString('<input type="hidden" name="color" value="" data-ttag-editor-color>', $dialog);
        self::assertStringNotContainsString('ttag-swatch is-selected', $dialog);
        self::assertMatchesRegularExpression('/<button[^>]*data-ttag-editor-no-color[^>]*hidden>/', $dialog);

        $saved = $this->controller->saveGroup(new Request('POST', '/ui/tags/groups/save', [], [], ['id' => '', 'name' => 'Plain', 'color' => '']));

        self::assertSame('', $saved->getBody());
        self::assertSame([['Plain', '1']], $this->rows("SELECT name, color IS NULL FROM tag_groups WHERE name = 'Plain'"));
    }

    /**
     * The group dialog shows the group as the list of groups shows it, with its mark and its tag
     * count, and the chip of a tag that follows it. The tag is the tag editor's own when its New
     * Group opened the dialog. The dialog is medium, because its rows have no descriptions and its
     * widest content, the color grid, fills most of a medium dialog's control column.
     */
    public function testTheGroupDialogPreviewsTheGroupInTheListAndOnATag(): void
    {
        $edit = $this->controller->groupEditor(new Request('GET', '/partials/tags/group-editor', ['id' => '1']))->getBody();

        self::assertStringContainsString('class="modal-content modal-size--md ttag-group-editor"', $edit);
        self::assertStringContainsString('<form id="ttag-group-form" class="modal-form-grid"', $edit);
        self::assertStringContainsString('<span class="ttag-group-dot" style="--ttag-group-color:var(--style-slate)" aria-hidden="true" data-ttag-editor-preview-mark></span>', $edit);
        self::assertMatchesRegularExpression('/data-ttag-editor-preview-name><bdi>Release groups<\/bdi><\/span><span class="ttag-nav-count">1<\/span>/', $edit);
        self::assertStringContainsString('data-ttag-editor-preview-chip data-label="Example Tag"><span class="title-tag-chip" style="--title-tag-color:var(--style-slate)', $edit);

        $fromTag = $this->controller->groupEditor(new Request('GET', '/partials/tags/group-editor', [
            'return' => ['label' => 'Kids', 'group_id' => '0'],
        ]))->getBody();

        self::assertStringContainsString('<span class="ttag-group-dot ttag-group-dot--none" aria-hidden="true" data-ttag-editor-preview-mark></span>', $fromTag);
        self::assertStringContainsString('<span class="ttag-nav-label ttag-editor-preview-unnamed" data-ttag-editor-preview-name>Group Name</span><span class="ttag-nav-count">0</span>', $fromTag);
        self::assertStringContainsString('data-label="Kids"><span class="title-tag-chip"><span class="title-tag-chip-label"><bdi>Kids</bdi></span></span>', $fromTag);

        $posted = $this->controller->saveGroup(new Request('POST', '/ui/tags/groups/save', [], [], [
            'id' => '', 'name' => '', 'color' => 'style-red', 'icon' => 'fa-bolt', 'tag_ids' => ['1', '2'],
        ]))->getBody();

        self::assertStringContainsString('<i class="fa-solid fa-bolt section-nav-item__icon" style="color:var(--style-red)" aria-hidden="true" data-ttag-editor-preview-mark></i>', $posted);
        self::assertStringContainsString('<span class="ttag-nav-count">2</span>', $posted, 'a new group counts the tags it is made for');
    }

    public function testNewGroupAssignsTheSelectedTags(): void
    {
        $dialog = $this->controller->groupEditor(new Request('GET', '/partials/tags/group-editor', ['tag_ids' => ['1', '2']]))->getBody();
        self::assertStringContainsString('name="tag_ids[]" value="1"', $dialog);
        self::assertStringContainsString('name="tag_ids[]" value="2"', $dialog);

        $saved = $this->controller->saveGroup(new Request('POST', '/ui/tags/groups/save', [], [], [
            'id' => '', 'name' => 'Selected', 'color' => 'style-slate', 'tag_ids' => ['1', '2'],
        ]));

        self::assertSame('', $saved->getBody());
        self::assertSame([['2'], ['2']], $this->rows('SELECT group_id FROM tags WHERE id IN (1, 2) ORDER BY id'));
    }

    public function testTitlesDialogListsEachTitleWithAMediaLink(): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (100, 10, '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (100, '/m/10/one.mkv', 'one.mkv', 'mkv', 100, 1, '{$now}')");
        $html = $this->controller->titlesDialog(new Request('GET', '/partials/tags/titles', ['id' => '1']))->getBody();

        self::assertStringContainsString('Anime Titles', $html);
        self::assertStringContainsString('T10', $html);
        self::assertStringContainsString('T11', $html);
        self::assertStringContainsString('class="breakdown-scroll"', $html);
        self::assertStringContainsString('data-ttag-title-sort="files"', $html);
        self::assertStringContainsString('href="/media/title/10/t10"', $html);
        self::assertStringContainsString('data-title="T10" data-year="" data-files="1"', $html);
        self::assertStringContainsString('Showing 2 of 2 titles', $html);
        self::assertStringNotContainsString('&amp;q=T10', $html);
    }

    public function testTitlesDialogShowsTheCapAndTotalAndKeepsTheFullLibraryLink(): void
    {
        $limit = SettingsRegistry::TITLE_TAG_TITLES_DIALOG_LIMIT;
        $now = self::NOW;
        for ($number = 1; $number <= $limit + 3; $number++) {
            $id = 100 + $number;
            $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                VALUES ({$id}, 'A{$id}', 'a{$id}', '/m/{$id}', 'series', '{$now}', '{$now}')");
            $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
                VALUES ({$id}, 1, 'person', '', '{$now}')");
        }
        $html = $this->controller->titlesDialog(new Request('GET', '/partials/tags/titles', ['id' => '1']))->getBody();
        self::assertSame($limit, substr_count($html, 'class="ttag-title-link"'));
        self::assertStringContainsString(sprintf('Showing %d of %d titles', $limit, $limit + 5), $html);
        self::assertMatchesRegularExpression('/href="\/media\?temp_filters=[^"]+">Show in Library<\/a>/', $html);
    }

    public function testDeleteGroupAsksAndSaysWhatItTakesAndWhatStays(): void
    {
        $html = $this->controller->groupEditor(new Request('GET', '/partials/tags/group-editor', ['id' => '1']))->getBody();
        $button = preg_match('#<button[^>]*hx-post="/ui/tags/groups/delete".*?Delete Group</button>#s', $html, $match) === 1 ? $match[0] : '';

        self::assertMatchesRegularExpression('/hx-confirm="[^"]+"/', $button);
        self::assertStringContainsString('data-confirm-title="Delete Group"', $button);
        foreach (DeletedTagGroup::cases() as $line) {
            self::assertStringContainsString($line->text(), html_entity_decode($button));
        }
    }

    /**
     * The page stays: the dialog closes, and the refresh it triggers draws the nav and the pane
     * again in place, where a pane that showed the group shows Ungrouped.
     */
    public function testDeletingAGroupUngroupsItsTagsAndClosesTheDialogInPlace(): void
    {
        $response = $this->controller->deleteGroup(new Request('POST', '/ui/tags/groups/delete', [], [], ['id' => '1']));

        self::assertArrayNotHasKey('HX-Redirect', $response->getHeaders());
        self::assertArrayNotHasKey('HX-Refresh', $response->getHeaders());
        self::assertSame('', $response->getBody());
        self::assertStringContainsString('title-tags-refresh', $response->getHeaders()['HX-Trigger'] ?? '');
        self::assertSame([], $this->rows('SELECT id FROM tag_groups'));
        self::assertSame(['title.tags.changed'], array_column($this->published, 'event_type'));
        self::assertSame([['']], $this->rows("SELECT COALESCE(group_id, '') FROM tags WHERE id = 1"));
        self::assertStringContainsString('This group no longer exists.', $this->controller->groupEditor(new Request('GET', '/partials/tags/group-editor', ['id' => '1']))->getBody());
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $query
     */
    private function routed(string $method, string $path, int $id, array $body = [], array $query = []): Request
    {
        return new Request($method, $path, $query, [], $body, ['id' => (string) $id]);
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }

    /** @return list<list<string>> */
    private function rows(string $sql): array
    {
        $query = $this->db->query($sql);
        self::assertNotFalse($query);
        $rows = [];
        while (is_array($row = $query->fetchArray(SQLITE3_NUM))) {
            $rows[] = array_map(static fn(mixed $value): string => RowCast::string($value), $row);
        }
        $query->finalize();

        return $rows;
    }
}
