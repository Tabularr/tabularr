<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\TitleTagDeleteService;
use App\MediaTable\Presets\UiPresetRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\TagSyncFixture;

/**
 * A tag delete against the production schema: what it removes, what it remembers for the
 * next sync, and what refuses it.
 */
final class TitleTagDeleteServiceTest extends TestCase
{
    private const string NOW = '2026-09-28 00:00:00';

    private SqliteConnection $db;
    private TagSyncFixture $fixture;
    private TitleTagDeleteService $service;
    private UiPresetRepository $presets;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, self::createStub(\App\Core\Logging\LoggerInterface::class));
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();

        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(15);
        $this->fixture = TagSyncFixture::create($main, $logger, $factory, new MediaWriteTransaction($main, $logger, $factory), $config);
        $this->service = $this->fixture->deleter();
        $this->presets = new UiPresetRepository($main, $logger, new ResultHandler($logger), $factory);

        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-main', 'Sonarr Main', 'sonarr')");
        foreach ([10, 11, 12] as $id) {
            $this->exec(sprintf(
                "INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                 VALUES (%d, 'Title %d', 'title %d', '/media/%d', 'series', '%s', '%s')",
                $id,
                $id,
                $id,
                $id,
                self::NOW,
                self::NOW,
            ));
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testADeleteTakesTheTagOffEveryTitleAndOutOfEveryRuleThatAddsIt(): void
    {
        $kids = $this->tag('Kids');
        $other = $this->tag('Other');
        $this->assign(10, $kids->id, 'manual', 'manual');
        $this->assign(11, $kids->id, 'manual', 'manual');
        $onlyKids = $this->rule('Only kids', [$kids->id]);
        $this->assign(12, $kids->id, 'rule', (string) $onlyKids);
        $both = $this->rule('Kids and other', [$kids->id, $other->id]);
        $this->assign(12, $other->id, 'rule', (string) $both);

        $impact = $this->service->impact($kids);
        self::assertTrue($impact->isSuccess(), $impact->getMessage());
        self::assertSame(3, $impact->getValue()->titleCount);
        self::assertSame(['Only kids'], $impact->getValue()->rulesDeleted);
        self::assertSame(['Kids and other'], $impact->getValue()->rulesKept);

        $deleted = $this->service->delete($kids->id);

        self::assertTrue($deleted->isSuccess(), $deleted->getMessage());
        self::assertSame(3, $deleted->getValue());
        self::assertSame('Kids deleted.', $deleted->getMessage());
        self::assertSame(['Other'], $this->column('SELECT label FROM tags'));
        self::assertSame(0, $this->scalarInt("SELECT COUNT(*) FROM media_title_tags WHERE tag_id = {$kids->id}"));
        self::assertSame(['Kids and other'], $this->column("SELECT name FROM tag_definitions WHERE kind = 'rule'"));
        self::assertSame([(string) $other->id], $this->column("SELECT tag_id FROM tag_definition_tags WHERE definition_id = {$both}"));
        self::assertSame(1, $this->scalarInt("SELECT COUNT(*) FROM media_title_tags WHERE tag_id = {$other->id}"));
    }

    /** The app tag stays in the app, and the next sync leaves it out rather than importing it again. */
    public function testALinkedTagIsUnlinkedAndTheNextSyncLeavesTheAppTagOut(): void
    {
        $this->catalog([5 => 'anime'], [10 => [5], 11 => [5]]);
        $saved = $this->fixture->settings->save(1, ['mode' => 'automatic']);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertTrue($this->fixture->engine->apply(1)->isSuccess());
        $tagId = $this->scalarInt('SELECT tag_id FROM tag_mappings');
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM media_title_tags'));

        $deleted = $this->service->delete($tagId);

        self::assertTrue($deleted->isSuccess(), $deleted->getMessage());
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tags'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_former_links'));
        self::assertSame(['1:5:unlinked'], $this->column("SELECT connection_id || ':' || remote_key || ':' || skip_kind FROM tag_remote_skips"));

        self::assertTrue($this->fixture->engine->apply(1)->isSuccess());
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tags'));
    }

    public function testAFilterStyleRuleConditionOrPolicyThatMatchesOnTheTagRefusesTheDelete(): void
    {
        $kids = $this->tag('Kids');
        $this->assign(10, $kids->id, 'manual', 'manual');
        $condition = ['source' => 'title', 'field' => 'title_tags', 'operator' => 'has_any', 'values' => [$kids->tagKey]];
        $this->preset('filter', 'Kids 4K', [$condition]);
        $this->preset('style', 'Kid rows', ['rules' => [['conditions' => [$condition], 'style' => 'accent']]]);
        $this->exec(sprintf(
            "INSERT INTO tag_definitions (kind, name, name_normalized, config_json, created_at, updated_at)
             VALUES ('rule', 'Family night', 'family night', '%s', '%s', '%s')",
            json_encode(['conditions' => [$condition], 'assignment_mode' => 'maintain'], JSON_THROW_ON_ERROR),
            self::NOW,
            self::NOW,
        ));
        $policy = $this->definition('policy', 'Protect kids');
        $this->exec("INSERT INTO tag_definition_tags (definition_id, tag_id) VALUES ({$policy}, {$kids->id})");

        $impact = $this->service->impact($kids);
        self::assertTrue($impact->isSuccess(), $impact->getMessage());
        self::assertSame([
            ['kind' => 'filter', 'name' => 'Kids 4K'],
            ['kind' => 'style', 'name' => 'Kid rows'],
            ['kind' => 'rule', 'name' => 'Family night'],
            ['kind' => 'policy', 'name' => 'Protect kids'],
        ], $impact->getValue()->blockers);

        $deleted = $this->service->delete($kids->id);

        self::assertTrue($deleted->isFailure());
        self::assertSame(
            'Kids is used by the saved filter Kids 4K, the style Kid rows, the rule Family night, and the safety policy Protect kids. Edit them or merge the tag into another.',
            $deleted->getMessage(),
        );
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM tags'));
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM media_title_tags'));
    }

    /** A condition on another tag, and the tag's own workspace, leave the delete free to run. */
    public function testAConditionOnAnotherTagDoesNotRefuseAndTheWorkspaceGoesWithTheTag(): void
    {
        $kids = $this->tag('Kids');
        $other = $this->tag('Other');
        $this->preset('filter', 'Other only', [['source' => 'title', 'field' => 'title_tags', 'operator' => 'has_any', 'values' => [$other->tagKey]]]);
        self::assertTrue($this->presets->saveTagWorkspace('Kids workspace', $kids->tagKey, null, [], 'flat')->isSuccess());
        self::assertTrue($this->presets->saveTagWorkspace('Other workspace', $other->tagKey, null, [], 'flat')->isSuccess());

        $impact = $this->service->impact($kids);
        self::assertTrue($impact->isSuccess(), $impact->getMessage());
        self::assertFalse($impact->getValue()->isBlocked());
        self::assertSame(1, $impact->getValue()->workspaceCount);

        $deleted = $this->service->delete($kids->id);

        self::assertTrue($deleted->isSuccess(), $deleted->getMessage());
        self::assertSame(['Other only', 'Other workspace'], $this->column('SELECT name FROM ui_presets ORDER BY name'));
    }

    /** A removal the app did not take keeps the tag and its link, so the delete can run again. */
    public function testARemoteClearThatDoesNotReachTheAppKeepsTheTag(): void
    {
        $this->catalog([5 => 'anime'], [10 => [5]]);
        $saved = $this->fixture->settings->save(1, ['mode' => 'automatic']);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertTrue($this->fixture->engine->apply(1)->isSuccess());
        $tagId = $this->scalarInt('SELECT tag_id FROM tag_mappings');
        $linkId = $this->scalarInt('SELECT id FROM tag_mappings');

        $pull = $this->service->delete($tagId, [$linkId]);
        self::assertTrue($pull->isFailure());
        self::assertSame('Only a link that pushes to the linked connection can clear its titles there.', $pull->getMessage());

        $this->exec("UPDATE tag_mappings SET direction = 'bidirectional'");
        $both = $this->service->delete($tagId, [$linkId]);

        self::assertTrue($both->isFailure());
        self::assertStringContainsString('did not reach the linked connection, so the tag was kept', $both->getMessage());
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM tags'));
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM tag_owed_pushes'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_remote_skips'));
    }

    /** Only the links the dialog names are cleared, so an id that is not the tag's own clears nothing. */
    public function testAnIdThatIsNotOneOfTheTagsLinksClearsNothing(): void
    {
        $this->catalog([5 => 'anime'], [10 => [5]]);
        $saved = $this->fixture->settings->save(1, ['mode' => 'automatic']);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertTrue($this->fixture->engine->apply(1)->isSuccess());
        $this->exec("UPDATE tag_mappings SET direction = 'bidirectional'");
        $tagId = $this->scalarInt('SELECT tag_id FROM tag_mappings');

        $deleted = $this->service->delete($tagId, [999]);

        self::assertTrue($deleted->isSuccess(), $deleted->getMessage());
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tags'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
    }

    /** A refused delete never reaches the app, even with its titles chosen for clearing. */
    public function testARefusedDeleteClearsNothingInTheApp(): void
    {
        $this->catalog([5 => 'anime'], [10 => [5]]);
        $saved = $this->fixture->settings->save(1, ['mode' => 'automatic']);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertTrue($this->fixture->engine->apply(1)->isSuccess());
        $this->exec("UPDATE tag_mappings SET direction = 'bidirectional'");
        $tagId = $this->scalarInt('SELECT tag_id FROM tag_mappings');
        $tagKey = $this->column("SELECT tag_key FROM tags WHERE id = {$tagId}")[0] ?? '';
        $this->preset('filter', 'Anime', [['source' => 'title', 'field' => 'title_tags', 'operator' => 'has_any', 'values' => [$tagKey]]]);

        $deleted = $this->service->delete($tagId, [$this->scalarInt('SELECT id FROM tag_mappings')]);

        self::assertTrue($deleted->isFailure());
        self::assertSame('anime is used by the saved filter Anime. Edit it or merge the tag into another.', $deleted->getMessage());
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
    }

    private function tag(string $label): TitleTag
    {
        $saved = $this->fixture->tags->save(null, $label);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        return $saved->getValue();
    }

    private function assign(int $titleId, int $tagId, string $sourceKind, string $sourceKey): void
    {
        $this->exec(sprintf(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
             VALUES (%d, %d, '%s', '%s', '%s')",
            $titleId,
            $tagId,
            $sourceKind,
            $sourceKey,
            self::NOW,
            self::NOW,
        ));
    }

    /** @param list<int> $tagIds */
    private function rule(string $name, array $tagIds): int
    {
        $id = $this->definition('rule', $name);
        foreach ($tagIds as $tagId) {
            $this->exec("INSERT INTO tag_definition_tags (definition_id, tag_id) VALUES ({$id}, {$tagId})");
        }

        return $id;
    }

    private function definition(string $kind, string $name): int
    {
        $this->exec(sprintf(
            "INSERT INTO tag_definitions (kind, name, name_normalized, config_json, created_at, updated_at)
             VALUES ('%s', '%s', '%s', '{\"conditions\":[],\"assignment_mode\":\"maintain\"}', '%s', '%s')",
            $kind,
            $name,
            strtolower($name),
            self::NOW,
            self::NOW,
        ));

        return $this->scalarInt('SELECT MAX(id) FROM tag_definitions');
    }

    /** @param array<int|string, mixed> $config */
    private function preset(string $kind, string $name, array $config): void
    {
        $this->exec(sprintf(
            "INSERT INTO ui_presets (kind, name, config_json) VALUES ('%s', '%s', '%s')",
            $kind,
            $name,
            json_encode($config, JSON_THROW_ON_ERROR),
        ));
    }

    /**
     * @param array<int, string> $tags
     * @param array<int, list<int>> $titles
     */
    private function catalog(array $tags, array $titles): void
    {
        foreach ($tags as $id => $name) {
            $count = count(array_filter($titles, static fn(array $ids): bool => in_array($id, $ids, true)));
            $this->exec(sprintf(
                "INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count)
                 VALUES (1, 'sonarr', '%d', '%s', %d)",
                $id,
                $name,
                $count,
            ));
        }
        foreach ($titles as $titleId => $ids) {
            $this->exec(sprintf(
                "INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at)
                 VALUES (%d, 1, 'sonarr', '%d', '%s', '%s', '%s')",
                $titleId,
                $titleId,
                json_encode($ids),
                self::NOW,
                self::NOW,
            ));
        }
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }

    private function scalarInt(string $sql): int
    {
        return (int) $this->db->querySingle($sql);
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
}
