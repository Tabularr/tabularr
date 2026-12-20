<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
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
use App\Library\TitleTags\Remote\RemoteTagGateway;
use App\Library\TitleTags\Remote\RemoteTagGatewayRegistry;
use App\Library\TitleTags\Sync\TagNameSmartCaseConverter;
use App\Library\TitleTags\Sync\TagSyncChoices;
use App\Library\TitleTags\Sync\TagSyncEngine;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Library\TitleTags\Sync\TagSyncSettingsRefusal;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TagGroupService;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Scheduling\ScheduleRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Web\Controllers\TitleTagSyncController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\NoBreakText;
use App\Web\Presenters\TagAppsIsland;
use App\Web\Presenters\TagRemoteName;
use App\Web\Presenters\TagSyncDialogPresenter;
use App\Web\Query\TagPageSummaryQuery;
use App\Web\Query\TagSyncDialogQuery;
use App\Web\Security\CsrfService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TagSyncFixture;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\TitleTagControllerState;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * {@see TitleTagSyncController} over the real sync services and the real partials.
 *
 * Sonarr A and Sonarr B both use tag ids 7 to 9 for different tags, so a dialog that reads
 * the wrong instance shows the other one's names and counts.
 */
final class TitleTagSyncControllerTest extends TestCase
{
    use TitleTagControllerState;

    private const string NOW = '2026-09-28 00:00:00';

    /** Sonarr B's settings as its dialog posts them. */
    private const array FORM = [
        'mode' => 'automatic',
        'direction' => 'pull',
        'schedule' => 'with_app',
        'interval_minutes' => '360',
        'scope' => 'except',
        'filters_present' => '1',
        'filters' => [['field' => 'name', 'operator' => 'starts_with', 'value' => '-']],
        'clean_separators' => '1',
        'smart_case' => '1',
        'keep_short_upper' => '1',
        'random_colors' => '0',
        'random_icons' => '0',
        'link_same_names' => '1',
        'remote_delete' => 'archive',
    ];

    private SqliteConnection $db;
    private TitleTagSyncController $controller;
    private TagSyncSettingsService $settings;
    private TagSyncEngine $engine;
    private bool $membershipFromLibrarySync = false;
    /** @var list<array<mixed>> */
    private array $launched = [];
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
        $this->settings = $fixture->settings;
        $this->engine = $fixture->engine;
        $resultHandler = new ResultHandler($logger);
        $groups = new TagGroupService(new TagGroupRepository($main, $logger, $factory), $transaction);

        $taskHandler = self::createStub(TaskHandler::class);
        $taskHandler->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launched[] = $input;

            return Result::successWithArray(['job_id' => 1]);
        });
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('token');
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(function (string $topic, MercureEvent $event): Result {
            $this->published[] = $event->toArray();

            return Result::successWithBool(true);
        });
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $summaryQuery = new TagPageSummaryQuery($main, $logger, $factory, $fixture->settings, $fixture->engine, $groups, $resultHandler);
        $gateway = self::createStub(RemoteTagGateway::class);
        $gateway->method('membershipComesFromLibrarySync')->willReturnCallback(fn(): bool => $this->membershipFromLibrarySync);

        $this->controller = new TitleTagSyncController(
            $fixture->settings,
            $fixture->reapply(),
            $fixture->engine,
            new TagSyncDialogQuery($main, $logger, $factory),
            new TagSyncDialogPresenter(new TagNameSmartCaseConverter()),
            new ScheduleRepository($main, $factory, $logger, resultHandler: new \App\Core\Utils\ResultHandler($logger), ),
            $taskHandler,
            new TagAppsIsland($summaryQuery, $renderer, $csrf, $resultHandler),
            $renderer,
            $csrf,
            $publisher,
            $resultHandler,
            $logger,
            $config,
            new RemoteTagGatewayRegistry(['sonarr' => $gateway]),
            new TaskRegistry(),
        );

        $now = self::NOW;
        $this->write("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'sa', 'Sonarr A', 'sonarr'), (2, 'sb', 'Sonarr B', 'sonarr'), (3, 'td', 'Tdarr', 'tdarr')");
        $this->write("INSERT INTO tags (id, tag_key, label, label_normalized, is_archived, created_at, updated_at) VALUES
            (1, 'kids', 'Kids', 'kids', 0, '{$now}', '{$now}'),
            (3, 'waiting-for-subs', 'Waiting For Subs', 'waiting for subs', 0, '{$now}', '{$now}')");
        $this->write("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count) VALUES
            (1, 'sonarr', '7', 'kids', 4), (1, 'sonarr', '8', '-rawr', 2), (1, 'sonarr', '9', 'waiting-for-subs', 1),
            (2, 'sonarr', '7', 'anime', 9), (2, 'sonarr', '8', 'dont-dl-x265', 5), (2, 'sonarr', '9', 'kids', 2),
            (2, 'sonarr', '10', '-mark', 3), (2, 'sonarr', '12', 'waiting_for_subs', 1)");
        $this->write("INSERT INTO tag_mappings
            (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at) VALUES
            (10, 'inbound', 1, '7', 'kids', 1, 1, '{$now}', '{$now}'),
            (11, 'inbound', 1, '9', 'waiting-for-subs', 3, 1, '{$now}', '{$now}')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** The gateway supplies the hint even for a type that normally reads membership itself. */
    public function testTheScheduleHintReadsTheGateway(): void
    {
        $this->membershipFromLibrarySync = true;
        $html = $this->controller->dialog($this->request('GET', '/partials/tags/sync/2', 2))->getBody();

        self::assertStringContainsString('<span class="option-name">With the Sonarr Sync</span> <span class="option-lines__effect">is fresher, because only that sync reads which titles carry each tag.</span>', $html);
    }

    public function testAMissingGatewayUsesTheIntervalHint(): void
    {
        $this->write("UPDATE connections SET type = 'plex' WHERE id = 2");
        $html = $this->controller->dialog($this->request('GET', '/partials/tags/sync/2', 2))->getBody();

        self::assertStringContainsString('<span class="option-name">With the Plex Sync</span> <span class="option-lines__effect">runs after a scan that refreshes titles from Plex.</span>', $html);
        self::assertStringNotContainsString('is fresher', $html);
    }

    /** Missing connections cannot save settings or start a preview. */
    #[DataProvider('missingConnections')]
    public function testMissingConnections(string $method, mixed $id): void
    {
        $before = $this->databaseRows($this->db);
        /** @var Response $response */
        $response = $this->controller->{$method}(new Request('POST', '/tags', body: ['mode' => 'automatic'], routeParams: ['connectionId' => $id]));
        $message = 'Connection ' . ($id === '999' ? '999' : '0') . ' is not an enabled Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection.';

        self::assertSame([200, [$message], null], [
            $response->getStatusCode(), $this->responseErrors($response), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, [], []], [$this->databaseRows($this->db), $this->published, $this->launched]);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function missingConnections(): iterable
    {
        foreach (['dialog', 'liveSummary', 'save', 'preview'] as $method) {
            foreach (['missing' => null, 'unknown' => '999', 'malformed' => 'bad', 'array' => ['2']] as $kind => $id) {
                yield $method . ' ' . $kind => [$method, $id];
            }
        }
    }

    /**
     * Each refused setting returns its reason without saving the other posted settings.
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidSettings')]
    public function testInvalidSettings(array $input, string $message, bool $reapply): void
    {
        $before = $this->databaseRows($this->db);
        $response = $this->controller->save($this->post('/tags', 2, $input + ['reapply_existing' => $reapply ? '1' : '0']));

        self::assertSame([200, [$message], '#ttag-sync-status', 'outerHTML', null], [
            $response->getStatusCode(), $this->responseErrors($response),
            $response->getHeaders()['HX-Retarget'] ?? null, $response->getHeaders()['HX-Reswap'] ?? null,
            $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, [], []], [$this->databaseRows($this->db), $this->published, $this->launched]);
    }

    /** @return iterable<string, array{array<string, mixed>, string, bool}> */
    public static function invalidSettings(): iterable
    {
        $cases = [
            'mode' => [['mode' => 'bad'], 'Choose Off, Review, or Automatic for the mode.'],
            'direction' => [['direction' => 'bad'], 'Choose Pull or Both Ways for the direction.'],
            'schedule' => [['schedule' => 'bad'], 'Choose the sync of the connection or Own Schedule for the schedule.'],
            'interval' => [['interval_minutes' => '1.5'], 'The interval must be a whole number of minutes above 0.'],
            'scope' => [['scope' => 'bad'], 'Choose All, All Except, or Only Matching for the tags.'],
            'delete' => [['remote_delete' => 'bad'], 'Choose Archive, Keep, or Delete for a tag deleted in the linked connection.'],
            'visibility' => [['show_in_media_panel' => 'bad'], 'Media Panel must be on or off.'],
            'color source' => [['color_source' => 'bad'], 'Choose None, Random, Follow Group, or Color for color.'],
            'icon source' => [['icon_source' => 'bad'], 'Choose None, Random, Follow Group, or Icon for icon.'],
            'filters' => [['scope' => 'only', 'filters_present' => '1'], 'Only Matching needs at least one filter.'],
        ];
        foreach ($cases as $name => [$input, $message]) {
            foreach ([false, true] as $reapply) {
                yield $name . ($reapply ? ' reapply' : ' save') => [$input, $message, $reapply];
            }
        }
    }

    /** Invalid preview choices cannot be confirmed into settings or links. */
    #[DataProvider('invalidChoices')]
    public function testInvalidChoices(string $method, mixed $choices, string $message): void
    {
        $before = $this->databaseRows($this->db);
        /** @var Response $response */
        $response = $this->controller->{$method}($this->post('/tags', 2, self::FORM + ['choices' => $choices]));

        self::assertSame([200, [$message], null], [
            $response->getStatusCode(), $this->responseErrors($response), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, [], []], [$this->databaseRows($this->db), $this->published, $this->launched]);
    }

    /** @return iterable<string, array{string, mixed, string}> */
    public static function invalidChoices(): iterable
    {
        $cases = [
            'scalar' => ['bad', 'The preview choices must be a list.'],
            'row' => [['bad'], 'Each preview choice needs a connection tag.'],
            'key' => [[['key' => []]], 'Each preview choice needs a connection tag.'],
            'rename and link' => [[['key' => '7', 'label' => 'Anime', 'link' => '1']], 'Rename or link "7", not both.'],
            'not UTF-8' => [[['key' => '7', 'label' => "Caf\xe9"]], 'A tag name must be valid UTF-8 text.'],
            'control beside a byte that is not UTF-8' => [[['key' => '7', 'label' => "a\t\xe9"]], 'A tag name must be valid UTF-8 text.'],
            'control' => [[['key' => '7', 'label' => "a\tb"]], 'A tag name cannot contain control characters.'],
            'long name' => [[['key' => '7', 'label' => str_repeat('x', 81)]], 'A tag name is 80 characters or fewer.'],
        ];
        foreach (['preview', 'confirm'] as $method) {
            foreach ($cases as $name => [$choices, $message]) {
                yield $method . ' ' . $name => [$method, $choices, $message];
            }
        }
    }

    public function testTheDialogRendersEveryRowWithTheSavedSettings(): void
    {
        self::assertTrue($this->settings->save(2, ['schedule' => 'own'] + self::input())->isSuccess());

        $html = $this->controller->dialog($this->request('GET', '/partials/tags/sync/2', 2))->getBody();

        self::assertStringContainsString('<bdi>Sonarr B</bdi> sync settings', $html);
        self::assertStringContainsString('data-ttag-sync-appearance="color"', $html);
        self::assertStringContainsString('data-ttag-editor-icon-grid', $html);
        self::assertStringContainsString('modal-form-grid modal-form-grid--described', $html);
        foreach (['Mode', 'Direction', 'Schedule', 'Tags', 'Separators', 'Smart Case', 'Name Preview', 'New Tag Color', 'New Tag Icon', 'Link Same-Named Tags', 'Deleted in Sonarr'] as $label) {
            self::assertStringContainsString('<span class="modal-form-label"', $html, $label);
            self::assertStringContainsString('>' . $label . '</span>', $html, $label);
        }
        self::assertStringContainsString('<input type="hidden" name="mode" value="automatic">', $html);
        self::assertStringContainsString('<input type="hidden" name="scope" value="except">', $html);
        self::assertStringContainsString('name="filters[0][value]" value="-"', $html);
        self::assertStringContainsString('&quot;name&quot;:&quot;interval_minutes&quot;,&quot;options&quot;:[{&quot;value&quot;:&quot;30&quot;,&quot;label&quot;:&quot;30 minutes&quot;}', $html);
        self::assertStringContainsString('&quot;value&quot;:&quot;360&quot;,&quot;className&quot;:&quot;combobox--sm&quot;', $html);
        self::assertStringContainsString('Next run', $html);
        self::assertStringContainsString('Pull from Sonarr', $html);
        // The summary and the name preview read Sonarr B's catalog, not Sonarr A's.
        self::assertStringContainsString('Imports 4 of 5 tags.', $html);
        self::assertStringContainsString('1 matches a filter.', $html);
        self::assertStringContainsString('<span class="ttag-sync-name-value">dont-dl-x265</span>', $html);
        self::assertStringContainsString('Dont DL x265', $html);
        self::assertStringNotContainsString('-rawr', $html);
        // B's kids joins the tag Sonarr A links under the same name.
        self::assertStringContainsString('which Sonarr A links.', $html);
    }

    public function testTheDialogSelectsNoColorOrIconWhileNoneIsSaved(): void
    {
        $html = $this->controller->dialog($this->request('GET', '/partials/tags/sync/2', 2))->getBody();

        self::assertStringContainsString('<input type="hidden" name="color_source" value="none">', $html);
        self::assertStringContainsString('<input type="hidden" name="icon_source" value="none">', $html);
        self::assertStringContainsString('<input type="hidden" name="color" value="" data-ttag-editor-color>', $html);
        self::assertStringContainsString('<input type="hidden" name="icon" value="" data-ttag-editor-icon>', $html);
        self::assertStringNotContainsString('ttag-swatch is-selected', $html);
    }

    public function testTheDialogSelectsTheSavedColor(): void
    {
        self::assertTrue($this->settings->save(2, ['color_source' => 'custom', 'color' => 'style-teal'] + self::input())->isSuccess());

        $html = $this->controller->dialog($this->request('GET', '/partials/tags/sync/2', 2))->getBody();

        self::assertStringContainsString('<input type="hidden" name="color" value="style-teal" data-ttag-editor-color>', $html);
        self::assertMatchesRegularExpression('/class="ttag-swatch is-selected"[^>]*data-color="style-teal"/', $html);
    }

    /**
     * A connection whose tags were never read, as on a new install before its first scan, offers
     * to read them now, and the read is a preview run of Sync Title Tags scoped to it, which
     * reads the app and applies no plan whatever the mode.
     */
    public function testANeverReadConnectionOffersToReadItsTagsInTheBackground(): void
    {
        $this->write("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'sc', 'Sonarr C', 'sonarr')");

        $dialog = $this->controller->dialog($this->request('GET', '/partials/tags/sync/5', 5))->getBody();

        self::assertStringContainsString('Tabularr has not read the tags of Sonarr C yet. Read Tags Now reads them once in the background and imports none of them, whatever the mode.', $dialog);
        self::assertStringContainsString('The titles that carry each tag are counted once a library scan has found them, so before the first library scan each tag counts no titles.', $dialog);
        self::assertStringContainsString('hx-post="/ui/tags/sync/5/read"', $dialog);
        self::assertStringNotContainsString('A sync reads them first', $dialog);

        $reading = $this->controller->readTags($this->post('/ui/tags/sync/5/read', 5, self::FORM))->getBody();

        self::assertSame([
            'task_key' => TaskKeys::of(SyncTitleTagsSystemTask::class),
            'trigger_source' => 'manual',
            'options' => ['connection_ids' => [5], 'dry_run' => true],
        ], $this->launched[count($this->launched) - 1] ?? null);
        self::assertStringContainsString('data-ttag-read-job="1"', $reading);
        self::assertStringContainsString('Tabularr is reading the tags of Sonarr C now. They show here when the read ends.', $reading);
        self::assertStringNotContainsString('hx-post="/ui/tags/sync/5/read"', $reading);
        self::assertSame(TagSyncMode::Off, $this->mode(5), 'the read saves nothing');
    }

    /** A connection that was read offers no read: one with tags shows them, one without says it has none. */
    public function testAReadConnectionOffersNoRead(): void
    {
        $this->write("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'sc', 'Sonarr C', 'sonarr')");
        self::assertTrue($this->settings->recordRun(5, null)->isSuccess());

        $empty = $this->controller->dialog($this->request('GET', '/partials/tags/sync/5', 5))->getBody();
        $read = $this->controller->dialog($this->request('GET', '/partials/tags/sync/2', 2))->getBody();

        self::assertStringContainsString('Sonarr C has no tags. The titles that carry each tag are counted once a library scan has found them', $empty);
        self::assertStringNotContainsString('/read"', $empty);
        self::assertStringNotContainsString('/read"', $read);
        self::assertStringContainsString('ttag-sync-names', $read);
    }

    /**
     * A connection whose last read failed before any tag was read says so with the reason and
     * offers to read it again, rather than saying the app has no tags, because the app's tags are
     * not known.
     */
    public function testAConnectionWhoseLastReadFailedOffersToReadAgain(): void
    {
        $this->write("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'sc', 'Sonarr C', 'sonarr')");
        self::assertTrue($this->settings->recordRun(5, 'Sonarr C did not answer.')->isSuccess());

        $dialog = $this->controller->dialog($this->request('GET', '/partials/tags/sync/5', 5))->getBody();

        self::assertStringContainsString('Tabularr could not read the tags of Sonarr C when it last tried. Read Tags Now tries again in the background and imports none of them, whatever the mode.', $dialog);
        self::assertStringContainsString('Sonarr C did not answer.', $dialog);
        self::assertStringContainsString('hx-post="/ui/tags/sync/5/read"', $dialog);
        self::assertStringNotContainsString('Sonarr C has no tags', $dialog);
    }

    public function testTheSummaryFollowsUnsavedSettingsAndShowsARefusalInPlace(): void
    {
        $all = $this->controller->liveSummary($this->post('/partials/tags/sync/2/live', 2, ['scope' => 'all'] + self::FORM))->getBody();
        $invalid = $this->controller->liveSummary($this->post('/partials/tags/sync/2/live', 2, [
            'filters' => [['field' => 'name', 'operator' => 'starts_with', 'value' => '']],
        ] + self::FORM))->getBody();

        self::assertStringContainsString('Imports 5 of 5 tags.', $all);
        self::assertStringContainsString('id="ttag-sync-names" hx-swap-oob="innerHTML"', $all);
        self::assertStringContainsString('callout callout--warning callout--sm', $invalid);
        self::assertStringContainsString('needs a <span class="option-name">Name</span> value', $invalid);
        self::assertStringNotContainsString('hx-swap-oob', $invalid);
        self::assertSame(TagSyncMode::Off, $this->mode(2), 'the summary saves nothing');
    }

    public function testPreviewCarriesTheMissingFilterReasonToItsWarningCallout(): void
    {
        $html = $this->preview(['scope' => 'only', 'filters' => []] + self::FORM, [])->getBody();
        self::assertStringContainsString('callout callout--warning callout--sm ttag-preview-notice', $html);
        self::assertStringContainsString('Only Matching needs at least one filter.', $html);
    }

    public function testPreviewWarningUsesTheTypedReasonRegardlessOfMessageWording(): void
    {
        $connection = $this->settings->connection(2);
        self::assertTrue($connection->isSuccess());
        $data = [
            'connection' => $connection->getValue(), 'input' => [], 'choices' => TagSyncChoices::none(),
            'show' => 'all', 'search' => '', 'origin' => 'settings', 'csrfToken' => 'token',
            'message' => 'Add a filter before importing matching tags.',
            'refusalReason' => TagSyncSettingsRefusal::MissingFilters,
        ];
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('partials/settings/tags/sync-preview.php', $data);
        self::assertStringContainsString('callout callout--warning callout--sm ttag-preview-notice', $html);
        self::assertStringContainsString('Add a filter before importing matching tags.', $html);
        $data['refusalReason'] = null;
        $data['message'] = 'Only Matching needs at least one filter.';
        $html = $renderer->render('partials/settings/tags/sync-preview.php', $data);
        self::assertStringNotContainsString('callout callout--warning callout--sm ttag-preview-notice', $html);
        self::assertStringContainsString('callout callout--danger callout--sm ttag-preview-notice', $html);
    }

    public function testSyncDialogSavesImportVisibilityAndMarksTheSelectedChoice(): void
    {
        $this->controller->save($this->post('/ui/tags/sync/2', 2, ['show_in_media_panel' => '0']));
        self::assertFalse($this->settings->settingsFor(2)->getValue()->showInMediaPanel);
        $html = $this->controller->dialog($this->request('GET', '/partials/tags/sync/2', 2))->getBody();
        self::assertStringContainsString('name="show_in_media_panel" value="0"', $html);
        self::assertMatchesRegularExpression('/data-name="show_in_media_panel" data-value="0"\s+aria-pressed="true">Hidden/', $html);
        self::assertStringContainsString('Existing tags keep their visibility.', $html);
        $this->controller->save($this->post('/ui/tags/sync/2', 2, ['smart_case' => '1']));
        self::assertFalse($this->settings->settingsFor(2)->getValue()->showInMediaPanel);
    }

    public function testSaveStoresEveryKeyAndClosesTheDialog(): void
    {
        self::assertTrue($this->settings->save(2, ['mode' => 'review', 'scope' => 'except', 'filters' => [['field' => 'name', 'operator' => 'is', 'value' => 'x']]])->isSuccess());
        $form = ['mode' => 'review', 'scope' => 'all', 'filters_present' => '1', 'direction' => 'both', 'random_icons' => '1'];

        $response = $this->controller->save($this->post('/ui/tags/sync/2', 2, $form));

        self::assertSame('{"ttag-sync-changed":null}', $response->getHeaders()['HX-Trigger'] ?? null);
        self::assertStringContainsString('<div id="ctx-dialog-anchor" hx-swap-oob="innerHTML"></div>', $response->getBody());
        self::assertMatchesRegularExpression('/data-connection-id="2">.*?Settings saved/s', $response->getBody());
        $saved = $this->settings->settingsFor(2)->getValue();
        self::assertSame([], $saved->filters->toArray(), 'removing the last row saves no filter');
        self::assertSame('both', $saved->direction->value);
        self::assertTrue($saved->randomIcons);
        self::assertSame(['title.tags.changed'], array_column($this->published, 'event_type'), 'another open tab learns of the save');
    }

    public function testReapplyChangesOnlyTagsCreatedByThisSyncAndLeavesDisabledValues(): void
    {
        self::assertTrue($this->settings->save(2, ['mode' => 'automatic'])->isSuccess());
        $imported = $this->engine->apply(2);
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        $animeId = RowCast::int($this->db->querySingle("SELECT tag_id FROM tag_mappings WHERE connection_id = 2 AND remote_key = '7'"));
        $markId = RowCast::int($this->db->querySingle("SELECT tag_id FROM tag_mappings WHERE connection_id = 2 AND remote_key = '10'"));
        self::assertSame(2, RowCast::int($this->db->querySingle("SELECT created_by_sync_connection_id FROM tags WHERE id = {$markId}")));
        self::assertNull($this->db->querySingle('SELECT created_by_sync_connection_id FROM tags WHERE id = 1'));

        $now = self::NOW;
        $this->write("UPDATE tags SET label = 'pmm_tag', label_normalized = 'pmm_tag', color = '#abcdef', icon = NULL WHERE id = {$markId}");
        $this->write("UPDATE tags SET label = 'pmm_helper', label_normalized = 'pmm_helper' WHERE id = {$animeId}");
        $this->write("INSERT INTO tag_mappings (connection_id, remote_key, remote_name, direction, tag_id, created_at, updated_at)
            VALUES (1, '8', '-rawr', 'inbound', {$animeId}, '{$now}', '{$now}')");

        $dialog = $this->controller->dialog($this->request('GET', '/partials/tags/sync/2', 2))->getBody();
        self::assertStringContainsString('Reapply to 3 existing tags', $dialog);
        self::assertStringContainsString('data-ttag-sync-reapply-warning role="alert" hidden', $dialog);
        $dom = new \DOMDocument();
        @$dom->loadHTML($dialog);
        $xpath = new \DOMXPath($dom);
        $footerWarnings = $xpath->query('//div[contains(@class, "modal-footer")]//div[@data-ttag-sync-reapply-warning]');
        $bodyWarnings = $xpath->query('//div[contains(@class, "modal-body")]//div[@data-ttag-sync-reapply-warning]');
        self::assertInstanceOf(\DOMNodeList::class, $footerWarnings);
        self::assertInstanceOf(\DOMNodeList::class, $bodyWarnings);
        self::assertSame(1, $footerWarnings->length);
        self::assertSame(0, $bodyWarnings->length);

        $response = $this->controller->save($this->post('/ui/tags/sync/2', 2, [
            'mode' => 'automatic', 'clean_separators' => '1', 'smart_case' => '1',
            'keep_short_upper' => '1', 'random_colors' => '1', 'random_icons' => '1',
            'reapply_existing' => '1',
        ]));
        self::assertSame('{"ttag-sync-changed":null}', $response->getHeaders()['HX-Trigger'] ?? null);
        self::assertStringContainsString('3 tag(s) updated', $response->getBody());
        $mark = $this->db->querySingle("SELECT label, color, icon FROM tags WHERE id = {$markId}", true);
        self::assertIsArray($mark);
        self::assertSame('PMM Tag', $mark['label']);
        self::assertNotSame('#abcdef', $mark['color']);
        self::assertNotNull($mark['icon']);
        self::assertSame('pmm_helper', $this->db->querySingle("SELECT label FROM tags WHERE id = {$animeId}"));
        self::assertSame('Kids', $this->db->querySingle('SELECT label FROM tags WHERE id = 1'));

        $off = $this->controller->save($this->post('/ui/tags/sync/2', 2, [
            'mode' => 'automatic', 'clean_separators' => '0', 'smart_case' => '0',
            'keep_short_upper' => '0', 'random_colors' => '0', 'random_icons' => '0',
            'reapply_existing' => '1',
        ]));
        self::assertSame('{"ttag-sync-changed":null}', $off->getHeaders()['HX-Trigger'] ?? null);
        self::assertSame($mark, $this->db->querySingle("SELECT label, color, icon FROM tags WHERE id = {$markId}", true));
    }

    public function testSpecificAppearanceImportsAndReappliesToCreatedTags(): void
    {
        self::assertTrue($this->settings->save(2, [
            'color_source' => 'custom', 'color' => '#12ab34',
            'icon_source' => 'custom', 'icon' => 'fa-star',
        ] + self::input())->isSuccess());
        $imported = $this->engine->apply(2);
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        $created = $this->db->querySingle("SELECT id, color, icon FROM tags WHERE created_by_sync_connection_id = 2 LIMIT 1", true);
        self::assertIsArray($created);
        self::assertIsInt($created['id']);
        self::assertSame('#12ab34', $created['color']);
        self::assertSame('fa-star', $created['icon']);
        $response = $this->controller->save($this->post('/ui/tags/sync/2', 2, [
            'mode' => 'automatic', 'color_source' => 'custom', 'color' => 'style-teal',
            'icon_source' => 'custom', 'icon' => 'fa-shield', 'reapply_existing' => '1',
        ]));
        self::assertSame('{"ttag-sync-changed":null}', $response->getHeaders()['HX-Trigger'] ?? null);
        self::assertSame('style-teal', $this->db->querySingle('SELECT color FROM tags WHERE id = ' . $created['id']));
        self::assertSame('fa-shield', $this->db->querySingle('SELECT icon FROM tags WHERE id = ' . $created['id']));
        $dialog = $this->controller->dialog($this->request('GET', '/partials/tags/sync/2', 2))->getBody();
        self::assertStringContainsString('name="color" value="style-teal"', $dialog);
        self::assertStringContainsString('name="icon" value="fa-shield"', $dialog);
        self::assertStringContainsString('name="color_source" value="custom"', $dialog);
        self::assertStringContainsString('name="icon_source" value="custom"', $dialog);
    }

    public function testARefusedSaveAnswersInTheStatusLine(): void
    {
        self::assertTrue($this->settings->save(2, ['mode' => 'review'])->isSuccess());

        $response = $this->controller->save($this->post('/ui/tags/sync/2', 2, ['scope' => 'only', 'filters_present' => '1'] + ['mode' => 'review']));

        self::assertSame('#ttag-sync-status', $response->getHeaders()['HX-Retarget'] ?? null);
        self::assertStringContainsString('Only Matching needs at least one filter.', $response->getBody());
        self::assertSame('all', $this->settings->settingsFor(2)->getValue()->scope->value);
        self::assertSame([], $this->published);
    }

    /** Save of a connection leaving Off opens the preview over the dialog and saves nothing. */
    public function testSavingAConnectionOnFromOffOpensThePreviewFirst(): void
    {
        $response = $this->controller->save($this->post('/ui/tags/sync/2', 2, self::FORM));

        self::assertSame('#ttag-sync-preview-layer', $response->getHeaders()['HX-Retarget'] ?? null);
        self::assertStringContainsString('Sonarr B preview', $response->getBody());
        self::assertStringContainsString('Import 4 tags', $response->getBody());
        self::assertStringContainsString('name="scope" value="except"', $response->getBody(), 'the preview carries the unsaved settings');
        self::assertSame(TagSyncMode::Off, $this->mode(2));
        self::assertSame([], $this->published, 'a preview changes nothing');
    }

    public function testACardTurningOnFromOffOpensSettingsWithTheChosenMode(): void
    {
        $response = $this->controller->setMode($this->post('/ui/tags/sync/2/mode', 2, ['mode' => 'automatic']));

        self::assertSame('#ctx-dialog-anchor', $response->getHeaders()['HX-Retarget'] ?? null);
        self::assertStringContainsString('<bdi>Sonarr B</bdi> sync', $response->getBody());
        self::assertStringContainsString('<input type="hidden" name="mode" value="automatic">', $response->getBody());
        self::assertMatchesRegularExpression('/data-name="mode" data-value="automatic"\s+aria-pressed="true"/', $response->getBody());
        self::assertStringContainsString('Imports 5 of 5 tags.', $response->getBody());
        self::assertStringNotContainsString('disabled title="Choose Review or Automatic to preview a sync."', $response->getBody());
        self::assertSame(TagSyncMode::Off, $this->mode(2));
    }

    /**
     * The answer brings the cards along so they show Off while settings are open.
     */
    public function testTheTurnOnSettingsBringTheCardsAlongOutOfBand(): void
    {
        $body = $this->controller->setMode($this->post('/ui/tags/sync/2/mode', 2, ['mode' => 'review']))->getBody();

        self::assertStringContainsString('<bdi>Sonarr B</bdi> sync', $body);
        self::assertStringContainsString('<input type="hidden" name="mode" value="review">', $body);
        self::assertStringContainsString('<div id="ttag-apps" class="ttag-apps" hx-swap-oob="true"', $body);
        self::assertMatchesRegularExpression(
            '/data-connection-id="2">.*?aria-pressed="true"[^>]*hx-vals="\{&quot;mode&quot;:&quot;off&quot;\}"/s',
            $body,
        );
    }

    public function testAnEmptyPreviewListSaysWhyItIsEmpty(): void
    {
        $this->write("INSERT INTO tag_mappings
            (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at) VALUES
            (12, 'inbound', 1, '8', '-rawr', 1, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $linked = $this->controller->preview($this->post('/ui/tags/sync/1/preview', 1, ['mode' => 'automatic', 'from' => 'settings']))->getBody();
        $searched = $this->preview(self::FORM, ['q' => 'nothing-by-this-name'])->getBody();
        $emptyList = $this->preview(self::FORM, ['show' => 'changed'])->getBody();

        self::assertStringContainsString('The sync finds nothing new in Sonarr.', $linked);
        self::assertStringContainsString('No tag of Sonarr matches the search.', $searched);
        self::assertStringContainsString('No tag of Sonarr is in this list.', $emptyList);
    }

    public function testAModeChangeBetweenOnModesSavesAtOnceAndAnUnknownOneIsRefused(): void
    {
        self::assertTrue($this->settings->save(1, ['mode' => 'review'])->isSuccess());

        $toAutomatic = $this->controller->setMode($this->post('/ui/tags/sync/1/mode', 1, ['mode' => 'automatic']));
        $unknown = $this->controller->setMode($this->post('/ui/tags/sync/1/mode', 1, ['mode' => 'sometimes']));
        $toOff = $this->controller->setMode($this->post('/ui/tags/sync/1/mode', 1, ['mode' => 'off']));

        self::assertArrayNotHasKey('HX-Retarget', $toAutomatic->getHeaders());
        self::assertMatchesRegularExpression('/data-connection-id="1">.*?Choose <span class="option-name">Off<\/span>, <span class="option-name">Review<\/span>, or <span class="option-name">Automatic<\/span>\./s', $unknown->getBody());
        self::assertSame('{"ttag-sync-changed":null}', $toOff->getHeaders()['HX-Trigger'] ?? null);
        self::assertSame(TagSyncMode::Off, $this->mode(1));
        self::assertCount(2, $this->published, 'each saved mode tells the other tabs, and the refused one does not');
    }

    /** Each row choice redraws the preview with it staged, and Undo drops it. */
    public function testThePreviewStagesRowChoicesAndUndoDropsOne(): void
    {
        $plain = $this->preview(self::FORM, [])->getBody();
        self::assertStringContainsString('Waiting For Subs (Sonarr B)', $plain);
        self::assertStringContainsString('Name taken', $plain);
        self::assertStringContainsString('Link Instead', $plain);
        self::assertStringContainsString('Skipped by filter 1: name starts with <code class="code-token">-</code>', $plain);

        $choices = [
            'a' => ['key' => '12', 'link' => '3'],
            'b' => ['key' => '8', 'label' => 'No x265'],
            'c' => ['key' => '10', 'import' => '1'],
        ];
        $staged = $this->preview(self::FORM, ['choices' => $choices])->getBody();

        self::assertStringContainsString('Linked by you', $staged);
        self::assertStringContainsString('No x265', $staged);
        self::assertStringContainsString('Renamed by you', $staged);
        self::assertStringContainsString('Imported by you', $staged);
        self::assertStringContainsString('Import 5 tags', $staged);
        $key = TagSyncChoices::formKey('12');
        self::assertStringContainsString('name="choices[' . $key . '][link]" value="3"', $staged);
        self::assertSame($this->plan(self::FORM, $choices), $this->fingerprintIn($staged));

        $undone = $this->preview(self::FORM, ['choices' => $choices, 'clear' => '12'])->getBody();
        self::assertStringNotContainsString('name="choices[' . $key . '][link]"', $undone);
        self::assertStringContainsString('Waiting For Subs (Sonarr B)', $undone);
    }

    public function testThePreviewListsOneRowFilterAndSearch(): void
    {
        $skipped = $this->preview(self::FORM, ['show' => 'skipped'])->getBody();
        $search = $this->preview(self::FORM, ['q' => 'DONT'])->getBody();

        self::assertStringContainsString(TagRemoteName::html('-mark'), $skipped);
        self::assertStringNotContainsString(TagRemoteName::html('anime'), $skipped);
        self::assertStringContainsString(TagRemoteName::html('dont-dl-x265'), $search);
        self::assertStringNotContainsString(TagRemoteName::html('anime'), $search);
    }

    /**
     * The confirm writes the previewed plan with its choices, records the run and queues the
     * reconcile.
     */
    public function testTheConfirmAppliesThePlanThePreviewShowed(): void
    {
        $choices = ['a' => ['key' => '12', 'link' => '3'], 'c' => ['key' => '10', 'import' => '1']];
        $fingerprint = $this->fingerprintIn($this->preview(self::FORM, ['choices' => $choices])->getBody());

        $response = $this->controller->confirm($this->post('/ui/tags/sync/2/confirm', 2, self::FORM + [
            'from' => 'settings',
            'choices' => $choices,
            'fingerprint' => $fingerprint,
        ]));

        self::assertSame('#ttag-apps', $response->getHeaders()['HX-Retarget'] ?? null);
        self::assertSame('{"ttag-sync-changed":null}', $response->getHeaders()['HX-Trigger'] ?? null);
        self::assertMatchesRegularExpression('/data-connection-id="2">.*?5 tags imported/s', $response->getBody());
        self::assertStringContainsString('<div id="ctx-dialog-anchor" hx-swap-oob="innerHTML"></div>', $response->getBody());
        self::assertSame(TagSyncMode::Automatic, $this->mode(2));
        self::assertNotNull($this->settings->settingsFor(2)->getValue()->lastRunAt);
        self::assertSame(3, RowCast::int($this->db->querySingle("SELECT tag_id FROM tag_mappings WHERE connection_id = 2 AND remote_key = '12'")));
        self::assertSame(1, RowCast::int($this->db->querySingle("SELECT tag_id FROM tag_mappings WHERE connection_id = 2 AND remote_key = '9'")));
        self::assertSame(5, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM tag_mappings WHERE connection_id = 2')));
        self::assertSame(['title.tags.changed'], array_column($this->published, 'event_type'));
        self::assertSame([[
            'task_key' => TaskKeys::of(SyncTitleTagsSystemTask::class),
            'trigger_source' => 'manual',
            'options' => ['connection_ids' => [2]],
        ]], $this->launched);
    }

    public function testAConfirmAfterTheAppChangedWritesNothingAndShowsTheNewPreview(): void
    {
        $fingerprint = $this->fingerprintIn($this->preview(self::FORM, [])->getBody());
        $this->write("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count) VALUES (2, 'sonarr', '13', 'hdr', 1)");

        $response = $this->controller->confirm($this->post('/ui/tags/sync/2/confirm', 2, self::FORM + [
            'from' => 'settings',
            'fingerprint' => $fingerprint,
        ]));

        self::assertStringContainsString(NoBreakText::html(TagSyncEngine::CHANGED_SINCE_PREVIEW), $response->getBody());
        self::assertStringContainsString('callout callout--warning callout--sm ttag-preview-notice', $response->getBody());
        self::assertStringContainsString(TagRemoteName::html('hdr'), $response->getBody());
        self::assertNotSame($fingerprint, $this->fingerprintIn($response->getBody()));
        self::assertSame(0, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM tag_mappings WHERE connection_id = 2')));
        self::assertSame(TagSyncMode::Off, $this->mode(2));
        self::assertSame([], $this->launched);
        self::assertSame([], $this->published);
    }

    public function testAConnectionTheSyncDoesNotServeGetsAnErrorDialog(): void
    {
        $html = $this->controller->dialog($this->request('GET', '/partials/tags/sync/3', 3))->getBody();

        self::assertStringContainsString('callout--danger', $html);
        self::assertStringContainsString('is not an enabled Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection', $html);
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, mixed> $extra
     */
    private function preview(array $form, array $extra): Response
    {
        return $this->controller->preview($this->post('/ui/tags/sync/2/preview', 2, $form + ['from' => 'settings'] + $extra));
    }

    /**
     * The fingerprint of the plan the engine builds for `$form` and `$choices`.
     *
     * @param array<string, mixed> $form
     * @param array<string, array<string, string>> $choices
     */
    private function plan(array $form, array $choices): string
    {
        $input = self::input($form);
        $parsed = TagSyncChoices::fromArray($choices);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $plan = $this->engine->preview(2, $input, $parsed->getValue());
        self::assertTrue($plan->isSuccess(), $plan->getMessage());

        return $plan->getValue()->fingerprint();
    }

    /**
     * The form as {@see TagSyncSettingsService::save()} reads it, without the marker the
     * controller consumes.
     *
     * @param array<string, mixed> $form
     * @return array<string, mixed>
     */
    private static function input(array $form = self::FORM): array
    {
        unset($form['filters_present']);

        return $form;
    }

    private function fingerprintIn(string $html): string
    {
        if (preg_match('/name="fingerprint" value="([0-9a-f]{64})"/', $html, $match) !== 1) {
            self::fail('The preview carries no fingerprint.');
        }

        return $match[1];
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, int $connectionId, array $body): Request
    {
        return new Request('POST', $path, body: $body, routeParams: ['connectionId' => (string) $connectionId]);
    }

    private function request(string $method, string $path, int $connectionId): Request
    {
        return new Request($method, $path, routeParams: ['connectionId' => (string) $connectionId]);
    }

    private function mode(int $connectionId): TagSyncMode
    {
        $settings = $this->settings->settingsFor($connectionId);
        self::assertTrue($settings->isSuccess(), $settings->getMessage());

        return $settings->getValue()->mode;
    }

    private function write(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
