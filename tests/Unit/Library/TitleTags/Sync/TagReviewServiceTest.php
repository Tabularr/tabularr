<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Sync\TagAppearancePicker;
use App\Library\TitleTags\Sync\TagNameResolver;
use App\Library\TitleTags\Sync\TagNameSmartCaseConverter;
use App\Library\TitleTags\Sync\TagReviewService;
use App\Library\TitleTags\Sync\TagSkipRepository;
use App\Library\TitleTags\Sync\TagSyncEngine;
use App\Library\TitleTags\Sync\TagSyncPlanner;
use App\Library\TitleTags\Sync\TagSyncRepository;
use App\Library\TitleTags\Sync\TagSyncResolution;
use App\Library\TitleTags\Sync\TagSyncSettingsRepository;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TagGroupService;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagService;
use App\MediaTable\Presets\UiPresetRepository;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\TitleTagSyncSchedules;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryTitleTagPinStore;
use Tests\Support\RemoteTagPushFixture;
use Tests\Support\TitleTagStackFactory;

/** The review actions use the planner's rows and keep each app instance separate. */
final class TagReviewServiceTest extends TestCase
{
    private const string NOW = '2026-09-27 00:00:00';

    private SqliteConnection $db;
    private TagReviewService $service;
    private TagSyncSettingsService $settings;
    private TagSyncEngine $engine;
    private TitleTagService $tags;
    private TagGroupService $groups;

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

        $transaction = new MediaWriteTransaction($main, $logger, $factory);
        $stack = new TitleTagStackFactory($main, $logger, $factory, $transaction);
        $owedPushes = $stack->sends;
        $tagRepository = new TitleTagRepository($main, $logger, $factory);
        $presets = new UiPresetRepository($main, $logger, new ResultHandler($logger), $factory);
        $this->tags = new TitleTagService(
            $tagRepository,
            new TitleTagAssignmentRepository($main, $logger, $factory, $stack->changes),
            $presets,
            new InMemoryTitleTagPinStore(),
            $transaction,
            $stack->sender,
            $stack->changes,
            $stack->sends,
            new ResultHandler($logger),
        );
        $syncRepository = new TagSyncRepository($main, $logger, $factory);
        $resolver = new TagNameResolver(new TagNameSmartCaseConverter());
        $integration = new TitleTagIntegrationService(
            $main,
            $logger,
            $factory,
            $transaction,
            $owedPushes,
            RemoteTagPushFixture::registry(),
        );
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(15);
        $this->settings = new TagSyncSettingsService(
            new TagSyncSettingsRepository($main, $logger, $factory),
            $config,
            new TitleTagSyncSchedules(new ScheduleRepository($main, $factory, $logger, resultHandler: new \App\Core\Utils\ResultHandler($logger), ), new TaskRegistry(), \Tests\Support\Clock\ZonedScheduleClock::in()),
            $integration,
        );
        $groupRepository = new TagGroupRepository($main, $logger, $factory);
        $groupService = new TagGroupService($groupRepository, $transaction);
        $this->groups = $groupService;
        $this->engine = new TagSyncEngine(
            $this->settings,
            $syncRepository,
            new TagSyncPlanner($resolver, new TagAppearancePicker()),
            $groupService,
            $groupRepository,
            $this->tags,
            $tagRepository,
            $presets,
            $integration,
            $transaction,
            new TagSkipRepository($main, $logger, $factory),
            $stack->reads,
        );
        $this->service = new TagReviewService(
            $this->settings,
            $this->engine,
            new TagSkipRepository($main, $logger, $factory),
            $integration,
            $tagRepository,
            $this->tags,
            $groupRepository,
            $transaction,
            $stack->remoteClear,
            $stack->reads,
            new ResultHandler($logger),
        );

        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'sonarr-main', 'Sonarr Main', 'sonarr'),
            (2, 'sonarr-anime', 'Sonarr Anime', 'sonarr')");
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

    public function testReviewImportsUseTheConnectionVisibilityDefault(): void
    {
        $this->catalog(1, [1 => 'operational'], [10 => [1]]);
        $this->saveSettings(1, ['mode' => 'review', 'show_in_media_panel' => '0']);
        self::assertFalse($this->service->review(1)->getValue()->items[0]['row']->showInMediaPanel);

        $imported = $this->service->import(self::selection(1, '1'));
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(0, $this->scalarInt('SELECT show_in_media_panel FROM tags'));
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM media_title_tags'));
    }

    public function testReviewListCarriesThePlannerResolutionAndImportsOnlyChosenRows(): void
    {
        $this->catalog(1, [1 => 'dont-dl-x265', 2 => 'kids'], [10 => [1, 2]]);
        $this->catalog(2, [1 => 'different'], [11 => [1]]);
        $this->saveSettings(1, ['mode' => 'review', 'clean_separators' => true, 'smart_case' => true]);
        $this->saveSettings(2, ['mode' => 'review']);

        $review = $this->service->review();
        self::assertTrue($review->isSuccess(), $review->getMessage());
        self::assertCount(3, $review->getValue()->items);
        $sonarrRow = array_values(array_filter(
            $review->getValue()->items,
            static fn(array $item): bool => $item['connection']->connectionId === 1 && $item['row']->remoteKey === '1',
        ))[0];
        self::assertSame('Dont DL x265', $sonarrRow['row']->tagLabel);
        self::assertSame(1, $sonarrRow['row']->titles);
        self::assertCount(1, array_filter($review->getValue()->items, static fn(array $item): bool => $item['connection']->connectionId === 2));

        $imported = $this->service->import(self::selection(1, '1'));
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(['imported' => 1, 'added' => 1, 'removed' => 0], array_diff_key($imported->getValue(), ['landings' => true]));
        self::assertSame(['Dont DL x265'], $this->column('SELECT label FROM tags'));
        self::assertSame(['1'], $this->column('SELECT remote_key FROM tag_mappings'));
        self::assertCount(1, $this->service->review(1)->getValue()->items);
        self::assertCount(1, $this->service->review(2)->getValue()->items);
        self::assertSame([], $this->engine->preview(1)->getValue()->rowsOf(\App\Library\TitleTags\Sync\TagSyncRowKind::Import));
    }

    public function testLinkToUsesTheChosenTagAndSkipRemainsConnectionScoped(): void
    {
        $this->catalog(1, [5 => 'anime', 6 => 'kids'], [10 => [5, 6]]);
        $this->catalog(2, [5 => 'different'], [11 => [5]]);
        $this->saveSettings(1, ['mode' => 'review']);
        $this->saveSettings(2, ['mode' => 'review']);
        $tag = $this->tags->save(null, 'Favorite');
        self::assertTrue($tag->isSuccess());

        $linked = $this->service->import(self::selection(1, '5'), $tag->getValue()->id);
        self::assertTrue($linked->isSuccess(), $linked->getMessage());
        self::assertSame($tag->getValue()->id, $this->scalarInt('SELECT tag_id FROM tag_mappings'));
        self::assertSame(['Favorite'], $this->column('SELECT label FROM tags'));
        $skipped = $this->service->skip(self::selection(1, '6'));
        self::assertTrue($skipped->isSuccess(), $skipped->getMessage());
        self::assertSame(['skipped'], $this->column('SELECT skip_kind FROM tag_remote_skips'));
        self::assertCount(0, $this->service->review(1)->getValue()->items);
        self::assertCount(1, $this->service->review(2)->getValue()->items);
        self::assertSame('different', $this->service->review(2)->getValue()->items[0]['row']->remoteName);
    }

    public function testReviewedImportUsesTheSmartCasePreviewLabel(): void
    {
        $this->catalog(1, [1 => 'iphone_amzn_hulu_dts_hmax_iqiyi_max_pcok'], [10 => [1]]);
        $this->saveSettings(1, ['mode' => 'review', 'clean_separators' => true, 'smart_case' => true, 'keep_short_upper' => false]);
        $review = $this->service->review(1);
        self::assertTrue($review->isSuccess(), $review->getMessage());
        self::assertSame('iPhone AMZN HULU DTS HMAX IQIYI MAX PCOK', $review->getValue()->items[0]['row']->tagLabel);

        $imported = $this->service->import(self::selection(1, '1'));
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(['iPhone AMZN HULU DTS HMAX IQIYI MAX PCOK'], $this->column('SELECT label FROM tags'));
    }

    public function testBulkImportReplansAfterTheFirstOfTwoSonarrConnections(): void
    {
        $this->catalog(1, [5 => 'anime'], [10 => [5]]);
        $this->catalog(2, [5 => 'anime'], [11 => [5]]);
        $this->saveSettings(1, ['mode' => 'review']);
        $this->saveSettings(2, ['mode' => 'review']);

        $imported = $this->service->import([
            ['connection_id' => 1, 'remote_key' => '5'],
            ['connection_id' => 2, 'remote_key' => '5'],
        ]);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(['imported' => 2, 'added' => 2, 'removed' => 0], array_diff_key($imported->getValue(), ['landings' => true]));
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM tags'));
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame(1, $this->scalarInt('SELECT COUNT(DISTINCT tag_id) FROM tag_mappings'));
        self::assertCount(0, $this->service->review()->getValue()->items);
    }

    public function testImportWritesThePreviewedLabelAppearanceAndGroup(): void
    {
        $this->catalog(1, [5 => '-rawr'], [10 => [5]]);
        $this->saveSettings(1, [
            'mode' => 'review',
            'clean_separators' => true,
            'smart_case' => true,
            'random_colors' => true,
            'random_icons' => true,
        ]);
        self::assertTrue($this->groups->save(null, 'Release groups', 'style-teal', [
            ['field' => 'name', 'operator' => 'starts_with', 'value' => '-'],
        ])->isSuccess());
        $row = $this->service->review(1)->getValue()->items[0]['row'];

        $imported = $this->service->import(self::selection(1, '5'));

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        $query = $this->db->query('SELECT label, color, icon, group_id FROM tags');
        self::assertNotFalse($query);
        $tag = $query->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($tag);
        self::assertSame($row->tagLabel, $tag['label']);
        self::assertSame($row->color, $tag['color']);
        self::assertSame($row->icon, $tag['icon']);
        self::assertSame($row->groupId, $tag['group_id']);
        $query->finalize();
    }

    public function testUnlinkIsRememberedAndRestoreLinksInTheSameRequest(): void
    {
        $this->catalog(1, [5 => 'anime'], [10 => [5]]);
        $this->saveSettings(1, ['mode' => 'automatic']);
        $applied = $this->engine->apply(1);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM media_title_tags'));

        $unlinked = $this->service->unlink(1, '5');
        self::assertTrue($unlinked->isSuccess(), $unlinked->getMessage());
        self::assertSame('Connection tag unlinked.', $unlinked->getMessage());
        self::assertSame(1, $unlinked->getValue());
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM media_title_tags'), 'Decision 4: unlinking leaves the title its tag.');
        self::assertSame(['unlinked'], $this->column('SELECT skip_kind FROM tag_remote_skips'));
        self::assertSame(0, $this->engine->apply(1)->getValue()->plan->counts()['created']);

        $restored = $this->service->restore(1, '5');
        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(['imported' => 1, 'added' => 0, 'removed' => 0], array_diff_key($restored->getValue(), ['landings' => true]), 'The title kept its tag, so the restore adds it to no title.');
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM media_title_tags'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_remote_skips'));
    }

    public function testRestoreLandsOnTheFormerTagAfterItWasRenamed(): void
    {
        $this->catalog(1, [5 => 'anime'], [10 => [5]]);
        $this->saveSettings(1, ['mode' => 'automatic']);
        self::assertTrue($this->engine->apply(1)->isSuccess());
        $formerTagId = $this->scalarInt('SELECT tag_id FROM tag_mappings');
        self::assertTrue($this->service->unlink(1, '5')->isSuccess());
        self::assertTrue($this->tags->save($formerTagId, 'Favorites')->isSuccess());

        $restored = $this->service->restore(1, '5');

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(['Favorites'], $this->column('SELECT label FROM tags ORDER BY id'));
        self::assertSame($formerTagId, $this->scalarInt('SELECT tag_id FROM tag_mappings'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_remote_skips'));
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM media_title_tags'));
        // The page names the earlier tag and the connection whose link held it.
        $landing = $restored->getValue()['landings'][0];
        self::assertSame(TagSyncResolution::FormerLink, $landing->resolution);
        self::assertSame('Sonarr Main', $landing->linkedConnectionName);
        self::assertSame('Favorites', $landing->tagLabel);
        self::assertSame($formerTagId, $landing->tagId);
        self::assertSame('anime', $landing->remoteName);
    }

    public function testEachImportedRowNamesTheTagItLandedOn(): void
    {
        $this->catalog(1, [5 => 'anime', 6 => 'kids'], [10 => [5, 6]]);
        $this->saveSettings(1, ['mode' => 'review']);
        $favorite = $this->tags->save(null, 'Favorite');
        self::assertTrue($favorite->isSuccess());

        $created = $this->service->import(self::selection(1, '5'));
        $chosen = $this->service->import(self::selection(1, '6'), $favorite->getValue()->id);

        self::assertTrue($created->isSuccess(), $created->getMessage());
        self::assertTrue($chosen->isSuccess(), $chosen->getMessage());
        $landing = $created->getValue()['landings'][0];
        self::assertSame(TagSyncResolution::Created, $landing->resolution);
        self::assertSame(['Sonarr Main', 'anime', 'anime'], [$landing->connectionName, $landing->remoteName, $landing->tagLabel]);
        $landing = $chosen->getValue()['landings'][0];
        self::assertNull($landing->resolution);
        self::assertSame(['kids', 'Favorite', $favorite->getValue()->id], [$landing->remoteName, $landing->tagLabel, $landing->tagId]);
    }

    public function testAReviewConnectionWhosePlanFailsIsListedAndTheOthersStillLoad(): void
    {
        $this->exec("UPDATE connections SET name = 'A Failed' WHERE id = 1");
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'plex-main', 'Plex Main', 'plex')");
        $this->catalog(1, [5 => 'anime'], [10 => [5]]);
        $this->saveSettings(1, ['mode' => 'review']);
        $this->saveSettings(3, ['mode' => 'review']);
        // Only a Plex plan reads the label catalog, so this fails Plex Main alone.
        $this->exec('DROP TABLE mediaserver_labels');

        $review = $this->service->review();

        self::assertTrue($review->isSuccess(), $review->getMessage());
        self::assertSame(['anime'], array_map(static fn(array $item): string => $item['row']->remoteName, $review->getValue()->items));
        self::assertCount(1, $review->getValue()->failures);
        self::assertSame('Plex Main', $review->getValue()->failures[0]['connection']->name);
        self::assertNotSame('', $review->getValue()->failures[0]['message']);
    }

    /** Found in a lab run, where this made a second tag, Waiting For Subs (Sonarr A). */
    public function testRestoreLandsOnTheTagCleanupNamed(): void
    {
        $this->catalog(1, [3 => 'waiting_for_subs'], [10 => [3]]);
        $this->saveSettings(1, ['mode' => 'automatic', 'clean_separators' => true, 'smart_case' => true]);
        self::assertTrue($this->engine->apply(1)->isSuccess());
        self::assertTrue($this->service->unlink(1, '3')->isSuccess());
        self::assertSame(['Waiting For Subs'], $this->column('SELECT label FROM tags'));

        $restored = $this->service->restore(1, '3');

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(['Waiting For Subs'], $this->column('SELECT label FROM tags'));
        self::assertSame(['1:3'], $this->column("SELECT tag_id || ':' || remote_key FROM tag_mappings"));
    }

    public function testRestoreRefusesAFormerTagTheUserArchived(): void
    {
        $this->catalog(1, [3 => 'waiting_for_subs'], [10 => [3]]);
        $this->saveSettings(1, ['mode' => 'automatic', 'clean_separators' => true]);
        self::assertTrue($this->engine->apply(1)->isSuccess());
        $tagId = $this->scalarInt('SELECT tag_id FROM tag_mappings');
        self::assertTrue($this->service->unlink(1, '3')->isSuccess());
        self::assertTrue($this->tags->setArchived($tagId, true)->isSuccess());

        self::assertTrue($this->service->restore(1, '3')->isFailure());
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame(['unlinked'], $this->column('SELECT skip_kind FROM tag_remote_skips'));
    }

    public function testRemoteClearRefusesPullAndKeepsBothWaysLinkWhenDeliveryFails(): void
    {
        $this->catalog(1, [5 => 'anime'], [10 => [5]]);
        $this->saveSettings(1, ['mode' => 'automatic']);
        self::assertTrue($this->engine->apply(1)->isSuccess());

        $pull = $this->service->unlink(1, '5', true);
        self::assertTrue($pull->isFailure());
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL'));

        $this->exec("UPDATE tag_mappings SET direction = 'bidirectional'");
        $both = $this->service->unlink(1, '5', true);
        self::assertTrue($both->isFailure());
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_remote_skips'));
    }

    public function testRestoreImportsAFilteredTagWithoutChangingSettings(): void
    {
        $this->catalog(1, [5 => '-mark'], [10 => [5]]);
        $this->saveSettings(1, [
            'mode' => 'automatic',
            'scope' => 'except',
            'filters' => [['field' => 'name', 'operator' => 'starts_with', 'value' => '-']],
        ]);
        self::assertSame(1, $this->engine->preview(1)->getValue()->counts()['skipped']);

        $restored = $this->service->restore(1, '5');
        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(['-mark'], $this->column('SELECT label FROM tags'));
        self::assertSame('except', $this->settings->settingsFor(1)->getValue()->scope->value);
    }

    public function testAUserArchivedTagCannotBeImportedThroughRestore(): void
    {
        $this->catalog(1, [5 => 'Kids'], [10 => [5]]);
        $tag = $this->tags->save(null, 'Kids');
        self::assertTrue($tag->isSuccess());
        self::assertTrue($this->tags->setArchived($tag->getValue()->id, true)->isSuccess());
        $this->saveSettings(1, ['mode' => 'review']);

        $restored = $this->service->restore(1, '5');

        self::assertTrue($restored->isFailure());
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame(1, $this->scalarInt('SELECT is_archived FROM tags'));
    }

    public function testInvalidSelectionRollsBackAndDoesNotLeaveAReviewSkip(): void
    {
        $this->catalog(1, [1 => 'one', 2 => 'two'], [10 => [1, 2]]);
        $this->saveSettings(1, ['mode' => 'review']);
        $result = $this->service->skip([['connection_id' => 1, 'remote_key' => '1'], ['connection_id' => 1, 'remote_key' => 'gone']]);

        self::assertTrue($result->isFailure());
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_remote_skips'));
    }


    /** Review choices persist imported ownership and skips while unselected rows remain available. */
    public function testAcceptRejectAndDeferHaveDistinctPersistentEffects(): void
    {
        $this->catalog(1, [1 => 'accept', 2 => 'reject', 3 => 'defer'], [10 => [1, 2, 3]]);
        $this->saveSettings(1, ['mode' => 'review', 'direction' => 'both']);

        $accepted = $this->service->import(self::selection(1, '1'));
        $rejected = $this->service->skip(self::selection(1, '2'));

        $ownership = $this->column(
            "SELECT t.label || '|' || m.remote_key || '|' || m.direction || '|' || a.media_title_id || '|' ||
                a.source_kind || '|' || a.source_key FROM tags t JOIN tag_mappings m ON m.tag_id = t.id
                JOIN media_title_tags a ON a.tag_id = t.id",
        );
        $skips = $this->column("SELECT connection_id || '|' || remote_key || '|' || skip_kind FROM tag_remote_skips");
        $before = $this->scalarInt('SELECT total_changes()');
        $review = $this->service->review(1);
        self::assertSame(
            [true, 1, 1, 0, true, 1, ['accept|1|bidirectional|10|connection|1'], ['1|2|skipped'], true, ['3'], 0],
            [$accepted->isSuccess(), $accepted->getValue()['imported'], $accepted->getValue()['added'],
                $accepted->getValue()['removed'], $rejected->isSuccess(), $rejected->getValue(), $ownership, $skips, $review->isSuccess(),
                array_map(static fn(array $item): string => $item['row']->remoteKey, $review->getValue()->items),
                $this->scalarInt('SELECT total_changes()') - $before],
        );
    }

    /** A failed second skip rolls back the first skip and leaves both rows available for review. */
    public function testASecondSkipWriteFailureRollsBackTheFirst(): void
    {
        $this->catalog(1, [1 => 'one', 2 => 'two'], [10 => [1, 2]]);
        $this->saveSettings(1, ['mode' => 'review']);
        $this->exec("CREATE TRIGGER fail_second_skip BEFORE INSERT ON tag_remote_skips
            WHEN NEW.remote_key = '2' BEGIN SELECT RAISE(ABORT, 'second skip refused'); END");

        $result = $this->service->skip([...self::selection(1, '1'), ...self::selection(1, '2')]);

        self::assertSame([true, ResultSubtype::DatabaseFailure, [], ['1', '2']], [$result->isFailure(), $result->getSubtype(),
            $this->column('SELECT remote_key FROM tag_remote_skips'),
            array_map(static fn(array $item): string => $item['row']->remoteKey, $this->service->review(1)->getValue()->items)]);
    }

    /** An inbound failure preserves the committed review link and creates no pulled assignment. */
    public function testAnInboundFailureKeepsTheImportedTagAndLink(): void
    {
        $this->catalog(1, [1 => 'accept'], [10 => [1]]);
        $this->saveSettings(1, ['mode' => 'review']);
        $this->exec("CREATE TRIGGER fail_assignment BEFORE INSERT ON media_title_tags
            BEGIN SELECT RAISE(ABORT, 'assignment refused'); END");

        $result = $this->service->import(self::selection(1, '1'));

        self::assertSame([true, ResultSubtype::DatabaseFailure, ['accept|1|inbound'], 0], [$result->isFailure(), $result->getSubtype(), $this->column(
            "SELECT t.label || '|' || m.remote_key || '|' || m.direction FROM tags t
             JOIN tag_mappings m ON m.tag_id = t.id",
        ), $this->scalarInt('SELECT COUNT(*) FROM media_title_tags')]);
    }

    /** Review selections trim keys and reject an empty key or an invalid connection. */
    public function testSelectionValidationLeavesNoPersistentRows(): void
    {
        $this->catalog(1, [5 => 'kids'], [10 => [5]]);
        $this->saveSettings(1, ['mode' => 'review']);
        foreach ([self::selection(0, '5'), self::selection(1, '  ')] as $selection) {
            $refused = $this->service->skip($selection);
            self::assertTrue($refused->isFailure());
            self::assertSame(ResultSubtype::InvalidArgumentFailure, $refused->getSubtype());
            self::assertSame('Choose a connection tag.', $refused->getMessage());
            self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_remote_skips'));
        }
        $imported = $this->service->import(self::selection(1, ' 5 '));
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(['5'], $this->column('SELECT remote_key FROM tag_mappings'));
    }

    /** A chosen missing or archived tag cannot receive a review link. */
    public function testChosenTagMustExistAndRemainActive(): void
    {
        $this->catalog(1, [5 => 'kids'], [10 => [5]]);
        $this->saveSettings(1, ['mode' => 'review']);
        $tag = $this->tags->save(null, 'Archived');
        self::assertTrue($tag->isSuccess(), $tag->getMessage());
        self::assertTrue($this->tags->setArchived($tag->getValue()->id, true)->isSuccess());
        foreach ([999, $tag->getValue()->id] as $id) {
            $refused = $this->service->import(self::selection(1, '5'), $id);
            self::assertTrue($refused->isFailure());
            self::assertSame(ResultSubtype::InvalidArgumentFailure, $refused->getSubtype());
            self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        }
    }

    /** Import requires Review even when an Automatic plan would import the same tag. */
    public function testReviewImportRefusesAutomaticAndOffConnections(): void
    {
        $this->catalog(1, [5 => 'kids'], [10 => [5]]);
        foreach (['automatic', 'off'] as $mode) {
            $this->saveSettings(1, ['mode' => $mode]);
            $refused = $this->service->import(self::selection(1, '5'));
            self::assertTrue($refused->isFailure());
            self::assertSame(ResultSubtype::InvalidArgumentFailure, $refused->getSubtype());
            self::assertSame(NameMark::fromStars('The connection is not on *Review*.'), $refused->getMessage());
            self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        }
    }

    /** Restore imports from Off using temporary Automatic settings. */
    public function testRestoreOverridesOffWithoutSavingItsTemporaryMode(): void
    {
        $this->catalog(1, [5 => 'kids'], [10 => [5]]);
        $this->saveSettings(1, ['mode' => 'off']);
        $this->exec("INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at) VALUES (1, '5', 'skipped', '" . self::NOW . "')");

        $restored = $this->service->restore(1, '5');

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(1, $restored->getValue()['imported']);
        self::assertSame(['kids'], $this->column('SELECT label FROM tags'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_remote_skips'));
        $settings = $this->settings->settingsFor(1);
        self::assertTrue($settings->isSuccess(), $settings->getMessage());
        self::assertSame('off', $settings->getValue()->mode->value);
    }

    /** Unlink trims the remote key and refuses a missing link. */
    public function testUnlinkTrimsKeysAndRefusesAnUnlinkedTag(): void
    {
        $this->catalog(1, [5 => 'kids'], [10 => [5]]);
        $this->saveSettings(1, ['mode' => 'review']);
        self::assertTrue($this->service->import(self::selection(1, '5'))->isSuccess());
        $unlinked = $this->service->unlink(1, ' 5 ');
        self::assertTrue($unlinked->isSuccess(), $unlinked->getMessage());
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        $again = $this->service->unlink(1, '5');
        self::assertTrue($again->isFailure());
        self::assertSame(ResultSubtype::InvalidArgumentFailure, $again->getSubtype());
    }

    /** Clearing an empty Both Ways link succeeds without queued removals. */
    public function testClearRemoteUnlinksWhenThereAreNoAssignmentsToRemove(): void
    {
        $this->catalog(1, [5 => 'kids'], []);
        $this->saveSettings(1, ['mode' => 'review', 'direction' => 'both']);
        self::assertTrue($this->service->import(self::selection(1, '5'))->isSuccess());

        $unlinked = $this->service->unlink(1, '5', true);

        self::assertTrue($unlinked->isSuccess(), $unlinked->getMessage());
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame(['unlinked'], $this->column('SELECT skip_kind FROM tag_remote_skips'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
    }

    /** A restored remote-deleted tag becomes active before it receives the new link. */
    public function testRestoreReactivatesATagArchivedByItsConnection(): void
    {
        $this->catalog(1, [5 => 'kids'], [10 => [5]]);
        $tag = $this->tags->save(null, 'Kids');
        self::assertTrue($tag->isSuccess(), $tag->getMessage());
        $id = $tag->getValue()->id;
        $this->exec("UPDATE tags SET is_archived = 1, archive_kind = 'remote_deleted', archive_connection_id = 1 WHERE id = " . $id);
        $this->saveSettings(1, ['mode' => 'review']);

        $restored = $this->service->restore(1, '5');

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(0, $this->scalarInt('SELECT is_archived FROM tags WHERE id = ' . $id));
        self::assertSame($id, $this->scalarInt('SELECT tag_id FROM tag_mappings'));
        self::assertTrue($restored->getValue()['landings'][0]->restoredTag);
    }

    /** A failed group assignment rolls back the review tag and its link. */
    public function testFailedGroupAssignmentRollsBackTheImport(): void
    {
        $this->catalog(1, [5 => 'kids'], [10 => [5]]);
        $this->saveSettings(1, ['mode' => 'review']);
        self::assertTrue($this->groups->save(null, 'Shows', 'style-teal', [
            ['field' => 'name', 'operator' => 'is', 'value' => 'kids'],
        ])->isSuccess());
        $this->exec("CREATE TRIGGER refuse_group BEFORE UPDATE OF group_id ON tags
            WHEN NEW.group_id IS NOT NULL BEGIN SELECT RAISE(ABORT, 'group refused'); END");

        $refused = $this->service->import(self::selection(1, '5'));

        self::assertTrue($refused->isFailure());
        self::assertSame(ResultSubtype::DatabaseFailure, $refused->getSubtype());
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tags'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
    }

    /** An Off connection before a Review connection does not stop the review list. */
    public function testOffConnectionDoesNotHideLaterReviewRows(): void
    {
        $this->catalog(2, [5 => 'kids'], [11 => [5]]);
        $this->saveSettings(2, ['mode' => 'review']);
        $this->exec("UPDATE connections SET name = 'A Off' WHERE id = 1");
        $review = $this->service->review();
        self::assertTrue($review->isSuccess(), $review->getMessage());
        self::assertCount(1, $review->getValue()->items);
        self::assertSame(2, $review->getValue()->items[0]['connection']->connectionId);
    }

    /** Plex review selections compare Unicode keys without case and import each key once. */
    public function testUnicodePlexSelectionsDeduplicateAndRestore(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'plex', 'Plex', 'plex')");
        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name, title_count)
            VALUES (3, 'plex', '10', 'ÉTÉ', 0), (3, 'plex', '11', 'ÉCOLE', 0)");
        $this->saveSettings(3, ['mode' => 'review']);

        $skipped = $this->service->skip([...self::selection(3, '  été  '), ...self::selection(3, 'Été')]);
        self::assertTrue($skipped->isSuccess(), $skipped->getMessage());
        self::assertSame(1, $skipped->getValue());
        $imported = $this->service->import(self::selection(3, 'École'));
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(1, $imported->getValue()['imported']);
        $restored = $this->service->restore(3, 'ÉTÉ');
        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(1, $restored->getValue()['imported']);
        self::assertSame(['ÉCOLE', 'ÉTÉ'], $this->column('SELECT remote_key FROM tag_mappings ORDER BY id'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_remote_skips'));
    }

    /** A refused archive restore rolls back a review import. */
    public function testFailedArchiveRestoreLeavesNoReviewLink(): void
    {
        $this->catalog(1, [5 => 'kids'], []);
        $tag = $this->tags->save(null, 'Kids');
        self::assertTrue($tag->isSuccess(), $tag->getMessage());
        $id = $tag->getValue()->id;
        $this->exec("UPDATE tags SET is_archived = 1, archive_kind = 'remote_deleted', archive_connection_id = 1 WHERE id = " . $id);
        $this->saveSettings(1, ['mode' => 'review']);
        $this->exec("CREATE TRIGGER refuse_restore BEFORE UPDATE OF is_archived ON tags
            WHEN OLD.is_archived = 1 AND NEW.is_archived = 0 BEGIN SELECT RAISE(ABORT, 'restore refused'); END");

        $refused = $this->service->restore(1, '5');

        self::assertTrue($refused->isFailure());
        self::assertSame(ResultSubtype::DatabaseFailure, $refused->getSubtype());
        self::assertSame(1, $this->scalarInt('SELECT is_archived FROM tags WHERE id = ' . $id));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
    }

    /** @return list<array{connection_id: int, remote_key: string}> */
    private static function selection(int $connectionId, string $key): array
    {
        return [['connection_id' => $connectionId, 'remote_key' => $key]];
    }

    /** @param array<string, mixed> $input */
    private function saveSettings(int $connectionId, array $input): void
    {
        $saved = $this->settings->save($connectionId, $input);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
    }

    /**
     * @param array<int, string> $tags
     * @param array<int, list<int>> $titles
     */
    private function catalog(int $connectionId, array $tags, array $titles): void
    {
        foreach ($tags as $id => $name) {
            $count = count(array_filter($titles, static fn(array $ids): bool => in_array($id, $ids, true)));
            $this->exec(sprintf(
                "INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count)
                 VALUES (%d, 'sonarr', '%d', '%s', %d)",
                $connectionId,
                $id,
                $name,
                $count,
            ));
        }
        foreach ($titles as $titleId => $ids) {
            $this->exec(sprintf(
                "INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at)
                 VALUES (%d, %d, 'sonarr', '%d', '%s', '%s', '%s')",
                $titleId,
                $connectionId,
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
