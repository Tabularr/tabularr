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
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TagSets\TagSetExporter;
use App\Library\TitleTags\TagSets\TagSetFileReader;
use App\Library\TitleTags\TagSets\TagSetImporter;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Realtime\Mercure\MercurePublisher;
use App\Web\Controllers\TitleTagSetController;
use App\Web\Controllers\TitleTagStarterController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CsrfService;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\TagSyncFixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * {@see TitleTagSetController}: a tag set is read and checked again before any of it is shown,
 * whether it comes with the app or from a file such as the website's, and an import adds it with every
 * rule off, sends nothing, and answers the Auto Tagging pane with the rules whose previews follow.
 */
final class TitleTagSetControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string CSRF = 'set-token';

    private SqliteConnection $db;
    private TitleTagSetController $controller;
    private TagSyncFixture $fixture;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $root = $this->createTemporaryDirectory('tag-sets');
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 4));
        $config->method('getDataDir')->willReturn($root);
        $config->method('getDbDir')->willReturn('');
        $config->method('settingString')->willReturn('chips');
        $config->method('settingInt')->willReturn(15);
        $transaction = new MediaWriteTransaction($main, $logger, $factory);
        $this->fixture = TagSyncFixture::create($main, $logger, $factory, $transaction, $config);
        $included = new IncludedTagSets($config, $logger);
        $groups = new TagGroupRepository($main, $logger, $factory);
        $rules = new TitleTagRuleRepository($main, $logger, $factory, resultHandler: new ResultHandler($logger));
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn(self::CSRF);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturn(Result::success('published'));

        $this->controller = new TitleTagSetController(
            $included,
            new TagSetFileReader(),
            new TagSetImporter($this->fixture->tagRepository, $this->fixture->tags, $groups, $rules, $transaction),
            new TagSetExporter($this->fixture->tagRepository, $groups, $rules),
            $rules,
            $this->fixture->paneIsland($renderer, $csrf, $included),
            $publisher,
            new ResultHandler($logger),
            new SpyLogger(),
            \Tests\Support\Config\FixedLibraryRegistry::withMusic(),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @param array<string, mixed> $tag what the tag holds beside its own */
    private static function set(array $tag = []): string
    {
        return (string) json_encode(['version' => 1, 'made_with' => '0.1.0', 'preset_type' => 'tag_set', 'name' => 'Disc Rips', 'config' => [
            'tags'  => [$tag + ['key' => 'remux', 'label' => 'Remux', 'color' => 'style-teal', 'icon' => 'fa-compact-disc']],
            'rules' => [['name' => 'Remux in the Name', 'tags' => ['remux'], 'assignment_mode' => 'maintain', 'file_match_mode' => 'any_file', 'conditions' => [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['remux']]]]],
        ]]);
    }

    /** @param array<string, string> $body */
    private static function post(string $path, array $body): Request
    {
        return new Request('POST', $path, headers: ['HX-Request' => 'true'], body: ['_csrf' => self::CSRF] + $body);
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        $decoded = Cast::toStringKeyedArray(json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR));

        return Cast::toStringKeyedArray($decoded['data'] ?? $decoded);
    }

    private function number(string $sql): int
    {
        return (int) $this->db->querySingle($sql);
    }

    public function testAnIncludedSetIsPreviewedWithWhatItAddsAndItsRulesInWords(): void
    {
        self::assertTrue($this->fixture->tags->save(null, 'remux', '')->isSuccess());

        $answer = $this->controller->preview(self::post('/ui/tags/sets/preview', ['source' => 'included', 'id' => 'starter-rules']));

        self::assertSame(200, $answer->getStatusCode());
        $data = self::data($answer);
        self::assertSame('', $data['refused']);
        $plan = Cast::toStringKeyedArray($data['plan']);
        self::assertSame(1, $plan['taken']);
        $taken = array_values(array_filter(array_map(Cast::toStringKeyedArray(...), Cast::toList($plan['tags'])), static fn(array $tag): bool => $tag['taken'] !== null));
        self::assertSame('Remux 2', $taken[0]['rename'] ?? null);
        self::assertSame('File Filename contains “remux”', array_column(array_map(Cast::toStringKeyedArray(...), Cast::toList($plan['rules'])), 'when', 'name')['Remux by File Name'] ?? null);
        self::assertStringContainsString('"preset_type": "tag_set"', Cast::toString($data['json']));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM tag_definitions'), 'A preview adds nothing.');
    }

    public function testAFileThatCarriesALinkAnswersWhyAndNoPlan(): void
    {
        $data = self::data($this->controller->preview(self::post('/ui/tags/sets/preview', ['source' => 'file', 'set_json' => self::set(['links' => [['remote_key' => '7']]])])));

        self::assertSame('Tag 1 holds “links”. A tag set never carries a link to a connection.', $data['refused']);
        self::assertNull($data['plan']);
    }

    public function testASetFromTheWebsiteIsCheckedAgainHere(): void
    {
        $file = (string) json_encode(['version' => 1, 'preset_type' => 'tag_set', 'name' => 'Movies Only', 'config' => [
            'tags'  => [['key' => 'movie', 'label' => 'Movie Library']],
            'rules' => [['name' => 'Movies', 'tags' => ['movie'], 'assignment_mode' => 'maintain', 'file_match_mode' => 'any_file', 'conditions' => [['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['Movies'], 'by' => 'name']]]],
        ]]);

        $data = self::data($this->controller->preview(self::post('/ui/tags/sets/preview', ['source' => 'file', 'set_json' => $file])));

        self::assertSame('Rule 1, condition 1 reads Library. A tag set never names a library.', $data['refused']);
        self::assertNull($data['plan']);
    }

    public function testThePageAsksTheWebsiteForNoSet(): void
    {
        $answer = $this->controller->preview(self::post('/ui/tags/sets/preview', ['source' => 'online', 'id' => 'b0000001']));

        self::assertSame(422, $answer->getStatusCode());
        self::assertSame('Choose where the tag set comes from.', self::data($answer)['error'] ?? null);
    }

    public function testATakenNameNeedsAChoiceAndAnImportAnswersTheAutoTaggingPaneWithItsRules(): void
    {
        self::assertTrue($this->fixture->tags->save(null, 'Remux', '', 'style-red')->isSuccess());

        $refused = $this->controller->import(self::post('/ui/tags/sets/import', ['view' => 'rules', 'set_json' => self::set(), 'choices_json' => '{}']));
        $added = $this->controller->import(self::post('/ui/tags/sets/import', ['view' => 'rules', 'set_json' => self::set(), 'choices_json' => '{"remux": {"choice": "rename", "label": "Remux Release"}}']));

        self::assertSame(422, $refused->getStatusCode());
        self::assertSame(NameMark::fromStars('“Remux” is a tag here. Choose *Use Yours* or *Rename* for it.'), self::data($refused)['error'] ?? null);
        self::assertSame(200, $added->getStatusCode());
        $ruleId = $this->number("SELECT id FROM tag_definitions WHERE name = 'Remux in the Name'");
        self::assertGreaterThan(0, $ruleId);
        self::assertArrayNotHasKey(TitleTagStarterController::ADDED_HEADER, $added->getHeaders(), 'a set opens no preview of its own');
        self::assertStringNotContainsString('title-tag-rule-preview', $added->getBody(), 'the table holds no preview');
        self::assertStringContainsString('Added 1 tag and 1 rule, each off.', html_entity_decode(str_replace('&nbsp;', ' ', $added->getBody())));
        self::assertSame(0, $this->number('SELECT enabled FROM tag_definitions'));
        self::assertSame('Remux Release', $this->db->querySingle('SELECT t.label FROM tags t JOIN tag_definition_tags dt ON dt.tag_id = t.id'));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
    }

    public function testATamperedTextIsReadAgainWhenItIsAdded(): void
    {
        $answer = $this->controller->import(self::post('/ui/tags/sets/import', ['view' => 'rules', 'set_json' => self::set(['sends' => [['connection' => 1]]]), 'choices_json' => '{}']));

        self::assertSame(422, $answer->getStatusCode());
        self::assertSame('Tag 1 holds “sends”. A tag set never sends to a connection.', self::data($answer)['error'] ?? null);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM tags'));
    }

    public function testExportHandsOutTheSetAsAFileAndTheViewListsTheIncludedSets(): void
    {
        $this->controller->import(self::post('/ui/tags/sets/import', ['view' => 'rules', 'set_json' => self::set(), 'choices_json' => '{}']));
        $ruleId = $this->number('SELECT id FROM tag_definitions');

        $download = $this->controller->export(new Request('GET', '/ui/tags/sets/export', query: ['name' => 'Disc Rips', 'tag_ids' => '', 'rule_ids' => (string) $ruleId, 'download' => '1']));
        $rules = Cast::toStringKeyedArray(json_decode($this->controller->rules(new Request('GET', '/ui/tags/sets/rules'))->getBody(), true, 512, JSON_THROW_ON_ERROR))['data'] ?? null;

        self::assertSame('attachment; filename="tag-set-disc-rips.json"', $download->getHeaders()['Content-Disposition'] ?? null);
        self::assertTrue((new TagSetFileReader())->read($download->getBody())->isSuccess());
        self::assertSame([['id' => $ruleId, 'name' => 'Remux in the Name', 'tag_ids' => [$this->number('SELECT id FROM tags')]]], $rules);
    }
}
