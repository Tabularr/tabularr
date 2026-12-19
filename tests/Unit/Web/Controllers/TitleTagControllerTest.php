<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\LibraryRepository;
use App\Library\TitleTags\Models\TitleTagRulePreview;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Library\TitleTags\TitleTagConfigurationTransfer;
use App\Library\TitleTags\TitleTagMappingExclusionRepository;
use App\Library\TitleTags\TitleTagMappingExclusionService;
use App\Library\TitleTags\TitleTagPolicyService;
use App\Library\TitleTags\TitleTagRuleConditionValidator;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagRuleService;
use App\MediaTable\Presets\FilterValueChoicesReader;
use App\MediaTable\Presets\UiPresetRepository;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Controllers\TitleTagController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\TitleTagStrip;
use App\Web\PresetPreview\ShippedExtensionGroups;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\MediaTableTitleTagRuleMatcher;
use App\Web\Query\TagEditorQuery;
use App\Web\Query\TagViewDefinitionRow;
use App\Web\Query\TagViewPage;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Security\CsrfService;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\TitleModalArt;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\RecordingRemoteTagGateway;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\TagSyncFixture;
use Tests\Support\TitleAppTagEditFixture;
use Tests\Support\TitleTagConfigurationTransferFixture;
use Tests\Support\TitleTagControllerState;
use Tests\Support\TitleTagPolicyFixture;

/**
 * {@see TitleTagController}: the Result to Response contract of every route it keeps.
 *
 * An action on the Title Tags page answers with the pane it was taken on, the nav and the
 * cards. A dialog's save that fails answers 422 with its reason as JSON, and a menu action
 * that fails answers the pane with the reason above its rows. Only the boundaries are
 * doubled: CSRF, Mercure and `Config`. The views render for real, and every render is
 * recorded, so a test reads the pane's data as well as its markup.
 */
final class TitleTagControllerTest extends TestCase
{
    use TitleTagControllerState;

    use ProvidesDefaultExtensionGroups;

    private const string CSRF = 'tag-token';

    private SqliteConnection $db;
    private TitleTagController $controller;
    private RecordingRemoteTagGateway $gateway;
    /** @var list<array{template: string, data: array<string, mixed>}> */
    private array $rendered = [];
    /** @var list<string> */
    private array $publishedTopics = [];
    private \App\Web\Controllers\TitleTagStarterController $starterController;
    private \App\Web\Repositories\StarterRuleRepository $starters;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $resultHandler = new ResultHandler($logger);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();

        $transaction = new MediaWriteTransaction($mainDatabase, $logger, $factory);
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturn('chips');
        $config->method('settingInt')->willReturn(15);
        $fixture = TagSyncFixture::create($mainDatabase, $logger, $factory, $transaction, $config);
        $owedPushes = $fixture->stack->sends;

        $servarrLookups = self::createStub(MediaManagerLookupRepository::class);
        $servarrLookups->method('loadTagMapsByType')->willReturn(Result::successWithArray([]));
        $servarrLookups->method('loadCustomFormatMapsByType')->willReturn(Result::successWithArray([]));
        $servarrLookups->method('loadConnectionTypeMap')->willReturn(Result::successWithArray([]));
        $matcher = new MediaTableTitleTagRuleMatcher(
            $mainDatabase,
            $logger,
            $factory,
            new MediaTableQueryBuilder(new FilterConditionBuilder()),
            new MediaFilterRuleResolver(
                $servarrLookups,
                $logger,
                $this->extensionGroups(),
                new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
                $fixture->tagRepository,
            ),
            FixedLibraryRegistry::of([]),
        );
        $ruleService = new TitleTagRuleService(
            new TitleTagRuleRepository($mainDatabase, $logger, $factory, resultHandler: new \App\Core\Utils\ResultHandler($logger), ),
            $fixture->tagRepository,
            $matcher,
            $transaction,
            $fixture->stack->changes,
            $this->extensionGroups(),
        );

        $record = function (string $template, array $data): void {
            /** @var array<string, mixed> $data */
            $this->rendered[] = ['template' => $template, 'data' => $data];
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

        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn(self::CSRF);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(function (string $topic): Result {
            $this->publishedTopics[] = $topic;

            return Result::success('published');
        });

        $appDir = self::createStub(Config::class);
        $appDir->method('getAppDir')->willReturn(dirname(__DIR__, 4));
        $starters = new \App\Web\Repositories\StarterRuleRepository(new \App\Library\TitleTags\TagSets\IncludedTagSets($appDir, $logger));
        $this->starters = $starters;
        $ruleRepository = new TitleTagRuleRepository($mainDatabase, $logger, $factory, resultHandler: $resultHandler);
        $copies = new \App\Web\Services\StarterRuleCopyFollow($ruleRepository, $starters, new MediaWriteTransaction($mainDatabase, $logger, $factory), $resultHandler, $logger);
        $installer = new \App\Web\Services\StarterRuleInstaller($starters, $fixture->tagRepository, $fixture->tags, $ruleService, $ruleRepository, new TitleTagRuleConditionValidator(), $copies, $resultHandler);

        $this->controller = new TitleTagController(
            $fixture->tagRepository,
            $fixture->tags,
            $renderer,
            $resultHandler,
            $logger,
            $publisher,
            new UiPresetRepository($mainDatabase, $logger, $resultHandler, $factory),
            $ruleService,
            new TitleTagPolicyService($mainDatabase, $logger, $factory, $transaction, TitleTagPolicyFixture::noTitlePaths()),
            TitleTagConfigurationTransferFixture::create($mainDatabase, $logger, $factory, $transaction, $fixture->integration, $config),
            new TitleTagRuleConditionValidator(),
            new FilterValueChoicesReader(new ShippedExtensionGroups(), self::createConfiguredStub(LibraryRepository::class, ['listLibraries' => Result::successWithArray([['id' => 3, 'name' => 'Movies']]), 'listLibrariesWithPaths' => Result::successWithArray([['id' => 3, 'name' => 'Movies', 'paths' => [['id' => 7, 'path' => '/media/Movies']]]])]), $resultHandler),
            $fixture->paneIsland($renderer, $csrf),
            $fixture->viewQuery(),
            $fixture->deleter(),
            new TagEditorQuery($mainDatabase, $logger, $factory),
            new TitleTagStrip(
                new TitleTagAssignmentRepository($mainDatabase, $logger, $factory, $fixture->stack->changes),
                $fixture->tagRepository,
                $csrf,
                $config,
                $renderer,
                $resultHandler,
                \Tests\Support\TitleAppTagEditorFactory::create($mainDatabase, $logger, $factory),
                self::createStub(TitleModalArt::class),
                new \App\Web\Presenters\TitleTagChangeText(new \App\Core\Utils\DateFormatter()),
                new \App\Web\Query\TitleTagHistoryQuery($mainDatabase, $logger, $factory),
            ),
            TitleAppTagEditFixture::service(
                $mainDatabase,
                $logger,
                $factory,
                $this->gateway = new RecordingRemoteTagGateway(),
                StubConnectionRegistry::withTypes('sonarr'),
                self::createStub(VersionedCache::class),
            ),
            new TitleTagMappingExclusionService(
                new TitleTagMappingExclusionRepository($mainDatabase, $logger, $factory),
                $owedPushes,
                $transaction,
                $fixture->stack->reads,
            ),
            $fixture->ruleTagSends(),
            $installer,
        );
        $this->starterController = new \App\Web\Controllers\TitleTagStarterController(
            $starters,
            $installer,
            $fixture->paneIsland($renderer, $csrf),
            $renderer,
            $resultHandler,
        );
    }

    /**
     * Service validation failures retain the JSON contract of a rule save.
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidRuleSaves')]
    public function testInvalidRuleSaves(array $input, string $message): void
    {
        $tag = $this->createTag('Movies');
        $this->publishedTopics = [];
        $before = $this->databaseRows($this->db);
        $response = $this->controller->saveRule($this->request('/tags', $input + [
            'name' => 'Movies', 'conditions_json' => $this->movieConditions(), 'tag_ids' => [$tag['id']],
        ]));

        self::assertSame([422, ['ok' => false, 'error' => $message]], [
            $response->getStatusCode(), json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR),
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->publishedTopics]);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidRuleSaves(): iterable
    {
        yield 'name' => [['name' => ''], 'Rule name is required and must be 120 characters or fewer.'];
        yield 'assignment' => [['assignment_mode' => 'bad'], 'Choose add-only or maintain assignment behavior.'];
        yield 'matching' => [['file_match_mode' => 'bad'], 'Choose any-file, every-file, or no-file matching.'];
        yield 'conditions' => [['conditions_json' => '[]'], 'Add at least one valid rule condition.'];
        foreach ([
            'a condition with no value' => ['title', 'kind', [], 'has no value.'],
            'a value that is no size' => ['file', 'file_size', ['garbage'], 'cannot read its value, because “garbage” is not a size.'],
            'a value that is no date' => ['file', 'file_mtime', ['1080p'], 'cannot read its value, because “1080p” is not a date.'],
            'an extension group that is none' => ['file', 'file_extension', ['@nope'], 'cannot read its value, because “@nope” is not an extension group.'],
            'a library that is none' => ['file', 'library_id', ['Gone'], 'cannot read its value, because “Gone” is not a library.'],
        ] as $name => [$source, $field, $values, $problem]) {
            $conditions = [['source' => $source, 'field' => $field, 'operator' => 'neq', 'values' => $values]];
            yield $name => [['conditions_json' => json_encode($conditions, JSON_THROW_ON_ERROR)], "Condition row 1 field \"{$source}.{$field}\" {$problem}"];
        }
        yield 'tags' => [['tag_ids' => ['bad']], 'Choose at least one output tag.'];
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    // The dialogs' options

    /**
     * Invalid tag fields return JSON with the service's full reason.
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidTagSaves')]
    public function testInvalidTagSaves(array $input, string $message): void
    {
        $before = $this->databaseRows($this->db);
        $response = $this->controller->save($this->jsonRequest('/tags', $input + ['label' => 'New tag']));

        self::assertSame([422, ['ok' => false, 'error' => $message], null], [
            $response->getStatusCode(), json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR),
            $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->publishedTopics]);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidTagSaves(): iterable
    {
        yield 'blank label' => [['label' => ''], 'Title tag label is required.'];
        yield 'long label' => [['label' => str_repeat('x', 81)], 'Title tag labels must be 80 characters or fewer.'];
        yield 'label that is not UTF-8' => [['label' => "Caf\xe9"], 'Title tag labels must be valid UTF-8 text.'];
        yield 'control label beside a byte that is not UTF-8' => [['label' => "a\t\xe9"], 'Title tag labels must be valid UTF-8 text.'];
        yield 'control label' => [['label' => "a\tb"], 'Title tag labels cannot contain control characters.'];
        yield 'description' => [['description' => str_repeat('x', 501)], 'Title tag descriptions must be 500 characters or fewer.'];
        yield 'color' => [['color' => 'bad'], 'Title tag color must be a palette color, CSS color name, or six-digit hex.'];
        yield 'icon' => [['icon' => 'bad'], 'Title tag icons must be Font Awesome solid classes such as fa-shield.'];
        yield 'unknown id' => [['id' => '999'], 'Title tag not found.'];
    }

    /** Invalid title mutations preserve assignments and send no refresh. */
    #[DataProvider('invalidTitleMutations')]
    public function testInvalidTitleMutations(string $method, mixed $id, bool $json, string $message): void
    {
        $before = $this->databaseRows($this->db);
        /** @var Response $response */
        $response = $this->controller->{$method}(new Request(
            'POST',
            '/tags',
            headers: $json ? ['Accept' => 'application/json'] : [],
            body: ['tag_ids' => [], 'rule_id' => '999'],
            routeParams: ['id' => $id],
        ));

        // The message marks its names, which the JSON carries and the page draws as plain words.
        if ($json) {
            self::assertSame(['ok' => false, 'error' => NameMark::fromStars($message)], json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR));
        }
        self::assertSame([422, [$json ? NameMark::fromStars($message) : str_replace('*', '', $message)], null], [
            $response->getStatusCode(), $this->responseErrors($response), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->publishedTopics]);
    }

    /** @return iterable<string, array{string, mixed, bool, string}> */
    public static function invalidTitleMutations(): iterable
    {
        foreach ([false, true] as $json) {
            foreach (['missing' => null, 'malformed' => 'bad', 'negative' => '-1'] as $kind => $id) {
                yield 'save ' . $kind . (int) $json => ['saveTitleTags', $id, $json, 'Choose a media title.'];
                yield 'exclude ' . $kind . (int) $json => ['excludeRuleForTitle', $id, $json, 'Choose a title and an *Auto Tagging* rule.'];
                yield 'hide ' . $kind . (int) $json => ['hideAppTagForTitle', $id, $json, 'Choose a title and connection tag link.'];
                yield 'show ' . $kind . (int) $json => ['showAppTagForTitle', $id, $json, 'Choose a title and connection tag link.'];
            }
        }
    }

    /** Missing definitions return the pane's refusal rather than a success notice. */
    #[DataProvider('invalidDefinitionActions')]
    public function testInvalidDefinitionActions(string $method, ?string $id, string $message): void
    {
        $before = $this->databaseRows($this->db);
        /** @var Response $response */
        $response = $this->controller->{$method}($this->paneRequest(
            '/tags',
            ['id' => $id, 'enabled' => '1'],
            str_contains($method, 'Policy') ? 'policies' : 'rules',
            $id === null ? [] : ['id' => $id],
        ));

        self::assertSame([200, [$message], null], [
            $response->getStatusCode(), $this->responseErrors($response), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->publishedTopics]);
    }

    /** @return iterable<string, array{string, mixed, string}> */
    public static function invalidDefinitionActions(): iterable
    {
        foreach (['missing' => null, 'unknown' => '999', 'malformed' => 'bad'] as $kind => $id) {
            yield 'run ' . $kind => ['runRule', $id, 'The title tag rule no longer exists.'];
            yield 'rule switch ' . $kind => ['setRuleEnabled', $id, 'The rule no longer exists.'];
            yield 'policy switch ' . $kind => ['setPolicyEnabled', $id, 'The safety policy no longer exists.'];
        }
        yield 'delete missing' => ['deleteRule', null, 'Choose a title tag rule.'];
        yield 'delete malformed' => ['deleteRule', 'bad', 'Choose a title tag rule.'];
    }

    /** A tag deleted after its confirm opens leaves every other tag intact, and the pane says so. */
    public function testDeleteOfDeletedTag(): void
    {
        $tag = $this->createTag('Temporary');
        $this->controller->deletePreview(new Request('GET', '/ui/tags/delete-preview', ['id' => $tag['id']]));
        self::assertTrue($this->db->exec('DELETE FROM tags'));
        $before = $this->databaseRows($this->db);
        $response = $this->controller->delete($this->paneRequest('/tags', ['id' => $tag['id']]));

        self::assertSame([200, 'The title tag no longer exists.', true, null], [
            $response->getStatusCode(), $this->paneData()['notice'], $this->paneData()['noticeIsError'],
            $response->getHeaders()['HX-Retarget'] ?? null,
        ]);
        self::assertSame([$before, []], [$this->databaseRows($this->db), $this->publishedTopics]);
    }

    /** Export offers archived tags and the other pickers leave them out, so the options carry the flag. */
    public function testTheOptionsCarryEveryTagWithItsArchiveFlagAndThePresets(): void
    {
        $this->createTag('Movies');
        $old = $this->createTag('Retired');
        self::assertTrue($this->db->exec('UPDATE tags SET is_archived = 1 WHERE id = ' . $old['id']));
        self::assertTrue($this->db->exec("INSERT INTO ui_presets (id, kind, name, config_json) VALUES (1, 'style', 'Meters', '{\"version\":2,\"styles\":[]}')"));

        $body = $this->decode($this->controller->options(new Request('GET', '/ui/tags/options')));

        self::assertSame(
            [['Movies', false], ['Retired', true]],
            array_map(static fn(mixed $tag): array => [Cast::toString(is_array($tag) ? $tag['label'] : null), is_array($tag) && $tag['archived'] === true], $this->listOf($body, 'tags')),
        );
        // The schema seeds no column or style preset.
        self::assertSame([], $this->listOf($body, 'columns'));
        self::assertSame([['id' => '1', 'label' => 'Meters', 'hidden' => false]], $this->listOf($body, 'styles'));
    }

    /** A workspace can name a hidden preset, so the pickers list it, after the others. */
    public function testTheOptionsListHiddenPresetsLast(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO ui_presets (kind, name, is_hidden, config_json) VALUES ('column', 'Hidden', 1, '[]'), ('column', 'Shown', 0, '[]')",
        ));

        $body = $this->decode($this->controller->options(new Request('GET', '/ui/tags/options')));

        self::assertSame(
            [['Shown', false], ['Hidden', true]],
            array_map(static fn(mixed $preset): array => [Cast::toString(is_array($preset) ? $preset['label'] : null), is_array($preset) && $preset['hidden'] === true], $this->listOf($body, 'columns')),
        );
    }

    // Tags

    public function testSavingATagAnswersTheStoredRowAsJsonAndPublishes(): void
    {
        $response = $this->controller->save($this->jsonRequest('/ui/tags/save', [
            'label' => 'Watched',
            'description' => 'Seen it',
            'color' => '#ff0000',
        ]));

        self::assertSame(200, $response->getStatusCode());
        $tag = $this->nested($this->nested($this->decode($response), 'data'), 'tag');
        self::assertSame('Watched', $tag['label']);
        self::assertSame('#ff0000', $tag['color']);
        self::assertSame([MercureTopics::titleTags()], $this->publishedTopics);
        self::assertSame(
            '{"titleTagsChanged":{"media_title_ids":[],"catalog_changed":true}}',
            $response->getHeaders()['HX-Trigger'] ?? null,
        );
    }

    public function testATagSaveThatFailsAnswers422WithTheReason(): void
    {
        $response = $this->controller->save($this->jsonRequest('/ui/tags/save', ['label' => '']));

        self::assertSame(422, $response->getStatusCode());
        self::assertFalse($this->decode($response)['ok']);
        self::assertSame([], $this->publishedTopics);
    }

    /** A tag in use is deleted too: it leaves its titles, and the pane, nav and cards follow. */
    public function testDeletingATagInUseAnswersWithThePaneTheNavAndTheCards(): void
    {
        $this->seedTitle(1, 'movie');
        $tag = $this->createTag('Temp');
        $this->controller->saveTitleTags($this->request('/ui/title/1/tags/save', ['tag_ids' => [(string) $tag['id']]], ['id' => '1']));
        $this->publishedTopics = [];

        $response = $this->controller->delete($this->paneRequest('/ui/tags/delete', ['id' => (string) $tag['id']]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM media_title_tags'));
        self::assertSame('Temp deleted.', $this->paneData()['notice']);
        self::assertStringContainsString('id="ttag-nav"', $response->getBody());
        self::assertStringContainsString('id="ttag-apps"', $response->getBody());
        self::assertSame('/settings/tags?view=all', $response->getHeaders()['HX-Replace-Url'] ?? null);
        self::assertSame([MercureTopics::titleTags()], $this->publishedTopics);
    }

    /** A saved filter matching on the tag refuses the delete, and the pane's notice says why. */
    public function testARefusedTagDeleteAnswersThePaneWithTheReason(): void
    {
        $tag = $this->createTag('Kept');
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO ui_presets (kind, name, config_json) VALUES ('filter', 'Kept titles', '%s')",
            json_encode([['source' => 'title', 'field' => 'title_tags', 'operator' => 'has_any', 'values' => [$tag['tag_key']]]], JSON_THROW_ON_ERROR),
        )));

        $response = $this->controller->delete($this->paneRequest('/ui/tags/delete', ['id' => (string) $tag['id']]));

        self::assertSame(200, $response->getStatusCode());
        self::assertArrayNotHasKey('HX-Retarget', $response->getHeaders());
        self::assertTrue($this->paneData()['noticeIsError']);
        self::assertStringContainsString('Kept titles', Cast::toString($this->paneData()['notice']));
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'));
        self::assertSame([], $this->publishedTopics);
    }

    /** A tag something matches on is blocked up front, and its confirm names what matches and offers Merge Into. */
    public function testTheDeletePreviewOfABlockedTagOffersMergeInto(): void
    {
        $tag = $this->createTag('Kept');
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO ui_presets (kind, name, config_json) VALUES ('filter', 'Kept titles', '%s')",
            json_encode([['source' => 'title', 'field' => 'title_tags', 'operator' => 'has_any', 'values' => [$tag['tag_key']]]], JSON_THROW_ON_ERROR),
        )));

        $preview = $this->previewJson($this->controller->deletePreview(new Request('GET', '/ui/tags/delete-preview', ['id' => (string) $tag['id']])));
        $confirm = self::arrayOf($preview['confirm'] ?? null);

        self::assertTrue($preview['blocked'] ?? null);
        self::assertSame('/partials/tags/editor/' . $tag['id'] . '/merge', $preview['merge_url'] ?? null);
        self::assertSame(['Kept cannot be deleted while these match on it.', 'Merge Into…', 'Close'], [
            $confirm['message'] ?? null, $confirm['okLabel'] ?? null, $confirm['cancelLabel'] ?? null,
        ]);
        self::assertContains('Saved filter Kept titles', self::arrayOf($confirm['list'] ?? null));
    }

    /** The dialog says what goes before the delete runs, and a rule that adds only this tag goes with it. */
    public function testTheDeleteDialogSaysWhatGoesAndARuleThatAddsOnlyTheTagIsDeleted(): void
    {
        $this->seedTitle(1, 'movie');
        $tag = $this->createTag('Output');
        $this->createRule('Tags movies', $tag['id']);
        $this->controller->saveTitleTags($this->request('/ui/title/1/tags/save', ['tag_ids' => [(string) $tag['id']]], ['id' => '1']));

        $preview = $this->previewJson($this->controller->deletePreview(new Request('GET', '/ui/tags/delete-preview', ['id' => (string) $tag['id']])));
        $confirm = self::arrayOf($preview['confirm'] ?? null);

        self::assertFalse($preview['blocked'] ?? null);
        self::assertSame('Output is removed from 1 title and deleted.', $confirm['message'] ?? null);
        self::assertContains('The rule Tags movies adds only this tag, so it is deleted.', self::arrayOf($confirm['list'] ?? null));
        self::assertSame([], $confirm['toggles'] ?? []);

        $response = $this->controller->delete($this->paneRequest('/ui/tags/delete', ['id' => (string) $tag['id']]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'));
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM tag_definitions WHERE kind = 'rule'"));
    }

    public function testTheDeletePreviewOfAMissingTagSaysSo(): void
    {
        $response = $this->controller->deletePreview(new Request('GET', '/ui/tags/delete-preview', ['id' => '404']));

        self::assertSame([404, ['This tag no longer exists.']], [$response->getStatusCode(), $this->responseErrors($response)]);
    }

    /** @return array<array-key, mixed> */
    private function previewJson(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode());

        return Json::decodeArrayOrEmpty($response->getBody());
    }

    /** @return array<array-key, mixed> */
    private static function arrayOf(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    // Workspaces

    public function testAWorkspaceForAnUnknownTagIsRefusedWith422(): void
    {
        $response = $this->controller->saveWorkspace($this->paneRequest('/ui/tags/workspace/save', ['tag_key' => 'no-such-tag']));

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('Choose an existing title tag.', $this->decode($response)['error']);
    }

    /**
     * The workspace's view posts as `workspace_view`, because the form also posts the pane's
     * state, whose `view` is the pane the dialog was opened on.
     */
    public function testAWorkspaceKeepsItsOwnViewApartFromThePanes(): void
    {
        $tag = $this->createTag('Movies');

        $response = $this->controller->saveWorkspace($this->paneRequest('/ui/tags/workspace/save', [
            'tag_key' => $tag['tag_key'],
            'name' => 'Movies by folder',
            'workspace_view' => 'folder',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Workspace saved.', $this->paneData()['notice']);
        self::assertSame('all', $this->paneData()['view']);
        $config = json_decode(Cast::toString($this->db->querySingle("SELECT config_json FROM ui_presets WHERE kind = 'tag_workspace'")), true);
        self::assertIsArray($config);
        self::assertSame('folder', $config['view']);
    }

    /** A second save for one tag updates its workspace, since the page shows one per tag. */
    public function testASecondSaveForTheSameTagUpdatesTheWorkspace(): void
    {
        $tag = $this->createTag('Movies');
        $body = ['tag_key' => $tag['tag_key'], 'name' => 'First'];

        $this->controller->saveWorkspace($this->paneRequest('/ui/tags/workspace/save', $body));
        $this->controller->saveWorkspace($this->paneRequest('/ui/tags/workspace/save', ['name' => 'Second'] + $body));

        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(*) FROM ui_presets WHERE kind = 'tag_workspace'"));
        self::assertSame('Second', $this->db->querySingle("SELECT name FROM ui_presets WHERE kind = 'tag_workspace'"));
    }

    public function testAnUnnamedWorkspaceIsNamedAfterItsTag(): void
    {
        $tag = $this->createTag('Movies');

        $this->controller->saveWorkspace($this->paneRequest('/ui/tags/workspace/save', ['tag_key' => $tag['tag_key'], 'name' => '   ']));

        self::assertSame('Movies Workspace', $this->db->querySingle("SELECT name FROM ui_presets WHERE kind = 'tag_workspace'"));
    }

    public function testDeletingAWorkspaceLeavesTheTag(): void
    {
        $tag = $this->createTag('Movies');
        $this->controller->saveWorkspace($this->paneRequest('/ui/tags/workspace/save', ['tag_key' => $tag['tag_key']]));
        $workspaceId = Cast::toString($this->db->querySingle("SELECT id FROM ui_presets WHERE kind = 'tag_workspace'"));

        $response = $this->controller->deleteWorkspace($this->paneRequest('/ui/tags/workspace/delete', ['workspace_id' => $workspaceId]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Workspace deleted.', $this->paneData()['notice']);
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM ui_presets WHERE kind = 'tag_workspace'"));
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'));
    }

    // Rules

    public function testARuleWithAnUnusableConditionIs422AndNamesTheRow(): void
    {
        $response = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', [
            'conditions_json' => json_encode([['source' => 'title', 'field' => 'kind', 'operator' => 'contains']], JSON_THROW_ON_ERROR),
        ], 'rules'));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Condition row 1', Cast::toString($this->decode($response)['error']));
    }

    /** A rule saved off queues nothing, so its notice promises no run. */
    public function testSavingARuleThatIsOffPromisesNoRun(): void
    {
        $tag = $this->createTag('Movies');

        $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', ['enabled' => '0'] + $this->ruleBody('All movies', $tag['id']), 'rules'));

        self::assertSame('Rule saved. It is off, so nothing runs it.', $this->paneData()['notice']);
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM tag_definition_titles'));
    }

    public function testSavingARuleAnswersTheRulesPaneWithIt(): void
    {
        $tag = $this->createTag('Movies');

        $response = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', $this->ruleBody('All movies', $tag['id']), 'rules'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(NameMark::fromStars('Rule saved. The next *Sync Title Tags* run applies it, and *Run Now* applies it at once.'), $this->paneData()['notice']);
        $rows = $this->definitionRows();
        self::assertCount(1, $rows);
        self::assertSame('All movies', $rows[0]->name);
        self::assertSame(['Movies'], array_map(static fn($t): string => $t->label, $rows[0]->tags));
        self::assertStringContainsString('data-ttag-rule-name="All movies"', $response->getBody());
    }

    /**
     * A send the app's own auto tagging rule stops is refused by name before the rule or a link
     * is written, and a send to an app with no such rule links the tag Both Ways.
     */
    public function testARuleSendsItsTagsAndRefusesOneTheAppsOwnRuleAdds(): void
    {
        $tag = $this->createTag('Anime');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (31, 'son', 'Sonarr', 'sonarr'), (32, 'rad', 'Radarr', 'radarr')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count) VALUES (31, 'sonarr', '7', 'anime', 0)"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json) VALUES (31, 1, 'Anime by Genre', 0, '[7]')"));
        $body = $this->ruleBody('Anime titles', $tag['id']) + ['sends_shown' => '1', 'shown' => [$tag['id'] . ':31', $tag['id'] . ':32']];

        $refused = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', $body + ['sends' => [$tag['id'] . ':31', $tag['id'] . ':32']], 'rules'));

        self::assertSame(422, $refused->getStatusCode());
        self::assertSame(
            'Anime is not sent to Sonarr, because its auto tagging rule “Anime by Genre” adds anime there. Two rules on one tag would undo each other.',
            $this->decode($refused)['error'],
        );
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM tag_definitions WHERE kind = 'rule'"));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM tag_mappings'));

        $saved = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', $body + ['sends' => [$tag['id'] . ':32']], 'rules'));

        self::assertSame(200, $saved->getStatusCode());
        self::assertStringEndsWith('Its tags reach the connections you checked at the same run.', Cast::toString($this->paneData()['notice']));
        self::assertSame('32|anime|bidirectional', $this->db->querySingle("SELECT connection_id || '|' || remote_key || '|' || direction FROM tag_mappings"));
    }

    /**
     * A tag added to an open rule dialog shows what its links do, and the boxes the dialog
     * already listed keep the person's check marks. A send of the added tag left clear would be set
     * to Pull at the save, which nobody asked for.
     */
    public function testATagAddedToAnOpenDialogShowsItsSendAsItIs(): void
    {
        $first = $this->createTag('Remux');
        $added = $this->createTag('Anime');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (32, 'rad', 'Radarr', 'radarr')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings (id, connection_id, remote_key, remote_name, direction, tag_id, enabled, created_at, updated_at)
            VALUES (50, 32, '4', 'anime', 'bidirectional', {$added['id']}, 1, '2000-01-01', '2000-01-01')"));

        $body = $this->controller->ruleSends(new Request('GET', '/partials/tags/rules/sends', [
            'tag_ids' => [(string) $first['id'], (string) $added['id']],
            'keep' => '1',
            'shown' => [$first['id'] . ':32'],
        ]))->getBody();

        self::assertMatchesRegularExpression('/value="' . $added['id'] . ':32" checked/', $body, 'The added tag sends today.');
        self::assertDoesNotMatchRegularExpression('/value="' . $first['id'] . ':32" checked/', $body, 'The box the person left clear stays clear.');
    }

    /** A save changes only the sends whose boxes the dialog showed, so a list that did not reload stops no link. */
    public function testASaveLeavesASendTheDialogDidNotShow(): void
    {
        $first = $this->createTag('Remux');
        $added = $this->createTag('Anime');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (32, 'rad', 'Radarr', 'radarr')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings (id, connection_id, remote_key, remote_name, direction, tag_id, enabled, created_at, updated_at)
            VALUES (50, 32, '4', 'anime', 'bidirectional', {$added['id']}, 1, '2000-01-01', '2000-01-01')"));
        $body = ['name' => 'Two tags', 'enabled' => '1', 'assignment_mode' => 'add_only', 'file_match_mode' => 'any_file',
            'conditions_json' => '[{"source":"title","field":"kind","operator":"eq","values":["movie"]}]',
            'tag_ids' => [(string) $first['id'], (string) $added['id']], 'sends_shown' => '1', 'shown' => [$first['id'] . ':32']];

        $saved = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', $body, 'rules'));

        self::assertSame(200, $saved->getStatusCode());
        self::assertSame('bidirectional', $this->db->querySingle('SELECT direction FROM tag_mappings WHERE id = 50'));
    }

    /**
     * Start From 4K holds a tag the library lacks, which the picker holds as -1. Send to
     * Connections lists it by its name beside a saved tag, with what each box does, and carries
     * the name for the save.
     */
    public function testATagTheSaveMakesListsItsSendsByItsName(): void
    {
        $saved = $this->createTag('Remux');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (31, 'son', 'Sonarr', 'sonarr'), (32, 'rad', 'Radarr', 'radarr')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count) VALUES (32, 'radarr', '9', '4k', 0)"));

        $body = $this->controller->ruleSends(new Request('GET', '/partials/tags/rules/sends', [
            'tag_ids' => [(string) $saved['id'], '-1'],
            'new_tag' => '4K',
        ]))->getBody();

        self::assertStringNotContainsString('Choose output tags', $body);
        self::assertSame(
            [$saved['id'] . ':32', $saved['id'] . ':31', '-1:32', '-1:31'],
            preg_match_all('/name="sends\[\]" value="([^"]+)"/', $body, $boxes) > 0 ? $boxes[1] : [],
        );
        self::assertStringContainsString('Links to 4k in Radarr.', $body);
        self::assertStringContainsString('Creates 4k in Sonarr.', $body);
        self::assertStringContainsString('<input type="hidden" name="new_tag" value="4K">', $body);

        $alone = $this->controller->ruleSends(new Request('GET', '/partials/tags/rules/sends', ['tag_ids' => ['-1'], 'new_tag' => '4K']))->getBody();
        self::assertStringContainsString('value="-1:31"', $alone, 'a starter\'s tag alone lists its sends');
        $unnamed = $this->controller->ruleSends(new Request('GET', '/partials/tags/rules/sends', ['tag_ids' => ['-1']]))->getBody();
        self::assertStringContainsString('Choose output tags', $unnamed, 'a new tag with no name has nothing to list');
    }

    /**
     * Save Rule makes the starter's tag, then links it to each connection checked for it, by the
     * tag's own id, and a saved tag beside it gets its own checked send.
     */
    public function testSaveMakesTheNewTagAndThenItsCheckedSends(): void
    {
        $saved = $this->createTag('Remux');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (31, 'son', 'Sonarr', 'sonarr'), (32, 'rad', 'Radarr', 'radarr')"));
        $body = [
            'name' => '4K',
            'starter' => '4k',
            'tag_ids' => [(string) $saved['id'], '-1'],
            'assignment_mode' => 'maintain',
            'file_match_mode' => 'any_file',
            'enabled' => '0',
            'conditions_json' => $this->movieConditions(),
            'sends_shown' => '1',
            'new_tag' => '4K',
            'shown' => [$saved['id'] . ':31', $saved['id'] . ':32', '-1:31', '-1:32'],
            'sends' => [$saved['id'] . ':32', '-1:31'],
        ];

        $response = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', $body, 'rules'));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $made = (int) $this->db->querySingle("SELECT id FROM tags WHERE label = '4K'");
        self::assertGreaterThan(0, $made, 'the save made the tag');
        self::assertSame(
            [$saved['id'] . '|32|remux|bidirectional', $made . '|31|4k|bidirectional'],
            $this->column("SELECT tag_id || '|' || connection_id || '|' || remote_name || '|' || direction FROM tag_mappings ORDER BY tag_id, connection_id"),
        );
    }

    /** A new tag taken off Output Tags before Save Rule is not made, so a box left checked for it sends nothing. */
    public function testANewTagRemovedBeforeSavingIsNeitherMadeNorSent(): void
    {
        $saved = $this->createTag('Remux');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (31, 'son', 'Sonarr', 'sonarr')"));
        $body = $this->ruleBody('Remux titles', $saved['id']) + [
            'starter' => '4k',
            'sends_shown' => '1',
            'new_tag' => '4K',
            'shown' => [$saved['id'] . ':31', '-1:31'],
            'sends' => ['-1:31'],
        ];

        $response = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', $body, 'rules'));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame(['Remux'], $this->column('SELECT label FROM tags'));
        self::assertSame([], $this->column('SELECT id FROM tag_mappings'));
    }

    /** The starters list for the dialog, and as the picker, which adds one off and names it for the page to open its preview dialog. */
    public function testAStarterIsListedAndAddedOff(): void
    {
        $listed = $this->starterController->list(new Request('GET', '/partials/tags/rules/starters', headers: ['Accept' => 'application/json']));
        $names = array_map(static fn(mixed $row): string => is_array($row) ? Cast::toString($row['name'] ?? '') : '', $this->listOf($this->decode($listed), 'data'));
        self::assertCount(12, $names);
        self::assertContains('Remux by File Name', $names);
        self::assertStringContainsString('aria-label="Add Remux by File Name"', $this->starterController->list(new Request('GET', '/partials/tags/rules/starters'))->getBody());

        $added = $this->starterController->add($this->paneRequest('/ui/tags/rules/starters/add', ['id' => 'remux-by-file-name'], 'rules'));

        $ruleId = (int) $this->db->querySingle("SELECT id FROM tag_definitions WHERE kind = 'rule' AND name = 'Remux by File Name'");
        self::assertGreaterThan(0, $ruleId);
        self::assertSame((string) $ruleId, $added->getHeaders()['X-Ttag-Starter-Rule'] ?? null);
        self::assertSame('Remux by File Name is added and off, so it tags no title until you turn it on. Preview in its menu shows the titles it would tag.', $this->paneData()['notice']);
        self::assertSame(0, (int) $this->db->querySingle("SELECT enabled FROM tag_definitions WHERE id = {$ruleId}"));

        $fields = $this->decode($this->starterController->fields($this->jsonRequest('/ui/tags/rules/starters/fields', ['id' => 'remux-by-file-name'])));
        self::assertSame('Remux by File Name', $this->nested($fields, 'data')['name'] ?? null);
        self::assertSame(422, $this->starterController->fields($this->jsonRequest('/ui/tags/rules/starters/fields', ['id' => '../x']))->getStatusCode());
    }

    /** A dialog posts the pane's state with its fields, so its answer is the pane it was opened over. */
    public function testASavedRuleAnswersThePaneItWasOpenedOver(): void
    {
        $tag = $this->createTag('Movies');

        $response = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', $this->ruleBody('All movies', $tag['id']) + ['q' => 'all', 'per' => '50'], 'rules'));

        self::assertSame('/settings/tags?view=rules&q=all&per=50', $response->getHeaders()['HX-Replace-Url'] ?? null);
        self::assertSame('all', $this->paneData()['q']);
        self::assertCount(1, $this->definitionRows());
    }

    /** Two tabs on the rules pane would otherwise turn a second Delete into an error. */
    public function testDeletingARuleThatIsAlreadyGoneStillSucceeds(): void
    {
        $response = $this->controller->deleteRule($this->paneRequest('/ui/tags/rules/delete', ['id' => '999'], 'rules'));

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($this->paneData()['noticeIsError']);
    }

    public function testRunningARuleAssignsTheTagAndPublishesTheTitlesItTouched(): void
    {
        $this->seedTitle(1, 'movie');
        $tag = $this->createTag('Movies');
        $ruleId = $this->createRule('All movies', $tag['id']);

        $response = $this->controller->runRule($this->paneRequest('/ui/tags/rules/run', ['id' => (string) $ruleId], 'rules'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(*) FROM media_title_tags WHERE source_kind = 'rule'"));
        self::assertSame([MercureTopics::titleTags()], $this->publishedTopics);
        self::assertSame(1, $this->definitionRows()[0]->rule?->lastMatchCount);
    }

    public function testRunningAnUnknownRuleAnswersThePaneWithTheReasonAndPublishesNothing(): void
    {
        $response = $this->controller->runRule($this->paneRequest('/ui/tags/rules/run', ['id' => '999'], 'rules'));

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($this->paneData()['noticeIsError']);
        self::assertSame([], $this->publishedTopics);
    }

    /**
     * The On switch answers its own row and nothing else, so no notice or closed preview moves
     * the rows. Turning a rule on queues its reconcile, as the dialog's save does.
     */
    public function testTheOnSwitchTurnsARuleOffAndOnAgainAndAnswersItsRowAlone(): void
    {
        $tag = $this->createTag('Movies');
        $ruleId = $this->createRule('All movies', $tag['id']);
        self::assertTrue($this->db->exec("DELETE FROM tag_definition_titles WHERE kind = 'queued'"));

        $off = $this->controller->setRuleEnabled($this->paneRequest('/ui/tags/rules/' . $ruleId . '/enabled', ['enabled' => '0'], 'rules', ['id' => (string) $ruleId]));
        self::assertSame(0, (int) $this->db->querySingle('SELECT enabled FROM tag_definitions WHERE id = ' . $ruleId));
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM tag_definition_titles WHERE kind = 'queued'"));
        self::assertStringStartsWith('<tr class="ttag-row is-disabled"', ltrim($off->getBody()));
        self::assertStringContainsString('data-ttag-rule-enabled="0"', $off->getBody());
        self::assertStringNotContainsString('id="ttag-pane"', $off->getBody());
        self::assertStringNotContainsString('ttag-pane-notice', $off->getBody());
        self::assertStringNotContainsString('title-tag-rule-preview-', $off->getBody(), 'the preview row under it stays as it is');

        $on = $this->controller->setRuleEnabled($this->paneRequest('/ui/tags/rules/' . $ruleId . '/enabled', ['enabled' => '1'], 'rules', ['id' => (string) $ruleId]));
        self::assertSame(1, (int) $this->db->querySingle('SELECT enabled FROM tag_definitions WHERE id = ' . $ruleId));
        self::assertGreaterThan(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM tag_definition_titles WHERE kind = 'queued'"));
        self::assertStringStartsWith('<tr class="ttag-row"', ltrim($on->getBody()));
        self::assertStringContainsString('data-ttag-rule-tag-ids="' . $tag['id'] . '"', $on->getBody(), 'The switch keeps the rule\'s output tags.');
    }

    /** A gone rule answers the pane with the reason, in place of the row. */
    public function testTheOnSwitchOfAGoneRuleSaysSo(): void
    {
        $response = $this->controller->setRuleEnabled($this->paneRequest('/ui/tags/rules/999/enabled', ['enabled' => '1'], 'rules', ['id' => '999']));

        self::assertTrue($this->paneData()['noticeIsError']);
        self::assertSame('The rule no longer exists.', $this->paneData()['notice']);
        self::assertSame('#ttag-pane', $response->getHeaders()['HX-Retarget'] ?? null);
        self::assertSame('outerHTML', $response->getHeaders()['HX-Reswap'] ?? null);
    }

    /** A rule that no longer saves, such as one whose only tag is gone, still turns off. */
    public function testTheOnSwitchTurnsOffARuleThatNoLongerSaves(): void
    {
        $tag = $this->createTag('Movies');
        $ruleId = $this->createRule('All movies', $tag['id']);
        self::assertTrue($this->db->exec('DELETE FROM tag_definition_tags WHERE definition_id = ' . $ruleId));

        $off = $this->controller->setRuleEnabled($this->paneRequest('/ui/tags/rules/' . $ruleId . '/enabled', ['enabled' => '0'], 'rules', ['id' => (string) $ruleId]));

        self::assertSame(0, (int) $this->db->querySingle('SELECT enabled FROM tag_definitions WHERE id = ' . $ruleId));
        self::assertStringContainsString('data-ttag-rule-enabled="0"', $off->getBody());

        $on = $this->controller->setRuleEnabled($this->paneRequest('/ui/tags/rules/' . $ruleId . '/enabled', ['enabled' => '1'], 'rules', ['id' => (string) $ruleId]));

        self::assertSame(0, (int) $this->db->querySingle('SELECT enabled FROM tag_definitions WHERE id = ' . $ruleId));
        self::assertSame('#ttag-pane', $on->getHeaders()['HX-Retarget'] ?? null);
        self::assertSame('All movies did not turn on. Choose at least one output tag.', $this->paneData()['notice']);
    }

    /** Enable All and Disable All turn every rule the search matches, on every page, and say how many. */
    public function testEnableAllAndDisableAllTurnTheRulesTheSearchMatches(): void
    {
        $tag = $this->createTag('Movies');
        $first = $this->createRule('Anime movies', $tag['id']);
        $second = $this->createRule('Anime shorts', $tag['id']);
        $other = $this->createRule('Kids movies', $tag['id']);

        $this->controller->setAllRulesEnabled($this->paneRequest('/ui/tags/rules/enabled', ['enabled' => '0', 'q' => 'anime', 'per' => '10', 'page' => '1'], 'rules'));

        self::assertSame('0,0,1', $this->db->querySingle("SELECT group_concat(enabled) FROM (SELECT enabled FROM tag_definitions WHERE id IN ({$first}, {$second}, {$other}) ORDER BY id)"));
        self::assertSame('2 rules are off.', $this->paneData()['notice']);
        self::assertFalse($this->paneData()['noticeIsError']);

        self::assertTrue($this->db->exec('DELETE FROM tag_definition_tags WHERE definition_id = ' . $second));
        $this->controller->setAllRulesEnabled($this->paneRequest('/ui/tags/rules/enabled', ['enabled' => '1', 'q' => 'anime'], 'rules'));

        self::assertSame('1,0,1', $this->db->querySingle("SELECT group_concat(enabled) FROM (SELECT enabled FROM tag_definitions WHERE id IN ({$first}, {$second}, {$other}) ORDER BY id)"));
        self::assertSame('1 rule is on. Anime shorts did not turn on. Choose at least one output tag.', $this->paneData()['notice']);
        self::assertTrue($this->paneData()['noticeIsError']);
    }

    /**
     * Enable All's confirmation counts the rules the search shows that it turns on, and the ones
     * whose tags go to Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby: a link that pushes and that
     * no app rule stops.
     */
    public function testEnableAllsConfirmationCountsTheRulesAndTheirSends(): void
    {
        $tags = [];
        foreach (['Movies', 'Anime', 'Kids', 'Remux'] as $label) {
            $tags[$label] = Cast::toInt($this->createTag($label)['id']);
        }
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (31, 'son', 'Shows', 'sonarr'), (32, 'rad', 'Films', 'radarr')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings (id, connection_id, remote_key, remote_name, direction, tag_id, enabled, created_at, updated_at) VALUES
            (50, 31, '7', 'movies', 'bidirectional', {$tags['Movies']}, 1, '2000-01-01', '2000-01-01'),
            (51, 32, '4', 'anime', 'outbound', {$tags['Anime']}, 1, '2000-01-01', '2000-01-01'),
            (52, 32, '5', 'kids', 'inbound', {$tags['Kids']}, 1, '2000-01-01', '2000-01-01'),
            (53, 32, '6', 'remux', 'bidirectional', {$tags['Remux']}, 0, '2000-01-01', '2000-01-01')"));
        $rules = [];
        foreach (['Anime A' => 'Anime', 'Anime B' => 'Movies', 'Anime C' => 'Kids', 'Anime D' => 'Remux', 'Anime E' => 'Movies', 'Other' => 'Movies'] as $name => $label) {
            $rules[$name] = $this->createRule($name, $tags[$label]);
        }
        $this->controller->setAllRulesEnabled($this->paneRequest('/ui/tags/rules/enabled', ['enabled' => '0'], 'rules'));
        self::assertTrue($this->db->exec('UPDATE tag_definitions SET enabled = 1 WHERE id = ' . $rules['Anime E']));
        $summary = fn(string $q): string => Cast::toString($this->nested($this->decode($this->controller->enableAllSummary(new Request('GET', '/ui/tags/rules/enable-summary', ['q' => $q]))), 'data')['message'] ?? '');

        self::assertSame(NameMark::fromStars('This turns on 4 rules that match “anime”. 2 of them send their tags to Radarr or Sonarr. The next *Sync Title Tags* run applies them, and *Run Now* applies one at once.'), $summary('anime'));
        self::assertSame(NameMark::fromStars('This turns on 5 rules. 3 of them send their tags to Radarr or Sonarr. The next *Sync Title Tags* run applies them, and *Run Now* applies one at once.'), $summary(''));
        self::assertSame(NameMark::fromStars('This turns on 1 rule that matches “other”. It sends its tags to Sonarr. The next *Sync Title Tags* run applies it, and *Run Now* applies it at once.'), $summary('other'));
        self::assertSame(NameMark::fromStars('This turns on 1 rule that matches “anime c”. The next *Sync Title Tags* run applies it, and *Run Now* applies it at once.'), $summary('anime c'));
        self::assertSame('Every rule that matches “anime e” is on already.', $summary('anime e'));

        self::assertTrue($this->db->exec("INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json) VALUES (31, 1, 'Sonarr movies', 0, '[7]')"));
        self::assertSame(NameMark::fromStars('This turns on 4 rules that match “anime”. 1 of them sends its tags to Radarr. The next *Sync Title Tags* run applies them, and *Run Now* applies one at once.'), $summary('anime'), 'a send a connection rule stops is never made');

        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (30, 'lid', 'Albums', 'lidarr')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings (id, connection_id, remote_key, remote_name, direction, tag_id, enabled, created_at, updated_at)
            VALUES (54, 30, '8', 'kids', 'outbound', {$tags['Kids']}, 1, '2000-01-01', '2000-01-01')"));
        self::assertTrue($this->db->exec('DELETE FROM mediamanager_auto_tag_rules'));
        self::assertSame(NameMark::fromStars('This turns on 5 rules. 4 of them send their tags to Radarr, Sonarr, or Lidarr. The next *Sync Title Tags* run applies them, and *Run Now* applies one at once.'), $summary(''));

        // A media server a rule's tag is sent to is named too, and one rule sends to every app named.
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (33, 'plx', 'Living Room', 'plex')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings (id, connection_id, remote_key, remote_name, direction, tag_id, enabled, created_at, updated_at) VALUES
            (55, 33, 'Movies', 'Movies', 'bidirectional', {$tags['Movies']}, 1, '2000-01-01', '2000-01-01')"));
        self::assertSame(NameMark::fromStars('This turns on 1 rule that matches “other”. It sends its tags to Sonarr and Plex. The next *Sync Title Tags* run applies it, and *Run Now* applies it at once.'), $summary('other'));
        self::assertSame(NameMark::fromStars('This turns on 5 rules. 4 of them send their tags to Radarr, Sonarr, Lidarr, or Plex. The next *Sync Title Tags* run applies them, and *Run Now* applies one at once.'), $summary(''));
        self::assertTrue($this->db->exec('DELETE FROM tag_mappings WHERE id = 55'));

        // A rule keeps an archived tag, but turning it on adds no archived tag, so that tag sends nothing.
        self::assertTrue($this->db->exec('UPDATE tags SET is_archived = 1, archived_at = CURRENT_TIMESTAMP, archive_kind = \'user\' WHERE id = ' . $tags['Movies']));
        self::assertSame(NameMark::fromStars('This turns on 1 rule that matches “other”. The next *Sync Title Tags* run applies it, and *Run Now* applies it at once.'), $summary('other'), 'an archived tag sends nothing');
    }

    /**
     * Rules that do not turn on for one reason share one sentence that names the first few, so
     * hundreds of them leave a notice of one line rather than one per rule.
     */
    public function testEnableAllNamesTheFirstFewRulesARefusalShares(): void
    {
        $tag = $this->createTag('Movies');
        $ids = [];
        foreach (['Rule A', 'Rule B', 'Rule C', 'Rule D', 'Rule E', 'Rule F'] as $name) {
            $ids[] = $this->createRule($name, $tag['id']);
        }
        $this->controller->setAllRulesEnabled($this->paneRequest('/ui/tags/rules/enabled', ['enabled' => '0'], 'rules'));
        foreach (array_slice($ids, 1) as $id) {
            self::assertTrue($this->db->exec('DELETE FROM tag_definition_tags WHERE definition_id = ' . $id));
        }

        $this->controller->setAllRulesEnabled($this->paneRequest('/ui/tags/rules/enabled', ['enabled' => '1'], 'rules'));

        self::assertSame(
            '1 rule is on. Rule B, Rule C, Rule D, and 2 more did not turn on. Choose at least one output tag.',
            $this->paneData()['notice'],
        );
        self::assertTrue($this->paneData()['noticeIsError']);
    }

    /** The rules pane offers Enable All and Disable All once it has a rule. */
    public function testTheRulesPaneOffersEnableAllAndDisableAll(): void
    {
        $tag = $this->createTag('Movies');
        $this->createRule('All movies', $tag['id']);

        $body = $this->controller->setAllRulesEnabled($this->paneRequest('/ui/tags/rules/enabled', ['enabled' => '1'], 'rules'))->getBody();

        self::assertStringContainsString('data-ttag-rules-all="1"', $body);
        self::assertStringContainsString('data-ttag-rules-all="0"', $body);
        self::assertStringContainsString('Enable All', $body);
        self::assertStringContainsString('Disable All', $body);
    }

    /** Run Now on a rule that is off turns it on first when the person asked for that. */
    public function testRunNowTurnsARuleOnFirstWhenAsked(): void
    {
        $this->seedTitle(1, 'movie');
        $tag = $this->createTag('Movies');
        $ruleId = $this->createRule('All movies', $tag['id']);
        $this->controller->setRuleEnabled($this->paneRequest('/ui/tags/rules/' . $ruleId . '/enabled', ['enabled' => '0'], 'rules', ['id' => (string) $ruleId]));

        $this->controller->runRule($this->paneRequest('/ui/tags/rules/run', ['id' => (string) $ruleId], 'rules'));
        self::assertTrue($this->paneData()['noticeIsError'], 'a rule that is off does not run unasked');
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM media_title_tags WHERE source_kind = 'rule'"));

        $this->controller->runRule($this->paneRequest('/ui/tags/rules/run', ['id' => (string) $ruleId, 'enable' => '1'], 'rules'));
        self::assertFalse($this->paneData()['noticeIsError']);
        self::assertSame(1, (int) $this->db->querySingle('SELECT enabled FROM tag_definitions WHERE id = ' . $ruleId));
        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(*) FROM media_title_tags WHERE source_kind = 'rule'"));
    }

    /**
     * Start From describes a starter's tag and makes nothing. The rule's Save makes the tag, and a
     * save that is refused makes none.
     */
    public function testAStartersTagIsMadeOnlyBySave(): void
    {
        $fields = $this->nested($this->decode($this->starterController->fields($this->jsonRequest('/ui/tags/rules/starters/fields', ['id' => 'remux-by-file-name']))), 'data');

        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'));
        self::assertSame(0, $fields['tag_id'] ?? null);
        $label = Cast::toString($this->nested($fields, 'tag')['label'] ?? '');
        self::assertNotSame('', $label);

        $body = [
            'name' => '',
            'starter' => 'remux-by-file-name',
            'tag_ids' => ['-1'],
            'assignment_mode' => 'maintain',
            'file_match_mode' => 'any_file',
            'enabled' => '0',
            'conditions_json' => $this->movieConditions(),
        ];
        $refused = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', $body, 'rules'));
        self::assertSame(422, $refused->getStatusCode());
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'));

        $saved = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', ['name' => 'Remux'] + $body, 'rules'));
        self::assertSame(200, $saved->getStatusCode());
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'));
        self::assertSame([$label], array_map(static fn($t): string => $t->label, $this->definitionRows()[0]->tags));

        $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', ['name' => 'Remux again'] + $body, 'rules'));
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'), 'a second save picks the tag the first one made');
    }

    /**
     * A starter's rule whose save is refused after the checks that need no tag, such as one
     * named like a rule already here, leaves no tag behind.
     */
    public function testAStartersRuleRefusedForItsNameMakesNoTag(): void
    {
        $other = $this->createTag('Movies');
        $this->createRule('Remux', $other['id']);
        $before = (int) $this->db->querySingle('SELECT COUNT(*) FROM tags');

        $refused = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', [
            'name' => 'remux',
            'starter' => 'remux-by-file-name',
            'tag_ids' => ['-1'],
            'assignment_mode' => 'maintain',
            'file_match_mode' => 'any_file',
            'enabled' => '0',
            'conditions_json' => $this->movieConditions(),
        ], 'rules'));

        self::assertSame(422, $refused->getStatusCode());
        self::assertSame($before, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'), 'the refused save made no tag');
        self::assertSame('A rule named Remux is here already. Choose another name.', $this->decode($refused)['error'] ?? null);
    }

    /**
     * A starter whose tag name belongs to an archived tag offers that tag and says it is archived.
     * The rule's Save brings it back, and a refused save leaves it archived and makes nothing.
     */
    public function testAStartersArchivedTagIsBroughtBackOnlyBySave(): void
    {
        $label = Cast::toString($this->nested($this->nested($this->decode($this->starterController->fields($this->jsonRequest('/ui/tags/rules/starters/fields', ['id' => 'remux-by-file-name']))), 'data'), 'tag')['label'] ?? '');
        $tag = $this->createTag($label);
        $tagId = Cast::toInt($tag['id']);
        self::assertTrue($this->db->exec('UPDATE tags SET is_archived = 1, archived_at = CURRENT_TIMESTAMP, archive_kind = \'user\' WHERE id = ' . $tagId));
        $archived = fn(): int => (int) $this->db->querySingle('SELECT is_archived FROM tags WHERE id = ' . $tagId);

        $fields = $this->nested($this->decode($this->starterController->fields($this->jsonRequest('/ui/tags/rules/starters/fields', ['id' => 'remux-by-file-name']))), 'data');
        self::assertSame($tagId, $fields['tag_id'] ?? null, 'Start From offers the archived tag.');
        self::assertTrue($fields['tag_archived'] ?? null);

        $body = [
            'name' => '',
            'starter' => 'remux-by-file-name',
            'tag_ids' => [(string) $tagId],
            'assignment_mode' => 'maintain',
            'file_match_mode' => 'any_file',
            'enabled' => '0',
            'conditions_json' => $this->movieConditions(),
        ];
        $refused = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', $body, 'rules'));
        self::assertSame(422, $refused->getStatusCode());
        self::assertSame(1, $archived(), 'a refused save leaves the tag archived');
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'));
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM tag_definitions WHERE kind = 'rule'"));

        $plain = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', ['name' => 'Plain', 'starter' => ''] + $body, 'rules'));
        self::assertSame(200, $plain->getStatusCode());
        self::assertSame(1, $archived(), 'a rule that names an archived tag without its starter brings nothing back');

        $saved = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', ['name' => 'Remux'] + $body, 'rules'));
        self::assertSame(200, $saved->getStatusCode(), $saved->getBody());
        self::assertSame(0, $archived(), 'the save brought the tag back');
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'), 'no second tag was made');
    }

    /**
     * Start From belongs to a new rule, so the starter an edit still posts from an earlier New
     * Rule dialog brings back none of the tags the rule holds, an archived one included.
     */
    public function testAnEditThatStillPostsAStarterBringsBackNoTag(): void
    {
        $label = Cast::toString($this->nested($this->nested($this->decode($this->starterController->fields($this->jsonRequest('/ui/tags/rules/starters/fields', ['id' => 'remux-by-file-name']))), 'data'), 'tag')['label'] ?? '');
        $tagId = Cast::toInt($this->createTag($label)['id']);
        $ruleId = $this->createRule('Remux', $tagId);
        self::assertTrue($this->db->exec('UPDATE tags SET is_archived = 1, archived_at = CURRENT_TIMESTAMP, archive_kind = \'user\' WHERE id = ' . $tagId));

        $edited = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', ['id' => (string) $ruleId, 'starter' => 'remux-by-file-name', 'enabled' => '0'] + $this->ruleBody('Remux renamed', $tagId), 'rules'));

        self::assertSame(200, $edited->getStatusCode(), $edited->getBody());
        self::assertSame(1, (int) $this->db->querySingle('SELECT is_archived FROM tags WHERE id = ' . $tagId), 'the edit left the tag archived');
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'), 'the edit made no tag');
    }

    /**
     * A starter's Save makes its new tag, or brings back its archived one, in the rule's own
     * write, so a save that fails while it writes changes no tag.
     */
    public function testAStartersSaveThatFailsWhileItWritesChangesNoTag(): void
    {
        $label = Cast::toString($this->nested($this->nested($this->decode($this->starterController->fields($this->jsonRequest('/ui/tags/rules/starters/fields', ['id' => 'remux-by-file-name']))), 'data'), 'tag')['label'] ?? '');
        self::assertTrue($this->db->exec("CREATE TEMP TRIGGER refuse_outputs BEFORE INSERT ON tag_definition_tags BEGIN SELECT RAISE(ABORT, 'outputs refused'); END"));
        $body = [
            'name' => 'Remux',
            'starter' => 'remux-by-file-name',
            'assignment_mode' => 'maintain',
            'file_match_mode' => 'any_file',
            'enabled' => '0',
            'conditions_json' => $this->movieConditions(),
        ];

        $failed = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', ['tag_ids' => ['-1']] + $body, 'rules'));
        self::assertNotSame(200, $failed->getStatusCode());
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'), 'the failed save left no new tag');

        self::assertTrue($this->db->exec('DROP TRIGGER refuse_outputs'));
        $tagId = Cast::toInt($this->createTag($label)['id']);
        self::assertTrue($this->db->exec('UPDATE tags SET is_archived = 1, archived_at = CURRENT_TIMESTAMP, archive_kind = \'user\' WHERE id = ' . $tagId));
        self::assertTrue($this->db->exec("CREATE TEMP TRIGGER refuse_outputs BEFORE INSERT ON tag_definition_tags BEGIN SELECT RAISE(ABORT, 'outputs refused'); END"));

        $failed = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', ['tag_ids' => [(string) $tagId]] + $body, 'rules'));
        self::assertNotSame(200, $failed->getStatusCode());
        self::assertSame(1, (int) $this->db->querySingle('SELECT is_archived FROM tags WHERE id = ' . $tagId), 'the failed save left the tag archived');

        $added = $this->starterController->add($this->paneRequest('/ui/tags/rules/starters/add', ['id' => 'remux-by-file-name'], 'rules'));
        self::assertStringContainsString('The starter rule was not added.', $added->getBody());
        self::assertSame(1, (int) $this->db->querySingle('SELECT is_archived FROM tags WHERE id = ' . $tagId), 'Add in Starter Rules that failed left the tag archived');
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM tag_definitions WHERE kind = 'rule'"));
    }

    /**
     * A rule made from a starter keeps the starter's description, as the same rule imported with
     * the Starter Rules tag set does, so Export Tag Set writes it back.
     */
    public function testARuleFromAStarterKeepsItsDescription(): void
    {
        $starter = $this->starters->find('remux-by-file-name')->getValue();
        self::assertIsArray($starter);
        self::assertNotSame('', $starter['description']);
        $description = fn(string $name): mixed => $this->db->querySingle("SELECT json_extract(config_json, '$.description') FROM tag_definitions WHERE kind = 'rule' AND name = '{$name}'");

        $this->starterController->add($this->paneRequest('/ui/tags/rules/starters/add', ['id' => 'remux-by-file-name'], 'rules'));
        self::assertSame($starter['description'], $description($starter['name']), 'Add in Starter Rules keeps it');

        $saved = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', [
            'name' => 'Remux from Start From',
            'starter' => 'remux-by-file-name',
            'tag_ids' => [Cast::toString($this->db->querySingle('SELECT MAX(id) FROM tags'))],
            'assignment_mode' => 'maintain',
            'file_match_mode' => 'any_file',
            'enabled' => '0',
            'conditions_json' => $this->movieConditions(),
        ], 'rules'));
        self::assertSame(200, $saved->getStatusCode(), $saved->getBody());
        self::assertSame($starter['description'], $description('Remux from Start From'), 'a save from Start From keeps it');
    }

    /** A rule named like another one is refused with the reason, whatever its case. */
    public function testARuleNamedLikeAnotherIsRefusedWithTheReason(): void
    {
        $tag = $this->createTag('Movies');
        $this->createRule('All movies', $tag['id']);

        $refused = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', $this->ruleBody('ALL  Movies', $tag['id']), 'rules'));

        self::assertSame(422, $refused->getStatusCode());
        self::assertSame('A rule named All movies is here already. Choose another name.', $this->decode($refused)['error'] ?? null);
        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(*) FROM tag_definitions WHERE kind = 'rule'"));
    }

    /** The rule dialog previews its conditions while the rule is still being typed. */
    public function testTheAdHocPreviewMatchesFromThePostedConditionsAlone(): void
    {
        $this->seedTitle(1, 'movie');
        $this->seedTitle(2, 'episode');

        $response = $this->controller->previewRule($this->request('/ui/tags/rules/preview', [
            'id' => '0',
            'conditions_json' => $this->movieConditions(),
            'file_match_mode' => 'any_file',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('partials/settings/tags/rule-preview.php', $this->lastTemplate());
        $preview = $this->lastData()['preview'] ?? null;
        self::assertInstanceOf(TitleTagRulePreview::class, $preview);
        self::assertSame([1], $preview->matchingTitleIds);
    }

    /**
     * Preview in a rule's menu opens the dry run of the stored rule in a dialog titled with the
     * rule's name, with the counts, the conditions sentence, and the matching sample open, and
     * with no Close of its own inside the dry run, because the dialog closes it.
     */
    public function testPreviewingAStoredRuleOpensItsDryRunInADialogNamedAfterIt(): void
    {
        $this->seedTitle(1, 'movie');
        $tag = $this->createTag('Movies');
        $ruleId = $this->createRule('All movies', $tag['id']);

        $response = $this->controller->previewRuleDialog(new Request('GET', '/partials/tags/rules/preview', ['id' => (string) $ruleId]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('partials/settings/tags/rule-preview-dialog.php', $this->lastTemplate());
        $preview = $this->lastData()['preview'] ?? null;
        self::assertInstanceOf(TitleTagRulePreview::class, $preview);
        self::assertSame([1], $preview->matchingTitleIds);
        $body = $response->getBody();
        self::assertMatchesRegularExpression('#<h2 class="modal-title" id="ttag-rule-preview-title">.*All movies.*</h2>#s', $body);
        self::assertStringContainsString('aria-labelledby="ttag-rule-preview-title"', $body);
        self::assertStringContainsString('1 title match', $body);
        self::assertStringContainsString('class="ttag-preview-explanation"', $body);
        self::assertStringContainsString('<details class="ttag-preview-sample" open>', $body);
        self::assertStringNotContainsString('data-ttag-preview-close', $body);
    }

    /** A rule deleted in another tab opens the page's error dialog with the reason, escaped. */
    public function testPreviewingAGoneRuleOpensTheErrorDialog(): void
    {
        $response = $this->controller->previewRuleDialog(new Request('GET', '/partials/tags/rules/preview', ['id' => '999']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('role="alertdialog"', $response->getBody());
        self::assertStringContainsString('This rule no longer exists.', $response->getBody());
        self::assertStringNotContainsString('<script', $response->getBody());
    }

    // Policies

    public function testSavingAPolicyAnswersThePoliciesPaneWithIt(): void
    {
        $tag = $this->createTag('Protected');

        $response = $this->controller->savePolicy($this->paneRequest('/ui/tags/policies/save', [
            'name' => 'Never delete',
            'policy_type' => 'protect_destructive',
            'enabled' => '1',
            'tag_ids' => [(string) $tag['id']],
        ], 'policies'));

        self::assertSame(200, $response->getStatusCode());
        $rows = $this->definitionRows();
        self::assertCount(1, $rows);
        self::assertSame('protect_destructive', $rows[0]->policyType);
        self::assertStringContainsString('Block move to trash', $response->getBody());
    }

    public function testAPolicyWithNoNameIsRefusedWith422(): void
    {
        $response = $this->controller->savePolicy($this->paneRequest('/ui/tags/policies/save', ['name' => '', 'policy_type' => 'protect_destructive'], 'policies'));

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('A policy needs a name and at least one tag.', $this->decode($response)['error']);
    }

    public function testTheOnSwitchTurnsAPolicyOffAndOn(): void
    {
        $policyId = $this->createPolicy();

        $off = $this->controller->setPolicyEnabled($this->paneRequest('/ui/tags/policies/' . $policyId . '/enabled', ['enabled' => '0'], 'policies', ['id' => (string) $policyId]));
        self::assertSame(0, (int) $this->db->querySingle('SELECT enabled FROM tag_definitions WHERE id = ' . $policyId));
        self::assertStringStartsWith('<tr class="ttag-row is-disabled"', ltrim($off->getBody()), 'the switch answers its row alone');
        self::assertStringContainsString('data-ttag-policy-enabled="0"', $off->getBody());

        $on = $this->controller->setPolicyEnabled($this->paneRequest('/ui/tags/policies/' . $policyId . '/enabled', ['enabled' => '1'], 'policies', ['id' => (string) $policyId]));
        self::assertSame(1, (int) $this->db->querySingle('SELECT enabled FROM tag_definitions WHERE id = ' . $policyId));
        self::assertStringContainsString('data-ttag-policy-enabled="1"', $on->getBody());
    }

    /** Rules and policies share one table, so a policy route must not switch a rule. */
    public function testThePolicySwitchLeavesARuleWithTheSameIdAlone(): void
    {
        $tag = $this->createTag('Keep');
        $ruleId = $this->createRule('Tag every movie', $tag['id']);

        $this->controller->setPolicyEnabled($this->paneRequest('/ui/tags/policies/' . $ruleId . '/enabled', ['enabled' => '0'], 'policies', ['id' => (string) $ruleId]));

        self::assertTrue($this->paneData()['noticeIsError']);
        self::assertSame(1, (int) $this->db->querySingle('SELECT enabled FROM tag_definitions WHERE id = ' . $ruleId));
    }

    public function testTheOnSwitchOfAGonePolicySaysSo(): void
    {
        $this->controller->setPolicyEnabled($this->paneRequest('/ui/tags/policies/999/enabled', ['enabled' => '0'], 'policies', ['id' => '999']));

        self::assertTrue($this->paneData()['noticeIsError']);
        self::assertSame('The safety policy no longer exists.', $this->paneData()['notice']);
    }

    /** A refused dialog save renders no pane, since htmx would not swap it and the footer says why. */
    public function testARefusedPolicySaveRendersNoPane(): void
    {
        $this->controller->savePolicy($this->paneRequest('/ui/tags/policies/save', ['name' => 'No tags', 'policy_type' => 'block_mutation'], 'policies'));

        self::assertSame([], $this->rendered);
    }

    public function testDeletingAPolicySaysSo(): void
    {
        $policyId = $this->createPolicy();

        $response = $this->controller->deletePolicy($this->paneRequest('/ui/tags/policies/delete', ['id' => (string) $policyId], 'policies'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Safety policy deleted.', $this->paneData()['notice']);
        self::assertSame([], $this->definitionRows());
    }

    /** The junction is shared with rules, so a policy delete aimed at a rule id must strip nothing. */
    public function testDeletingAPolicyWithARuleIdLeavesThatRuleAndItsOutputTagsAlone(): void
    {
        $tag = $this->createTag('Keep');
        $ruleId = $this->createRule('Tag every movie', $tag['id']);

        $this->controller->deletePolicy($this->paneRequest('/ui/tags/policies/delete', ['id' => (string) $ruleId], 'policies'));

        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(*) FROM tag_definitions WHERE id = {$ruleId} AND kind = 'rule'"));
        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(*) FROM tag_definition_tags WHERE definition_id = {$ruleId}"));
    }

    // Export and import

    /** The export body is the import payload, with no envelope, so the file round-trips. */
    public function testTheExportBodyIsTheImportPayloadAndRoundTrips(): void
    {
        $this->createTag('Movies');

        $export = $this->controller->export(new Request('GET', '/ui/tags/export'));
        self::assertSame(200, $export->getStatusCode());
        self::assertArrayNotHasKey('Content-Disposition', $export->getHeaders());
        $payload = $this->decode($export);
        self::assertArrayNotHasKey('ok', $payload);
        self::assertTrue($this->db->exec('DELETE FROM tags'));

        $import = $this->controller->import($this->paneRequest('/ui/tags/import', ['config_json' => json_encode($payload, JSON_THROW_ON_ERROR)]));

        self::assertSame(200, $import->getStatusCode());
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'));
        self::assertStringContainsString('id="ttag-nav"', $import->getBody());
        self::assertSame([MercureTopics::titleTags()], $this->publishedTopics);
    }

    /** An import takes at most the 2 MB every Import from File takes, and a larger one changes nothing. */
    public function testAnImportPastTheLimitIsRefusedByItsSizeAndChangesNothing(): void
    {
        $this->createTag('Movies');
        $json = '{"tags":[],"padding":"' . str_repeat('a', 3 * 1024 * 1024 - 24) . '"}';

        $import = $this->controller->import($this->paneRequest('/ui/tags/import', ['config_json' => $json]));

        self::assertSame(422, $import->getStatusCode());
        self::assertSame('The tag configuration is 3.00 MB, and a tag configuration takes at most 2.00 MB.', $this->decode($import)['error'] ?? null);
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'));
        self::assertSame([], $this->publishedTopics);
    }

    /** A Title Tags file is a plain file, so its rules and a connection's own schedule arrive off. */
    public function testAnImportNamesWhatArrivedOffAndWhereToTurnItOn(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (71, 'sonarr_71', 'Sonarr Main', 'sonarr', 1)"));
        $config = '{"assignment_mode":"maintain","file_match_mode":"any_file","conditions":[{"source":"title","field":"kind","operator":"eq","values":["movie"],"connector":"and","enabled":true}]}';
        $rule = static fn(int $id, string $name): array => ['id' => $id, 'kind' => 'rule', 'name' => $name, 'enabled' => 1, 'config_json' => $config];
        $file = static fn(array $sections): string => json_encode([
            'version' => TitleTagConfigurationTransfer::FORMAT_VERSION, 'tags' => [],
        ] + $sections, JSON_THROW_ON_ERROR);
        $schedule = ['tag_sync_connections' => [['connection_key' => 'sonarr_71', 'connection_type' => 'sonarr', 'sync_kind' => 'automatic',
            'direction_kind' => 'pull', 'schedule_kind' => 'own', 'interval_minutes' => 90, 'filters_json' => '[]']]];
        $import = fn(string $json): string => str_replace("\u{a0}", ' ', html_entity_decode(strip_tags($this->controller->import($this->paneRequest('/ui/tags/import', ['config_json' => $json]))->getBody()), ENT_QUOTES));

        self::assertStringContainsString(
            'Anything already here was left as it is. The rule "A <b>" arrived turned off, because a file starts no work by itself. Check it on the Auto Tagging page of Settings → Title Tags, and turn it on there.',
            $import($file(['tag_definitions' => [$rule(1, 'A <b>')]])),
        );
        self::assertSame(0, (int) $this->db->querySingle("SELECT enabled FROM tag_definitions WHERE kind = 'rule'"));
        self::assertStringContainsString(
            'The rules "B" and "C" arrived turned off, because a file starts no work by itself. Check each one on the Auto Tagging page of Settings → Title Tags, and turn it on there. The schedule "Sync Title Tags: Sonarr Main" arrived turned off too. Turn it on in Settings → System Schedules.',
            $import($file(['tag_definitions' => [$rule(1, 'B'), $rule(2, 'C')]] + $schedule)),
        );
        self::assertSame(0, (int) $this->db->querySingle("SELECT enabled FROM schedules WHERE system_key = 'title-tag-sync:71'"));

        // Each rule is here now, and each keeps the switch it has here.
        self::assertTrue($this->db->exec('UPDATE tag_definitions SET enabled = 1'));
        self::assertStringNotContainsString('arrived turned off', $import($file(['tag_definitions' => [$rule(1, 'B'), $rule(2, 'C')]] + $schedule)));
        self::assertSame(3, (int) $this->db->querySingle('SELECT SUM(enabled) FROM tag_definitions'));
    }

    /**
     * A line never ends inside the name of the page to go to, which once left "Settings →" at
     * the end of one line and "Title Tags" at the start of the next, so each name is joined
     * with no-break spaces.
     */
    public function testTheImportNoticeKeepsEachPageNameOnOneLine(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (71, 'sonarr_71', 'Sonarr Main', 'sonarr', 1)"));
        $config = '{"assignment_mode":"maintain","file_match_mode":"any_file","conditions":[{"source":"title","field":"kind","operator":"eq","values":["movie"],"connector":"and","enabled":true}]}';
        $json = json_encode([
            'version' => TitleTagConfigurationTransfer::FORMAT_VERSION, 'tags' => [],
            'tag_definitions' => [['id' => 1, 'kind' => 'rule', 'name' => 'B', 'enabled' => 1, 'config_json' => $config]],
            'tag_sync_connections' => [['connection_key' => 'sonarr_71', 'connection_type' => 'sonarr', 'sync_kind' => 'automatic',
                'direction_kind' => 'pull', 'schedule_kind' => 'own', 'interval_minutes' => 90, 'filters_json' => '[]']],
        ], JSON_THROW_ON_ERROR);
        $body = html_entity_decode($this->controller->import($this->paneRequest('/ui/tags/import', ['config_json' => $json]))->getBody(), ENT_QUOTES);

        self::assertStringContainsString("Settings\u{a0}→\u{a0}Title\u{a0}Tags", $body);
        self::assertStringContainsString("Settings\u{a0}→\u{a0}System\u{a0}Schedules", $body);
        self::assertDoesNotMatchRegularExpression('/Settings\s*→ |Settings →|→\s+(?:Title|System)\b/u', str_replace("\u{a0}", '_', $body));
    }

    public function testAskingToDownloadTheExportNamesTheFileAfterTheSelection(): void
    {
        $this->createTag('Movies');

        $whole = $this->controller->export(new Request('GET', '/ui/tags/export', query: ['download' => '1']));
        self::assertSame('attachment; filename="title-tags.json"', $whole->getHeaders()['Content-Disposition'] ?? null);

        $selection = $this->controller->export(new Request('GET', '/ui/tags/export', query: ['download' => '1', 'tag_ids' => '1,2']));
        self::assertSame('attachment; filename="title-tags-selection.json"', $selection->getHeaders()['Content-Disposition'] ?? null);
    }

    public function testImportingAnUnusablePayloadIs422(): void
    {
        $response = $this->controller->import($this->paneRequest('/ui/tags/import', ['config_json' => 'not json at all']));

        self::assertSame(422, $response->getStatusCode());
        self::assertFalse($this->decode($response)['ok']);
    }

    // The media page's title tags

    public function testTheTitleStripRefusesAnInvalidTitleIdWith400(): void
    {
        $response = $this->controller->titleTags(new Request('GET', '/partials/title/0/tags', routeParams: ['id' => '0']));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Invalid title ID.', $response->getBody());
        self::assertSame([], $this->rendered);
    }

    public function testTheTitleStripCarriesTheEditAndFileViewFlagsAndTheDisplayMode(): void
    {
        $this->seedTitle(1, 'movie');
        $this->createTag('Movies');

        $response = $this->controller->titleTags(new Request('GET', '/partials/title/1/tags', query: ['edit' => '1', 'file_view' => '1'], routeParams: ['id' => '1']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('partials/tags/title-strip.php', $this->lastTemplate());
        $data = $this->lastData();
        self::assertSame(1, $data['mediaTitleId']);
        self::assertTrue($data['editing']);
        self::assertTrue($data['fileView']);
        self::assertSame('chips', $data['displayMode']);
        self::assertIsArray($data['assignableTags']);
        self::assertCount(1, $data['assignableTags']);
    }

    /** The lane offers nothing to pick from and posts nothing, so it reads no catalog and mints no token. */
    public function testTheLaneReadsNoCatalogAndCarriesNoToken(): void
    {
        $this->seedTitle(1, 'movie');
        $this->createTag('Movies');

        $response = $this->controller->titleTags(new Request('GET', '/partials/title/1/tags', routeParams: ['id' => '1']));

        self::assertSame(200, $response->getStatusCode());
        $data = $this->lastData();
        self::assertSame([false, false, [], ''], [$data['editing'], $data['fileView'], $data['assignableTags'], $data['csrfToken']]);
        self::assertStringContainsString('id="title-tags-1"', $response->getBody());
    }

    /** The strip is the swap target, so a save answers with it rendered again. */
    public function testSavingManualTagsAnswersWithTheRerenderedStripAndItsTrigger(): void
    {
        $this->seedTitle(1, 'movie');
        $tag = $this->createTag('Movies');

        $response = $this->controller->saveTitleTags($this->request('/ui/title/1/tags/save', ['tag_ids' => [(string) $tag['id']]], ['id' => '1']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('partials/tags/title-strip.php', $this->lastTemplate());
        self::assertIsArray($this->lastData()['effectiveTags']);
        self::assertCount(1, $this->lastData()['effectiveTags']);
        self::assertSame('{"titleTagsChanged":{"media_title_ids":[1],"catalog_changed":false}}', $response->getHeaders()['HX-Trigger'] ?? null);
        self::assertSame([MercureTopics::titleTags()], $this->publishedTopics);
    }

    public function testSavingManualTagsWithNoTitleInTheRouteIs422(): void
    {
        $response = $this->controller->saveTitleTags($this->jsonRequest('/ui/title//tags/save', ['tag_ids' => []], ['id' => '0']));

        self::assertSame(422, $response->getStatusCode());
        self::assertFalse($this->decode($response)['ok']);
        self::assertSame([], $this->publishedTopics);
    }

    /** Connection tag changes write to the connection, and the trigger carries what it kept. */
    public function testSavingAppTagChangesWritesToTheAppAndReportsWhatItKept(): void
    {
        $this->seedTitle(1, 'movie');
        $now = '2026-08-31 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, address, port, api_key, created_at, updated_at)
             VALUES (1, 'sonarr', 'Sonarr', 'sonarr', 1, 'localhost', 1, 'test', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, tags_json, created_at, updated_at, service)
             VALUES (1, 1, 101, '[33]', '{$now}', '{$now}', 'sonarr')",
        ));

        $response = $this->controller->saveTitleTags($this->request('/ui/title/1/tags/save', [
            'tag_ids' => [],
            'app_tag_changes' => '[{"connection_id":1,"remove":["33"]}]',
        ], ['id' => '1']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([['operation' => 'remove', 'tag' => '33', 'title_ids' => [1], 'connection_id' => 1]], $this->gateway->applied);
        $trigger = json_decode($response->getHeaders()['HX-Trigger'] ?? '', true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($trigger);
        self::assertSame(['media_title_ids' => [1], 'catalog_changed' => false], $trigger['titleTagsChanged']);
        self::assertSame(
            ['media_title_id' => 1, 'writes' => [[
                'connection_id' => 1, 'connection_name' => 'Sonarr', 'tag_key' => '33', 'tag_label' => '33',
                'operation' => 'remove', 'status' => 'kept', 'message' => '', 'rule_names' => [], 'created' => false, 'typed_name' => '', 'sent_tag_id' => 0,
            ]]],
            $trigger['titleAppTagsSaved'],
        );
        self::assertSame([MercureTopics::titleTags()], $this->publishedTopics);
    }

    #[DataProvider('appTagProblems')]
    public function testAnAppWriteProblemRendersTheSavedEditorIntoTheDialogMount(bool $failed): void
    {
        $this->seedTitle(1, 'series');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type, enabled, address, port, api_key)
            VALUES (1, 'sonarr', 'Sonarr Main', 'sonarr', 1, 'localhost', 1, 'test')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, tags_json, created_at, updated_at, service)
            VALUES (1, 1, '101', '[33]', '', '', 'sonarr')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name)
            VALUES (1, 'sonarr', '33', 'anime-remote')"));
        if ($failed) {
            $this->gateway->failApplyOnConnectionIds = [1];
        } else {
            $this->gateway->reportTagsByTitle = [1 => ['33']];
        }
        $response = $this->controller->saveTitleTags(new Request(
            'POST',
            '/ui/title/1/tags/save',
            query: ['file_view' => '1'],
            body: ['app_tag_changes' => '[{"connection_id":1,"remove":["33"]}]'],
            routeParams: ['id' => '1'],
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('#title-tag-dialog-mount', $response->getHeaders()['HX-Retarget']);
        self::assertSame('innerHTML', $response->getHeaders()['HX-Reswap']);
        self::assertTrue($this->lastData()['editing']);
        self::assertTrue($this->lastData()['fileView']);
        self::assertStringContainsString('data-app-tag-result', $response->getBody());
        self::assertStringContainsString($failed ? 'Sonarr Main could not remove 33.' : 'Sonarr Main added 33 back.', $response->getBody());
        self::assertStringContainsString('data-app-tag-section="1"', $response->getBody());
        self::assertStringContainsString('Open tag settings', $response->getBody());
        self::assertStringContainsString('Applies to the whole title, not only this file.', $response->getBody());
        self::assertStringContainsString('titleAppTagsSaved', $response->getHeaders()['HX-Trigger']);
    }

    /** @return iterable<string, array{bool}> */
    public static function appTagProblems(): iterable
    {
        yield 'reverted' => [false];
        yield 'failed' => [true];
    }

    /** Unreadable app tag changes are refused before anything is written. */
    #[DataProvider('refusedAppTagChanges')]
    public function testRefusedAppTagChangesAre422AndWriteNothing(string $changes, string $message): void
    {
        $this->seedTitle(1, 'movie');
        $tag = $this->createTag('Movies');
        $before = $this->databaseRows($this->db);

        $response = $this->controller->saveTitleTags($this->jsonRequest('/ui/title/1/tags/save', [
            'tag_ids' => [(string) $tag['id']],
            'app_tag_changes' => $changes,
        ], ['id' => '1']));

        self::assertSame([422, ['ok' => false, 'error' => $message]], [$response->getStatusCode(), $this->decode($response)]);
        self::assertSame([$before, [], []], [$this->databaseRows($this->db), $this->publishedTopics, $this->gateway->applied]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedAppTagChanges(): iterable
    {
        yield 'malformed JSON' => ['[{', 'Connection tag changes must be a JSON list.'];
        yield 'an object' => ['{"connection_id":1}', 'Connection tag changes must be a list.'];
        yield 'an unknown connection' => ['[{"connection_id":9,"add":["1"]}]', 'Connection 9 no longer exists.'];
    }

    /** Excluding a rule from one title is the escape hatch for a rule that is wrong there. */
    public function testExcludingARuleForOneTitleDropsItsTagFromThatTitleOnly(): void
    {
        $this->seedTitle(1, 'movie');
        $this->seedTitle(2, 'movie');
        $tag = $this->createTag('Movies');
        $ruleId = $this->createRule('All movies', $tag['id']);
        $this->controller->runRule($this->paneRequest('/ui/tags/rules/run', ['id' => (string) $ruleId], 'rules'));

        $response = $this->controller->excludeRuleForTitle($this->request('/ui/title/1/tags/exclude-rule', ['rule_id' => (string) $ruleId], ['id' => '1']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('partials/tags/title-strip.php', $this->lastTemplate());
        self::assertSame([], $this->lastData()['effectiveTags']);
        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(*) FROM media_title_tags WHERE media_title_id = 2 AND source_kind = 'rule'"));
    }

    public function testExcludingAnUnknownRuleIs422(): void
    {
        $response = $this->controller->excludeRuleForTitle($this->jsonRequest('/ui/title/1/tags/exclude-rule', ['rule_id' => '999'], ['id' => '1']));

        self::assertSame(422, $response->getStatusCode());
        self::assertFalse($this->decode($response)['ok']);
    }

    public function testHideAndShowAnswerWithTheStripAndPublishTheTitleChange(): void
    {
        $this->seedTitle(1, 'movie');
        $tag = $this->createTag('Movies');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'radarr', 'Radarr', 'radarr')"));
        $statement = $this->db->prepare("INSERT INTO tag_mappings
            (id, connection_id, remote_key, remote_name, tag_id, direction, created_at, updated_at)
            VALUES (1, 1, '1', 'Movies', :tag_id, 'bidirectional', '2026-01-01', '2026-01-01')");
        self::assertNotFalse($statement);
        $statement->bindValue(':tag_id', $tag['id'], SQLITE3_INTEGER);
        $inserted = $statement->execute();
        self::assertNotFalse($inserted);
        $inserted->finalize();
        $statement->close();
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_titles
            (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at)
            VALUES (1, 1, 'radarr', '1', '[1]', '2026-01-01', '2026-01-01')"));

        foreach (['hideAppTagForTitle' => 0, 'showAppTagForTitle' => 1] as $method => $tagCount) {
            $this->publishedTopics = [];
            $response = $this->controller->{$method}($this->request('/tags', ['mapping_id' => '1'], ['id' => '1']));

            self::assertSame(200, $response->getStatusCode());
            self::assertSame('partials/tags/title-strip.php', $this->lastTemplate());
            $effectiveTags = $this->lastData()['effectiveTags'];
            self::assertIsArray($effectiveTags);
            self::assertCount($tagCount, $effectiveTags);
            self::assertSame('{"titleTagsChanged":{"media_title_ids":[1],"catalog_changed":false}}', $response->getHeaders()['HX-Trigger'] ?? null);
            self::assertSame([MercureTopics::titleTags()], $this->publishedTopics);
        }
    }

    #[DataProvider('invalidAppTagLinks')]
    public function testInvalidAppTagLinksReturn422(string $method, mixed $mappingId, bool $json): void
    {
        $this->seedTitle(1, 'movie');
        $this->publishedTopics = [];
        $before = $this->databaseRows($this->db);
        $request = new Request(
            'POST',
            '/tags',
            headers: $json ? ['Accept' => 'application/json'] : [],
            body: ['mapping_id' => $mappingId],
            routeParams: ['id' => '1'],
        );

        $response = $method === 'hideAppTagForTitle'
            ? $this->controller->hideAppTagForTitle($request)
            : $this->controller->showAppTagForTitle($request);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame($before, $this->databaseRows($this->db));
        self::assertSame([], $this->publishedTopics);
        self::assertNull($response->getHeaders()['HX-Trigger'] ?? null);
        self::assertNotSame([], $this->responseErrors($response));
    }

    /** @return iterable<string, array{string, mixed, bool}> */
    public static function invalidAppTagLinks(): iterable
    {
        foreach (['hideAppTagForTitle', 'showAppTagForTitle'] as $method) {
            foreach ([false, true] as $json) {
                foreach (['missing' => null, 'malformed' => 'bad', 'negative' => '-1', 'unknown' => '999'] as $kind => $id) {
                    yield $method . $kind . (int) $json => [$method, $id, $json];
                }
            }
        }
    }

    // Helpers

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $routeParams
     */
    private function request(string $path, array $body = [], array $routeParams = []): Request
    {
        return new Request('POST', $path, body: ['_csrf' => self::CSRF] + $body, routeParams: $routeParams);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $routeParams
     */
    private function jsonRequest(string $path, array $body = [], array $routeParams = []): Request
    {
        return new Request('POST', $path, headers: ['Accept' => 'application/json'], body: ['_csrf' => self::CSRF] + $body, routeParams: $routeParams);
    }

    /**
     * An action posted from a pane, which carries the pane's view with its own fields.
     *
     * @param array<string, mixed> $body
     * @param array<string, string> $routeParams
     */
    private function paneRequest(string $path, array $body, string $view = 'all', array $routeParams = []): Request
    {
        return new Request('POST', $path, headers: ['HX-Request' => 'true'], body: ['_csrf' => self::CSRF, 'view' => $view] + $body, routeParams: $routeParams);
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function nested(array $body, string $key): array
    {
        $value = $body[$key] ?? null;
        self::assertIsArray($value, $key . ' should be an array.');

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $body
     * @return list<mixed>
     */
    private function listOf(array $body, string $key): array
    {
        $value = $body[$key] ?? null;
        self::assertIsList($value, $key . ' should be a list.');

        return $value;
    }

    private function lastTemplate(): string
    {
        self::assertNotSame([], $this->rendered, 'Nothing was rendered.');

        return $this->rendered[count($this->rendered) - 1]['template'];
    }

    /** @return array<string, mixed> */
    private function lastData(): array
    {
        self::assertNotSame([], $this->rendered, 'Nothing was rendered.');

        return $this->rendered[count($this->rendered) - 1]['data'];
    }

    /** @return array<string, mixed> The data of the last pane rendered. */
    private function paneData(): array
    {
        foreach (array_reverse($this->rendered) as $render) {
            if ($render['template'] === 'partials/settings/tags/pane.php') {
                return $render['data'];
            }
        }
        self::fail('No pane was rendered.');
    }

    /** @return list<TagViewDefinitionRow> */
    private function definitionRows(): array
    {
        $rows = $this->paneData()['rows'] ?? null;
        self::assertInstanceOf(TagViewPage::class, $rows);
        $definitions = [];
        foreach ($rows->rows as $row) {
            self::assertInstanceOf(TagViewDefinitionRow::class, $row);
            $definitions[] = $row;
        }

        return $definitions;
    }

    /** @return array{id: int, tag_key: string} */
    private function createTag(string $label): array
    {
        $response = $this->controller->save($this->jsonRequest('/ui/tags/save', ['label' => $label]));
        self::assertSame(200, $response->getStatusCode(), 'Tag fixture could not be created.');
        $tag = $this->nested($this->nested($this->decode($response), 'data'), 'tag');
        $this->rendered = [];
        $this->publishedTopics = [];

        return ['id' => Cast::toInt($tag['id']), 'tag_key' => Cast::toString($tag['tag_key'])];
    }

    /** @return list<string> the first column of each row */
    private function column(string $sql): array
    {
        $query = $this->db->query($sql);
        self::assertNotFalse($query, $this->db->lastErrorMsg());
        $values = [];
        while (is_array($row = $query->fetchArray(SQLITE3_NUM))) {
            $values[] = Cast::toString($row[0]);
        }
        $query->finalize();

        return $values;
    }

    private function movieConditions(): string
    {
        return json_encode([['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['movie']]], JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function ruleBody(string $name, int $tagId): array
    {
        return [
            'name' => $name,
            'tag_ids' => [(string) $tagId],
            'assignment_mode' => 'maintain',
            'file_match_mode' => 'any_file',
            'enabled' => '1',
            'conditions_json' => $this->movieConditions(),
        ];
    }

    /** A maintain rule matching every movie title. */
    private function createRule(string $name, int $tagId): int
    {
        $response = $this->controller->saveRule($this->paneRequest('/ui/tags/rules/save', $this->ruleBody($name, $tagId), 'rules'));
        self::assertSame(200, $response->getStatusCode(), 'Rule fixture could not be created.');
        $this->rendered = [];
        $this->publishedTopics = [];

        return (int) $this->db->querySingle("SELECT MAX(id) FROM tag_definitions WHERE kind = 'rule'");
    }

    private function createPolicy(): int
    {
        $tag = $this->createTag('Protected');
        $this->controller->savePolicy($this->paneRequest('/ui/tags/policies/save', [
            'name' => 'Never delete',
            'policy_type' => 'protect_destructive',
            'tag_ids' => [(string) $tag['id']],
        ], 'policies'));
        $this->rendered = [];

        return (int) $this->db->querySingle("SELECT id FROM tag_definitions WHERE kind = 'policy'");
    }

    /** One title with one item and one file, ids derived from the title id. */
    private function seedTitle(int $titleId, string $kind): void
    {
        $now = '2026-08-31 00:00:00';
        $itemId = $titleId * 10;
        $fileId = $titleId * 100;
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at)
             VALUES ({$titleId}, 'Title {$titleId}', '/media/title-{$titleId}', '{$kind}', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at)
             VALUES ({$itemId}, {$titleId}, '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES ({$fileId}, {$itemId}, '/media/title-{$titleId}/file.mkv', 'file.mkv', 'mkv', 1, 1, '{$now}')",
        ));
    }

    public function testMalformedRuleConditionsAreRefusedBeforeSavingOrPreviewing(): void
    {
        $request = new Request('POST', '/ui/tags/rules/save', body: ['name' => 'Broken rule', 'conditions_json' => '{broken']);
        $saved = $this->controller->saveRule($request);
        self::assertSame(422, $saved->getStatusCode());
        self::assertStringContainsString('The conditions could not be read. Reload the page and try again.', $saved->getBody());
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM tag_definitions WHERE kind = 'rule'"));
        $preview = $this->controller->previewRule($request);
        self::assertSame(422, $preview->getStatusCode());
        self::assertStringContainsString('The conditions could not be read. Reload the page and try again.', $preview->getBody());
    }

}
