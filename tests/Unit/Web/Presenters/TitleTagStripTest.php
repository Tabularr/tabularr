<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\State\TitleTagChange;
use App\Library\TitleTags\State\TitleTagSource;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Library\TitleTags\TitleTagRepository;
use App\Web\Presenters\TitleTagStrip;
use App\Web\Security\CsrfService;
use App\Web\Services\TitleModalArt;
use PHPUnit\Framework\TestCase;
use Tests\Support\TitleTagStackFactory;
use Tests\Support\Web\CheckedViewRenderer;

/** Pins the lane the detail panel renders inline and the tags endpoint's answers. */
final class TitleTagStripTest extends TestCase
{
    private SqliteConnection $db;
    private TitleTagStrip $strip;
    private TitleTagStackFactory $stack;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, self::createStub(\App\Core\Logging\LoggerInterface::class));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $factory = new SqliteRunnerFactory();
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('strip-token');
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnMap([
            ['ui.title_tags_in_detail', 'fit'],
            ['ui.title_tags_order_in_detail', 'manual_first'],
        ]);
        $this->stack = TitleTagStackFactory::over($main, $logger, $factory);
        $this->strip = new TitleTagStrip(
            new TitleTagAssignmentRepository($main, $logger, $factory, $this->stack->changes),
            new TitleTagRepository($main, $logger, $factory),
            $csrf,
            $config,
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            new ResultHandler($logger),
            \Tests\Support\TitleAppTagEditorFactory::create($main, $logger, $factory),
            self::createStub(TitleModalArt::class),
            new \App\Web\Presenters\TitleTagChangeText(new \App\Core\Utils\DateFormatter()),
            new \App\Web\Query\TitleTagHistoryQuery($main, $logger, $factory),
        );
        $now = '2026-10-08 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at)
             VALUES (1, 'anime', 'Anime', 'anime', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
             VALUES (7, 1, 'person', '', '{$now}')",
        ));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * Decision 2 A: Edit Title Tags gives each tag a tooltip naming its last change, and a History
     * section listing the title's tag changes, newest first, with who made each one.
     */
    public function testDecision2TheEditorNamesEachTagsLastChangeAndListsTheHistory(): void
    {
        $now = '2026-10-08 00:00:00';
        self::assertTrue($this->db->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at) VALUES (7, 'Show', 'show', '/show', 'series', '{$now}', '{$now}')"));
        self::assertTrue($this->db->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (2, 'kids', 'Kids', 'kids', '{$now}', '{$now}')"));
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'plex', 'Lab Plex', 'plex')"));
        self::assertTrue($this->stack->changes->apply([
            TitleTagChange::add(7, 2, TitleTagSource::connection(3)),
            TitleTagChange::remove(7, 1, TitleTagSource::person()),
        ])->isSuccess());

        $html = $this->strip->response(7, false, true)->getBody();

        self::assertStringContainsString('Added by a change in Lab Plex, ', $html);
        self::assertMatchesRegularExpression('/<summary>History<\/summary>.*The tag “Anime” was removed by you in Tabularr\..*The tag “Kids” was added by a change in Lab Plex\./s', $html);
    }

    /**
     * Each History line says what changed, where, and by whom, for every kind of source: a person
     * in Tabularr or in a connection's section of Edit Title Tags, a connection, a rule, and
     * Tabularr's own merges, and names a rule or connection that was deleted as such.
     */
    public function testEachHistoryLineSaysWhatChangedWhereAndByWhom(): void
    {
        $text = new \App\Web\Presenters\TitleTagChangeText(new \App\Core\Utils\DateFormatter());
        $line = static fn(bool $added, \App\Library\TitleTags\State\TitleTagSourceKind $kind, string $source = '', string $via = '', ?int $conflict = null): string
            => $text->historyLine(new \App\Web\Query\TitleTagHistoryEntry('Dont Auto Search', $added, $kind, $source, $via, $conflict, '2026-12-14 10:00:00'));
        $kind = \App\Library\TitleTags\State\TitleTagSourceKind::class;

        self::assertSame([
            'The tag “Dont Auto Search” was removed by you in Tabularr.',
            NameMark::fromStars('The tag “Dont Auto Search” was added by you in the Lab Plex section of *Edit Title Tags*.'),
            'The tag “Dont Auto Search” was removed by a change in Lab Plex.',
            'The tag “Dont Auto Search” was removed by a change in a connection that was deleted since.',
            NameMark::fromStars('The tag “Dont Auto Search” was added by the *Auto Tagging* rule “Anime”.'),
            NameMark::fromStars('The tag “Dont Auto Search” was removed by an *Auto Tagging* rule that was deleted since.'),
            'The tag “Dont Auto Search” was added by Tabularr when it merged two tags or two titles.',
            'The tag “Dont Auto Search” was added by a change in Lab Plex. Another change removed it between the same two syncs, and an addition wins.',
            'The tag “Dont Auto Search” was removed by you in Tabularr. Another change added it between the same two syncs, and an addition wins, so the tag stayed.',
        ], [
            $line(false, $kind::Person),
            $line(true, $kind::Person, '', 'Lab Plex'),
            $line(false, $kind::Connection, 'Lab Plex'),
            $line(false, $kind::Connection),
            $line(true, $kind::Rule, 'Anime'),
            $line(false, $kind::Rule),
            $line(true, $kind::Tabularr),
            $line(true, $kind::Connection, 'Lab Plex', '', 4),
            $line(false, $kind::Person, '', '', 4),
        ]);
    }

    public function testTheLaneCarriesTheChipsOnTheRootALiveUpdateFinds(): void
    {
        $html = $this->strip->laneHtml(7, true);

        self::assertStringContainsString('id="title-tags-7"', $html);
        self::assertStringContainsString('data-file-view="1"', $html);
        self::assertStringContainsString('Anime', $html);
        self::assertStringNotContainsString('strip-token', $html);
    }

    public function testAFailedLaneReadKeepsTheRootAndSaysSo(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE media_title_tags'));

        $html = $this->strip->laneHtml(7, false);

        self::assertStringContainsString('id="title-tags-7"', $html);
        self::assertStringContainsString('Title tags could not be loaded.', $html);
        self::assertStringNotContainsString('is-empty', $html);
    }

    public function testTheEditorOffersTheCatalogAndCarriesTheToken(): void
    {
        $response = $this->strip->response(7, false, true);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('strip-token', $response->getBody());
        self::assertStringContainsString('data-title-tag-dialog', $response->getBody());
    }

    /** The lane never reads the catalog, so only the editor fails when the catalog cannot be read. */
    public function testOnlyTheEditorNeedsTheCatalog(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE tags'));
        self::assertTrue($this->db->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY, sort_order INTEGER, label_normalized TEXT)'));
        self::assertTrue($this->db->exec('DELETE FROM media_title_tags'));

        self::assertSame(
            [200, 500],
            [$this->strip->response(7, false, false)->getStatusCode(), $this->strip->response(7, false, true)->getStatusCode()],
        );
    }

    public function testAFailedReadAnswersTheEndpointWith500(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE media_title_tags'));

        self::assertSame(500, $this->strip->response(7, false, false)->getStatusCode());
    }

    public function testWarningReadFailureFailsTheEditorButLeavesTheLaneAvailable(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr', 'Sonarr', 'sonarr')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, tags_json, created_at, updated_at, service)
            VALUES (7, 1, '101', '[33]', '', '', 'sonarr')"));
        self::assertTrue($this->db->exec('DROP TABLE mediamanager_auto_tag_rules'));

        self::assertSame(500, $this->strip->response(7, false, true)->getStatusCode());
        self::assertSame(200, $this->strip->response(7, false, false)->getStatusCode());
    }

    public function testResultTextAndAppNamesCannotCloseTheConfigScriptOrInjectMarkup(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr', '</script><b>App</b>', 'sonarr')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings (id, connection_id, tag_id, remote_key, direction, created_at, updated_at)
            VALUES (10, 1, 1, '33', 'bidirectional', '', '')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, tags_json, created_at, updated_at, service)
            VALUES (7, 1, '101', '[33]', '', '', 'sonarr')"));
        $outcome = new \App\Library\TitleTags\Models\TitleAppTagEditOutcome(7, [
            new \App\Library\TitleTags\Models\AppTagWrite(
                1,
                '</script><b>App</b>',
                '33',
                '<b>Tag</b>',
                \App\Library\TitleTags\Remote\RemoteTagOperation::Remove,
                \App\Library\TitleTags\Models\AppTagWriteStatus::Reverted,
            ),
        ], 0);
        $html = $this->strip->response(7, false, true, $outcome)->getBody();

        self::assertStringContainsString('&lt;b&gt;Tag&lt;/b&gt;', $html);
        self::assertStringContainsString('data-app-tag-hide="10"', $html);
        self::assertStringNotContainsString('<b>App</b>', $html);
        self::assertStringContainsString('\\u003C/script\\u003E', $html);
        self::assertSame(1, substr_count($html, '</script>'));
    }

    public function testLaneUsesConfiguredOrderingAndChipSize(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (2, 'zulu', 'Zulu', 'zulu', '', '')"));
        self::assertTrue($this->db->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES (7, 2, 'person', '', '')"));
        self::assertTrue($this->db->exec("UPDATE media_title_tags SET source_kind = 'rule', source_key = '1' WHERE tag_id = 1"));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnMap([['ui.title_tags_in_detail', 'fit'], ['ui.title_tags_order_in_detail', 'alphabetical']]);
        $config->method('settingBool')->willReturn(false);
        $strip = new TitleTagStrip(new TitleTagAssignmentRepository($main, $logger, $factory, TitleTagStackFactory::over($main, $logger, $factory)->changes), new TitleTagRepository($main, $logger, $factory), self::createStub(CsrfService::class), $config, new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'), new ResultHandler($logger), \Tests\Support\TitleAppTagEditorFactory::create($main, $logger, $factory), self::createStub(TitleModalArt::class), new \App\Web\Presenters\TitleTagChangeText(new \App\Core\Utils\DateFormatter()), new \App\Web\Query\TitleTagHistoryQuery($main, $logger, $factory));
        $html = $strip->laneHtml(7, false);
        self::assertMatchesRegularExpression('/title-tag-chip-label"><bdi>Anime.*title-tag-chip-label"><bdi>Zulu/s', $html);
        self::assertStringNotContainsString('title-tag-lane--sm', $html);
        self::assertTrue($this->db->exec('DROP TABLE media_title_tags'));
        $failure = $strip->response(7, false, false);
        self::assertSame(500, $failure->getStatusCode());
        self::assertStringContainsString('empty-state--error', $failure->getBody());
    }
}
