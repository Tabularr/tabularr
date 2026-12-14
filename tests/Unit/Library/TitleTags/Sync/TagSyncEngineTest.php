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
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Remote\TitleTagPushEnqueuer;
use App\Library\TitleTags\Sync\TagAppearancePicker;
use App\Library\TitleTags\Sync\TagNameResolver;
use App\Library\TitleTags\Sync\TagNameSmartCaseConverter;
use App\Library\TitleTags\Sync\TagRemoteDeleteOutcome;
use App\Library\TitleTags\Sync\TagSkipRepository;
use App\Library\TitleTags\Sync\TagSyncApplied;
use App\Library\TitleTags\Sync\TagSyncChoices;
use App\Library\TitleTags\Sync\TagSyncEngine;
use App\Library\TitleTags\Sync\TagSyncPlan;
use App\Library\TitleTags\Sync\TagSyncPlanner;
use App\Library\TitleTags\Sync\TagSyncPlanRow;
use App\Library\TitleTags\Sync\TagSyncRepository;
use App\Library\TitleTags\Sync\TagSyncResolution;
use App\Library\TitleTags\Sync\TagSyncRowKind;
use App\Library\TitleTags\Sync\TagSyncSettingsRepository;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Library\TitleTags\Sync\TagSyncSkipReason;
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

/**
 * The sync engine on the production schema: the preview and the apply agree row by row, and
 * what the apply writes is what its rows say.
 *
 * Sonarr Main and Sonarr Anime both use tag ids 1 and 2 for different tags, so a plan that
 * reads the wrong instance fails here.
 */
final class TagSyncEngineTest extends TestCase
{
    private const int SONARR = 1;
    private const int ANIME = 2;
    private const int RADARR = 3;
    private const int PLEX = 4;
    private const string NOW = '2026-09-27 00:00:00';

    private SqliteConnection $db;
    private TagSyncEngine $engine;
    private TagSyncSettingsService $settings;
    private TitleTagService $tags;
    private TagGroupService $groups;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, self::createStub(\App\Core\Logging\LoggerInterface::class));
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();

        $transaction = new MediaWriteTransaction($mainDatabase, $logger, $factory);
        $owedPushes = new TitleTagOwedPushRepository($mainDatabase, $logger, $factory);
        $tagRepository = new TitleTagRepository($mainDatabase, $logger, $factory);
        $presets = new UiPresetRepository($mainDatabase, $logger, new ResultHandler($logger), $factory);
        $this->tags = new TitleTagService(
            $tagRepository,
            new TitleTagAssignmentRepository($mainDatabase, $logger, $factory),
            $presets,
            new InMemoryTitleTagPinStore(),
            $transaction,
            new TitleTagPushEnqueuer($mainDatabase, $logger, $factory, $owedPushes),
            RemoteTagPushFixture::drainer($mainDatabase, $logger, $factory, $transaction),
            new ResultHandler($logger),
        );
        $syncRepository = new TagSyncRepository($mainDatabase, $logger, $factory);
        $resolver = new TagNameResolver(new TagNameSmartCaseConverter());
        $integration = new TitleTagIntegrationService(
            $mainDatabase,
            $logger,
            $factory,
            $transaction,
            $owedPushes,
            RemoteTagPushFixture::registry(),
        );
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(15);
        $this->settings = new TagSyncSettingsService(
            new TagSyncSettingsRepository($mainDatabase, $logger, $factory),
            $config,
            new TitleTagSyncSchedules(new ScheduleRepository($mainDatabase, $factory, $logger, resultHandler: new \App\Core\Utils\ResultHandler($logger), ), new TaskRegistry(), \Tests\Support\Clock\ZonedScheduleClock::in()),
            $integration,
        );
        $groupRepository = new TagGroupRepository($mainDatabase, $logger, $factory);
        $this->groups = new TagGroupService($groupRepository, $transaction);
        $this->engine = new TagSyncEngine(
            $this->settings,
            $syncRepository,
            new TagSyncPlanner($resolver, new TagAppearancePicker()),
            $this->groups,
            $groupRepository,
            $this->tags,
            $tagRepository,
            $presets,
            $integration,
            $transaction,
            new TagSkipRepository($mainDatabase, $logger, $factory),
        );

        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'sonarr-main', 'Sonarr Main', 'sonarr'),
            (2, 'sonarr-anime', 'Sonarr Anime', 'sonarr'),
            (3, 'radarr-main', 'Radarr Main', 'radarr'),
            (4, 'plex-main', 'Plex Main', 'plex')");
        foreach (range(10, 19) as $id) {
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

    public function testImportVisibilityAppliesOnlyToNewTagsAndKeepsAssignments(): void
    {
        $existing = $this->tags->save(null, 'existing')->getValue();
        $this->catalog(self::SONARR, [1 => 'existing', 2 => 'operational'], [10 => [1, 2]]);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic', 'show_in_media_panel' => '0']);
        self::assertFalse($this->settings->settingsFor(self::SONARR)->getValue()->withIntervalMinutes(60)->showInMediaPanel);

        $preview = $this->preview(self::SONARR);
        self::assertFalse($preview->rows[1]->showInMediaPanel);
        $this->apply(self::SONARR);
        self::assertSame(1, $this->scalarInt("SELECT show_in_media_panel FROM tags WHERE label = 'existing'"));
        self::assertSame(0, $this->scalarInt("SELECT show_in_media_panel FROM tags WHERE label = 'operational'"));
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM media_title_tags'));

        self::assertTrue($this->tags->setPanelVisibilityMany([$existing->id], false)->isSuccess());
        $this->saveSettings(self::SONARR, ['show_in_media_panel' => '1']);
        $this->apply(self::SONARR);
        self::assertSame(0, $this->scalarInt('SELECT SUM(show_in_media_panel) FROM tags'));
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM media_title_tags'));
        self::assertTrue($this->settings->settingsFor(self::SONARR)->getValue()->withIntervalMinutes(60)->showInMediaPanel);
    }

    public function testThePreviewAndTheApplyAgreeRowByRowOnSonarrAndRadarr(): void
    {
        $this->catalog(self::SONARR, [1 => 'dont-dl-x265', 2 => 'waiting_for_subs', 3 => '-rawr', 4 => 'nf'], [10 => [1, 2], 11 => [1, 3], 12 => [4]]);
        $this->catalog(self::RADARR, [7 => 'dont-dl-x265', 8 => 'waiting-for-subs', 9 => 'upgradinatorr_upgrade', 10 => '-mark'], [13 => [7, 8], 14 => [9, 10]]);
        self::assertTrue($this->groups->save(null, 'Release groups', 'style-teal', [['field' => 'name', 'operator' => 'starts_with', 'value' => '-']])->isSuccess());
        $options = ['mode' => 'automatic', 'clean_separators' => true, 'smart_case' => true, 'random_colors' => true, 'random_icons' => true];
        $this->saveSettings(self::SONARR, $options);
        $this->saveSettings(self::RADARR, $options + ['scope' => 'except', 'filters' => [['field' => 'name', 'operator' => 'is', 'value' => '-mark']]]);

        foreach ([self::SONARR, self::RADARR] as $connectionId) {
            $preview = $this->preview($connectionId);
            $applied = $this->apply($connectionId);

            self::assertSame($preview->toArray(), $applied->plan->toArray());
            $this->assertWrittenAsPlanned($applied->plan);
        }

        self::assertSame(
            ['-mark' => 'filter', '-rawr' => 'Rawr', 'dont-dl-x265' => 'Dont DL x265', 'nf' => 'NF',
                'upgradinatorr_upgrade' => 'Upgradinatorr Upgrade', 'waiting-for-subs' => 'Waiting For Subs (Radarr Main)',
                'waiting_for_subs' => 'Waiting For Subs'],
            $this->outcomeByName(),
        );
        self::assertSame('Release groups', $this->scalarText("SELECT g.name FROM tags t JOIN tag_groups g ON g.id = t.group_id WHERE t.label = 'Rawr'"));
        self::assertSame(0, $this->scalarInt("SELECT COUNT(*) FROM tags WHERE group_id IS NOT NULL AND label <> 'Rawr'"));
    }

    public function testSmartCaseImportUsesCanonicalNamesAndKeepsExistingLabels(): void
    {
        $this->catalog(self::SONARR, [1 => 'iphone_youtube', 2 => 'amzn-hulu-dts-hmax-iqiyi-max-pcok', 3 => 'mcdonald’s-dvd', 4 => 'ipad'], [10 => [1, 2, 3, 4]]);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic', 'clean_separators' => true, 'smart_case' => true, 'keep_short_upper' => false]);

        $preview = $this->preview(self::SONARR);
        $applied = $this->apply(self::SONARR);
        self::assertSame($preview->toArray(), $applied->plan->toArray());
        $this->assertWrittenAsPlanned($applied->plan);
        self::assertSame(
            ['AMZN HULU DTS HMAX IQIYI MAX PCOK', 'McDonald’s DVD', 'iPad', 'iPhone YouTube'],
            $this->column('SELECT label FROM tags ORDER BY label'),
        );

        $tagId = $this->tagId('iPad');
        self::assertTrue($this->tags->save($tagId, 'My tablet label')->isSuccess());
        $this->saveSettings(self::SONARR, ['smart_case' => false]);
        $this->apply(self::SONARR);
        self::assertSame('My tablet label', $this->scalarText('SELECT label FROM tags WHERE id = ' . $tagId));
        self::assertSame(4, $this->scalarInt('SELECT COUNT(*) FROM tags'));
    }

    public function testTheTwoSpellingsOfWaitingForSubsEndAsTwoTags(): void
    {
        $this->catalog(self::SONARR, [2 => 'waiting_for_subs'], [10 => [2]]);
        $this->catalog(self::RADARR, [8 => 'waiting-for-subs'], [13 => [8]]);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic']);
        $this->saveSettings(self::RADARR, ['mode' => 'automatic']);

        $this->apply(self::SONARR);
        $radarr = $this->apply(self::RADARR);

        self::assertSame(TagSyncResolution::Created, $radarr->plan->rows[0]->resolution?->resolution);
        self::assertSame(2, $this->scalarInt('SELECT COUNT(DISTINCT tag_id) FROM tag_mappings'));
        self::assertSame(['waiting-for-subs', 'waiting_for_subs'], $this->column('SELECT label FROM tags ORDER BY label'));
    }

    /** `hbo` does not land on the tag cleanup made from `-hbo`, the live Sonarr Main's pair. */
    public function testATagTheSyncCreatedIsNotReachedByItsLabel(): void
    {
        $this->catalog(self::SONARR, [26 => '-hbo', 186 => 'hbo'], [10 => [26], 11 => [186]]);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic', 'clean_separators' => true, 'smart_case' => true]);

        $plan = $this->apply(self::SONARR)->plan;

        self::assertTrue($this->rowFor($plan, 'hbo')->resolution?->nameTaken);
        self::assertSame(['HBO', 'HBO (Sonarr Main)'], $this->column('SELECT label FROM tags ORDER BY label'));
        self::assertSame([10], $this->assignedTitles($this->tagId('HBO')));
    }

    public function testARenamedTagStillCatchesASecondConnectionsSameNamedTag(): void
    {
        $this->catalog(self::SONARR, [5 => 'dont-encode'], [10 => [5]]);
        $this->catalog(self::RADARR, [9 => 'dont-encode'], [13 => [9]]);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic']);
        $this->saveSettings(self::RADARR, ['mode' => 'automatic', 'smart_case' => true, 'clean_separators' => true]);
        $this->apply(self::SONARR);
        $tagId = $this->scalarInt('SELECT id FROM tags');
        self::assertTrue($this->tags->save($tagId, "Don't Encode")->isSuccess());

        $radarr = $this->apply(self::RADARR);

        $row = $radarr->plan->rows[0];
        self::assertSame(TagSyncResolution::LinkedName, $row->resolution?->resolution);
        self::assertSame('Sonarr Main', $row->resolution->linkedConnectionName);
        self::assertSame([$tagId], array_map(intval(...), $this->column('SELECT DISTINCT tag_id FROM tag_mappings')));
        self::assertSame([10, 13], $this->assignedTitles($tagId));
    }

    public function testARegularExpressionPastItsLimitSkipsOneTagRatherThanTheConnection(): void
    {
        $runaway = str_repeat('b', 30) . '!';
        $this->catalog(self::SONARR, [1 => $runaway, 2 => 'kids'], [10 => [1, 2]]);
        $this->saveSettings(self::SONARR, [
            'mode' => 'automatic',
            'scope' => 'except',
            'filters' => [['field' => 'name', 'operator' => 'matches', 'value' => '(b+)+$']],
        ]);

        $applied = $this->apply(self::SONARR);

        $skip = $this->rowFor($applied->plan, $runaway);
        self::assertSame(TagSyncRowKind::Skip, $skip->kind);
        self::assertSame(TagSyncSkipReason::FilterFailed, $skip->skipReason);
        self::assertSame(1, $skip->filterNumber);
        self::assertSame(TagSyncRowKind::Import, $this->rowFor($applied->plan, 'kids')->kind);
        self::assertSame(['kids'], $this->column('SELECT label FROM tags'));
    }

    public function testTwoSonarrInstancesWithCollidingIdsEachLinkTheirOwnTag(): void
    {
        $this->catalog(self::SONARR, [1 => 'dont-encode', 2 => 'anime'], [10 => [1], 11 => [2]]);
        $this->catalog(self::ANIME, [1 => 'kids', 2 => 'anime'], [12 => [1], 13 => [2]]);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic']);
        $this->saveSettings(self::ANIME, ['mode' => 'automatic']);

        $this->apply(self::SONARR);
        $this->apply(self::ANIME);

        self::assertSame([10], $this->assignedTitles($this->tagId('dont-encode')));
        self::assertSame([12], $this->assignedTitles($this->tagId('kids')));
        self::assertSame([11, 13], $this->assignedTitles($this->tagId('anime')));
        self::assertSame('1:1:dont-encode,1:2:anime,2:1:kids,2:2:anime', $this->links());
    }

    public function testReviewListsNewTagsAndWritesNothing(): void
    {
        $this->catalog(self::SONARR, [1 => 'kids'], [10 => [1]]);
        $this->saveSettings(self::SONARR, ['mode' => 'review']);

        $applied = $this->apply(self::SONARR);

        self::assertSame(TagSyncRowKind::Review, $applied->plan->rows[0]->kind);
        self::assertSame('kids', $applied->plan->rows[0]->tagLabel);
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tags'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
    }

    /**
     * A Servarr link keeps the name it was made on when the app names its id otherwise, in every
     * mode, so the link waits for a person rather than following another tag.
     */
    public function testASyncKeepsTheNameAServarrLinkWasMadeOn(): void
    {
        $this->catalog(self::SONARR, [1 => 'kids', 2 => 'anime'], [10 => [1, 2]]);
        $this->link(self::SONARR, '1', 'old-kids', $this->tag('Kids'));

        $off = $this->apply(self::SONARR);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic']);
        $automatic = $this->apply(self::SONARR);

        self::assertSame([], $off->plan->rows);
        self::assertSame([], $automatic->plan->rowsOf(TagSyncRowKind::Rename));
        self::assertSame('old-kids', $this->scalarText('SELECT remote_name FROM tag_mappings'));
    }

    /** A link made before names were kept takes the catalog's name, which gives it one to keep. */
    public function testOffFillsTheNameOfALinkThatHasNone(): void
    {
        $this->catalog(self::SONARR, [1 => 'kids', 2 => 'anime'], [10 => [1, 2]]);
        $this->link(self::SONARR, '1', '', $this->tag('Kids'));

        $applied = $this->apply(self::SONARR);

        self::assertCount(1, $applied->plan->rows);
        self::assertSame(TagSyncRowKind::Rename, $applied->plan->rows[0]->kind);
        self::assertSame('kids', $this->scalarText('SELECT remote_name FROM tag_mappings'));
    }

    public function testSkipsAndOnlyMatchingLeaveTagsOut(): void
    {
        $this->catalog(self::SONARR, [1 => 'kids', 2 => 'anime', 3 => 'unlinked-one', 4 => 'huntarr-missing'], [10 => [1, 2, 3, 4]]);
        $this->exec("INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at) VALUES
            (1, '3', 'unlinked', '" . self::NOW . "'), (1, '1', 'skipped', '" . self::NOW . "')");
        $this->saveSettings(self::SONARR, [
            'mode' => 'automatic',
            'scope' => 'only',
            'filters' => [['field' => 'name', 'operator' => 'ends_with', 'value' => 'missing']],
        ]);

        $plan = $this->apply(self::SONARR)->plan;

        self::assertSame(TagSyncSkipReason::Skipped, $this->rowFor($plan, 'kids')->skipReason);
        self::assertSame(TagSyncSkipReason::Unlinked, $this->rowFor($plan, 'unlinked-one')->skipReason);
        self::assertSame(TagSyncSkipReason::NoFilterMatch, $this->rowFor($plan, 'anime')->skipReason);
        self::assertSame(['huntarr-missing'], $this->column('SELECT label FROM tags'));
        self::assertSame(['created' => 1, 'linked' => 0, 'skipped' => 3, 'review' => 0, 'renamed' => 0, 'remote_deleted' => 0, 'archived_in_use' => 0, 'titles' => 1], $plan->counts());
    }

    public function testPreviewImportRestoresAnUnlinkedAppTagAndClearsItsSkip(): void
    {
        $this->catalog(self::SONARR, [1 => 'kids'], [10 => [1]]);
        $this->exec("INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at)
            VALUES (1, '1', 'unlinked', '" . self::NOW . "')");
        $input = ['mode' => 'automatic'];
        $plain = $this->previewWith(self::SONARR, $input, TagSyncChoices::none());
        self::assertSame(TagSyncSkipReason::Unlinked, $plain->rows[0]->skipReason);

        $choices = $this->choices([['key' => '1', 'import' => '1']]);
        $preview = $this->previewWith(self::SONARR, $input, $choices);
        self::assertSame(TagSyncRowKind::Import, $preview->rows[0]->kind);
        $applied = $this->engine->applyPreviewed(self::SONARR, $input, $choices, $preview->fingerprint());

        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_remote_skips'));
    }

    public function testReviewPreviewCanImportAnUnlinkedAppTag(): void
    {
        $this->catalog(self::SONARR, [1 => 'kids'], [10 => [1]]);
        $this->exec("INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at)
            VALUES (1, '1', 'unlinked', '" . self::NOW . "')");
        $input = ['mode' => 'review'];
        $choices = $this->choices([['key' => '1', 'import' => '1']]);
        $preview = $this->previewWith(self::SONARR, $input, $choices);

        self::assertSame(TagSyncRowKind::Import, $preview->rows[0]->kind);
        $applied = $this->engine->applyPreviewed(self::SONARR, $input, $choices, $preview->fingerprint());
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_remote_skips'));
    }

    /**
     * A Sonarr tag number gone from a catalog that lists other tags may be another app's at the
     * same address, so the link stays held, with its titles and its tag, rather than taken as
     * deleted.
     */
    public function testATagNumberGoneFromTheCatalogHoldsItsLinkRatherThanDeleteIt(): void
    {
        $this->catalog(self::SONARR, [2 => 'anime'], [10 => [2]]);
        $kids = $this->tag('Kids');
        $link = $this->link(self::SONARR, '1', 'kids', $kids);
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
            VALUES (11, {$kids}, 'connection', COALESCE((SELECT CAST(connection_id AS TEXT) FROM tag_mappings WHERE id = {$link}), ''), '" . self::NOW . "')");
        $this->saveSettings(self::SONARR, ['mode' => 'automatic', 'remote_delete' => 'delete']);

        $plan = $this->apply(self::SONARR)->plan;

        self::assertSame([], $plan->rowsOf(TagSyncRowKind::RemoteDeleted));
        self::assertSame(1, $this->scalarInt("SELECT COUNT(*) FROM tag_mappings WHERE id = {$link}"));
        self::assertSame([11], $this->assignedTitles($kids));
        self::assertSame(0, $this->scalarInt("SELECT is_archived FROM tags WHERE id = {$kids}"));
    }

    /** The app deleted the tag and made its name again under a new number, which Review leaves for the person. */
    public function testADeletedRemoteTagArchivesItsTagByDefault(): void
    {
        $this->catalog(self::SONARR, [2 => 'anime', 5 => 'kids'], [10 => [2]]);
        $kids = $this->tag('Kids');
        $link = $this->link(self::SONARR, '1', 'kids', $kids);
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
            VALUES (11, {$kids}, 'connection', COALESCE((SELECT CAST(connection_id AS TEXT) FROM tag_mappings WHERE id = {$link}), ''), '" . self::NOW . "')");
        $this->saveSettings(self::SONARR, ['mode' => 'review']);

        $applied = $this->apply(self::SONARR);

        $row = $this->rowFor($applied->plan, 'kids');
        self::assertSame(TagSyncRowKind::RemoteDeleted, $row->kind);
        self::assertSame(TagRemoteDeleteOutcome::Archive, $row->deleteOutcome);
        self::assertSame(0, $this->scalarInt("SELECT COUNT(*) FROM tag_mappings WHERE id = {$link}"));
        self::assertSame(0, $this->scalarInt("SELECT COUNT(*) FROM media_title_tags WHERE tag_id = {$kids}"));
        self::assertSame('1:remote_deleted:1', $this->scalarText("SELECT is_archived || ':' || archive_kind || ':' || archive_connection_id FROM tags WHERE id = {$kids}"));
        self::assertNotSame('', $this->scalarText("SELECT archived_at FROM tags WHERE id = {$kids}"));
    }

    public function testDeleteRemovesAnUnusedTagAndArchivesAUsedOneUnderS25(): void
    {
        $this->catalog(self::SONARR, [9 => 'still-here', 5 => 'unused', 6 => 'used'], []);
        $unused = $this->tag('Unused');
        $used = $this->tag('Used');
        $this->link(self::SONARR, '1', 'unused', $unused);
        $this->link(self::SONARR, '2', 'used', $used);
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
            VALUES (12, {$used}, 'person', '', '" . self::NOW . "')");
        $this->saveSettings(self::SONARR, ['mode' => 'review', 'remote_delete' => 'delete']);

        $applied = $this->engine->apply(self::SONARR);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        $plan = $applied->getValue()->plan;

        self::assertSame(TagRemoteDeleteOutcome::Delete, $this->rowFor($plan, 'unused')->deleteOutcome);
        self::assertSame(TagRemoteDeleteOutcome::ArchiveInsteadOfDelete, $this->rowFor($plan, 'used')->deleteOutcome);
        self::assertSame(2, $plan->counts()['remote_deleted']);
        self::assertSame(1, $plan->counts()['archived_in_use']);
        self::assertStringContainsString('2 deleted there, 1 of them archived because the tag is still used;', $applied->getMessage());
        self::assertSame(['Used'], $this->column('SELECT label FROM tags'));
        self::assertSame('1:remote_deleted', $this->scalarText("SELECT is_archived || ':' || archive_kind FROM tags WHERE id = {$used}"));
        self::assertSame([12], $this->assignedTitles($used));
    }

    public function testATagAnotherLinkHoldsIsKeptAndKeepLeavesTheTag(): void
    {
        $this->catalog(self::SONARR, [9 => 'still-here', 5 => 'shared', 6 => 'mine'], []);
        $this->catalog(self::RADARR, [4 => 'shared'], []);
        $shared = $this->tag('Shared');
        $mine = $this->tag('Mine');
        $this->link(self::SONARR, '1', 'shared', $shared);
        $this->link(self::RADARR, '4', 'shared', $shared);
        $this->link(self::SONARR, '2', 'mine', $mine);
        $this->saveSettings(self::SONARR, ['mode' => 'review', 'remote_delete' => 'keep']);

        $plan = $this->apply(self::SONARR)->plan;

        self::assertSame(TagRemoteDeleteOutcome::HeldByLink, $this->rowFor($plan, 'shared', TagSyncRowKind::RemoteDeleted)->deleteOutcome);
        self::assertSame(TagRemoteDeleteOutcome::Keep, $this->rowFor($plan, 'mine', TagSyncRowKind::RemoteDeleted)->deleteOutcome);
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tags WHERE is_archived = 1'));
        self::assertSame('3:4:shared', $this->links());
    }

    public function testNoLinkIsJudgedDeletedWithoutACatalogOrWhenOffOrWhileWaitingToBeCreated(): void
    {
        $kids = $this->tag('Kids');
        $this->link(self::SONARR, '1', 'kids', $kids);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic']);
        self::assertSame([], $this->preview(self::SONARR)->rows, 'an empty catalog is a refresh that has not run');

        $this->catalog(self::SONARR, [9 => 'other'], []);
        $this->saveSettings(self::SONARR, ['mode' => 'off']);
        self::assertSame([], $this->preview(self::SONARR)->rows, 'Off judges no link');

        $this->exec("UPDATE tag_mappings SET remote_key = 'pending-name', direction = 'bidirectional'");
        $this->saveSettings(self::SONARR, ['mode' => 'review']);
        self::assertSame([TagSyncRowKind::Review], array_map(static fn($row) => $row->kind, $this->preview(self::SONARR)->rows));
    }

    public function testATagItsAppDeletedComesBackWhenAnAppRecreatesItUnderS23(): void
    {
        // Sonarr deleted tag 1 and made "kids" again under 5, which Review leaves for the person.
        $this->catalog(self::SONARR, [9 => 'other', 5 => 'kids'], []);
        $this->catalog(self::RADARR, [4 => 'kids'], [13 => [4]]);
        $kids = $this->tag('Kids');
        $this->link(self::SONARR, '1', 'kids', $kids);
        $this->saveSettings(self::SONARR, ['mode' => 'review']);
        $this->saveSettings(self::RADARR, ['mode' => 'automatic']);
        $this->apply(self::SONARR);
        self::assertSame(1, $this->scalarInt("SELECT is_archived FROM tags WHERE id = {$kids}"));

        $row = $this->apply(self::RADARR)->plan->rows[0];

        self::assertSame(TagSyncResolution::FormerLink, $row->resolution?->resolution);
        self::assertSame('Sonarr Main', $row->resolution->linkedConnectionName);
        self::assertTrue($row->resolution->restoresTag);
        self::assertSame('0:-:-', $this->scalarText("SELECT is_archived || ':' || COALESCE(archive_kind, '-') || ':' || COALESCE(archived_at, '-') FROM tags WHERE id = {$kids}"));
        self::assertSame([13], $this->assignedTitles($kids));
    }

    /**
     * Found in a lab run: with cleanup, the tag's label is no longer its remote name, so
     * once the app deleted `waiting_for_subs` only the former link finds the archived tag when
     * the app creates the name again under a new id.
     */
    public function testWithCleanupATagItsAppDeletedComesBackOnALaterRun(): void
    {
        $this->catalog(self::SONARR, [3 => 'waiting_for_subs'], [10 => [3]]);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic', 'clean_separators' => true, 'smart_case' => true]);
        $this->apply(self::SONARR);
        $tag = $this->tagId('Waiting For Subs');

        $this->exec('DELETE FROM mediamanager_tags WHERE connection_id = 1');
        $this->exec('DELETE FROM mediamanager_titles WHERE connection_id = 1');
        $this->catalog(self::SONARR, [9 => 'still-here'], []);
        self::assertSame([], $this->apply(self::SONARR)->plan->rowsOf(TagSyncRowKind::RemoteDeleted), 'a number gone from the catalog holds its link');

        $this->catalog(self::SONARR, [4 => 'waiting_for_subs'], [11 => [4]]);
        $plan = $this->apply(self::SONARR)->plan;

        self::assertSame(TagRemoteDeleteOutcome::Archive, $this->rowFor($plan, 'waiting_for_subs', TagSyncRowKind::RemoteDeleted)->deleteOutcome);
        self::assertSame(1, $this->scalarInt("SELECT COUNT(*) FROM tag_former_links WHERE tag_id = {$tag}"));

        $import = $this->rowFor($plan, 'waiting_for_subs', TagSyncRowKind::Import);
        self::assertSame(TagSyncResolution::FormerLink, $import->resolution?->resolution);
        self::assertSame($tag, $import->tagId);
        self::assertTrue($import->resolution->restoresTag);
        self::assertSame(['Waiting For Subs', 'Still Here'], $this->column('SELECT label FROM tags ORDER BY id'));
        self::assertSame(0, $this->scalarInt("SELECT is_archived FROM tags WHERE id = {$tag}"));
        self::assertSame([11], $this->assignedTitles($tag));
        $this->assertWrittenAsPlanned($plan);
    }

    public function testWithCleanupKeepLandsARecreatedRemoteTagOnItsTagInOneRun(): void
    {
        // Sonarr deleted tag 1 "waiting_for_subs" and created tag 7 under the same name.
        $this->catalog(self::SONARR, [7 => 'waiting_for_subs'], [10 => [7]]);
        $tag = $this->tag('Waiting For Subs');
        $this->link(self::SONARR, '1', 'waiting_for_subs', $tag);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic', 'remote_delete' => 'keep', 'clean_separators' => true, 'smart_case' => true]);

        $plan = $this->apply(self::SONARR)->plan;

        self::assertSame(TagRemoteDeleteOutcome::Keep, $this->rowFor($plan, 'waiting_for_subs', TagSyncRowKind::RemoteDeleted)->deleteOutcome);
        $import = $this->rowFor($plan, 'waiting_for_subs', TagSyncRowKind::Import);
        self::assertSame(TagSyncResolution::FormerLink, $import->resolution?->resolution);
        self::assertSame($tag, $import->tagId);
        self::assertSame(['Waiting For Subs'], $this->column('SELECT label FROM tags'));
        self::assertSame('1:7:waiting_for_subs', $this->links());
    }

    public function testATagTheUserArchivedSkipsTheRemoteTagUnderS23(): void
    {
        $this->catalog(self::RADARR, [4 => 'kids'], [13 => [4]]);
        $kids = $this->tag('Kids');
        self::assertTrue($this->tags->setArchived($kids, true)->isSuccess());
        $this->saveSettings(self::RADARR, ['mode' => 'automatic']);

        $row = $this->apply(self::RADARR)->plan->rows[0];

        self::assertSame(TagSyncSkipReason::ArchivedHere, $row->skipReason);
        self::assertSame($kids, $row->tagId);
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));

        self::assertTrue($this->tags->setArchived($kids, false)->isSuccess());
        self::assertSame(TagSyncRowKind::Import, $this->apply(self::RADARR)->plan->rows[0]->kind);
    }

    public function testATagItsOwnAppRecreatedUnderANewIdIsArchivedAndRestoredInOneRun(): void
    {
        // Sonarr deleted tag 1 "kids" and created tag 7 "kids".
        $this->catalog(self::SONARR, [7 => 'kids'], [10 => [7]]);
        $kids = $this->tag('kids');
        $this->link(self::SONARR, '1', 'kids', $kids);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic']);

        $plan = $this->apply(self::SONARR)->plan;

        self::assertSame(TagRemoteDeleteOutcome::Archive, $this->rowFor($plan, 'kids', TagSyncRowKind::RemoteDeleted)->deleteOutcome);
        $import = $this->rowFor($plan, 'kids', TagSyncRowKind::Import);
        self::assertSame($kids, $import->tagId);
        self::assertTrue($import->resolution?->restoresTag);
        self::assertSame(0, $this->scalarInt("SELECT is_archived FROM tags WHERE id = {$kids}"));
        self::assertSame('1:7:kids', $this->links());
        self::assertSame([10], $this->assignedTitles($kids));
    }

    public function testDeleteFreesTheLabelForTheRecreatedTagInOneRun(): void
    {
        $this->catalog(self::SONARR, [7 => 'kids'], [10 => [7]]);
        $kids = $this->tag('kids');
        $this->link(self::SONARR, '1', 'kids', $kids);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic', 'remote_delete' => 'delete']);

        $plan = $this->apply(self::SONARR)->plan;

        self::assertSame(TagRemoteDeleteOutcome::Delete, $this->rowFor($plan, 'kids', TagSyncRowKind::RemoteDeleted)->deleteOutcome);
        $import = $this->rowFor($plan, 'kids', TagSyncRowKind::Import);
        self::assertSame(TagSyncResolution::Created, $import->resolution?->resolution);
        self::assertSame('kids', $import->tagLabel);
        self::assertSame(['kids'], $this->column('SELECT label FROM tags'));
        self::assertSame('1:7:kids', $this->links());
    }

    public function testBothWaysCreatesTwoWayLinks(): void
    {
        $this->catalog(self::SONARR, [1 => 'kids'], [10 => [1]]);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic', 'direction' => 'both']);

        $this->apply(self::SONARR);

        self::assertSame('bidirectional', $this->scalarText('SELECT direction FROM tag_mappings'));
    }

    public function testPlexLabelsLinkByNameIgnoringCase(): void
    {
        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name, title_count) VALUES
            (4, 'plex', '900', 'Netflix Originals', 2), (4, 'plex', '901', 'Kids', 1)");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, labels_json, created_at, updated_at) VALUES
            (15, 4, 'plex', 'rk-15', '[\"netflix originals\",\"Kids\"]', '" . self::NOW . "', '" . self::NOW . "'),
            (16, 4, 'plex', 'rk-16', '[\"Netflix Originals\"]', '" . self::NOW . "', '" . self::NOW . "')");
        $this->link(self::PLEX, 'KIDS', 'Kids', $this->tag('Kids'));
        $this->saveSettings(self::PLEX, ['mode' => 'automatic']);

        $plan = $this->apply(self::PLEX)->plan;

        self::assertCount(1, $plan->rows, 'the Kids link matches its label without case');
        self::assertSame('4:KIDS:Kids,4:Netflix Originals:Netflix Originals', $this->links());
        self::assertSame([15, 16], $this->assignedTitles($this->tagId('Netflix Originals')));
    }

    public function testAGroupJoinFilterPastItsLimitCreatesTheTagUngrouped(): void
    {
        $runaway = str_repeat('b', 30) . '!';
        self::assertTrue($this->groups->save(null, 'Bees', null, [['field' => 'name', 'operator' => 'matches', 'value' => '(b+)+$']])->isSuccess());
        $this->catalog(self::SONARR, [1 => $runaway], [10 => [1]]);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic']);

        $row = $this->apply(self::SONARR)->plan->rows[0];

        self::assertSame(TagSyncRowKind::Import, $row->kind);
        self::assertNull($row->groupId);
        self::assertNotNull($row->groupError);
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tags WHERE group_id IS NOT NULL'));
    }

    public function testTheApplyPullsOnlyTheLinksItCreated(): void
    {
        $this->catalog(self::SONARR, [1 => 'kids', 2 => 'anime'], [10 => [1, 2], 11 => [2]]);
        $stale = $this->link(self::SONARR, '1', 'kids', $this->tag('Kids'));
        $this->saveSettings(self::SONARR, ['mode' => 'automatic']);

        $applied = $this->apply(self::SONARR);

        self::assertSame(2, $applied->added);
        self::assertSame([10, 11], $this->assignedTitles($this->tagId('anime')));
        self::assertSame(0, $this->scalarInt("SELECT COUNT(*) FROM media_title_tags WHERE source_key = 'mapping:{$stale}'"));
    }

    public function testAPreviewOfUnsavedSettingsPlansWithThemAndSavesNothing(): void
    {
        $this->catalog(self::SONARR, [1 => 'kids'], [10 => [1]]);

        $plan = $this->engine->preview(self::SONARR, ['mode' => 'automatic', 'smart_case' => true]);

        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertSame('Kids', $plan->getValue()->rows[0]->tagLabel);
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_sync_connections'));
        self::assertTrue($this->engine->preview(self::SONARR, ['mode' => 'sideways'])->isFailure());
    }

    public function testAConnectionTheSyncDoesNotServeIsRefused(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (9, 'tdarr', 'Tdarr', 'tdarr')");

        self::assertTrue($this->engine->preview(9)->isFailure());
        self::assertTrue($this->engine->apply(9)->isFailure());
    }

    /**
     * Every Import row became a link to a tag carrying the row's label, color, icon and group,
     * and every Skip and Review row wrote nothing.
     */
    /**
     * The preview's staged choices rename a new tag, link a clashing name to the
     * tag that holds it and import a filtered tag, and the confirm writes the previewed rows.
     * Sonarr Anime reuses Sonarr Main's ids 1 to 3 for other tags.
     */
    public function testAConfirmedPreviewWritesItsChoicesAndItsSettingsAsPreviewed(): void
    {
        $this->catalog(self::SONARR, [1 => 'waiting_for_subs', 2 => 'anime', 3 => 'kids'], [10 => [1, 2], 11 => [3]]);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic', 'clean_separators' => true, 'smart_case' => true]);
        $this->apply(self::SONARR);
        $taken = $this->tagId('Waiting For Subs');
        $this->catalog(self::ANIME, [1 => 'waiting-for-subs', 2 => 'cutoff-met', 3 => '-mark', 4 => '-rawr'], [12 => [1, 2], 13 => [3], 14 => [4]]);
        $input = [
            'mode' => 'automatic',
            'clean_separators' => true,
            'smart_case' => true,
            'scope' => 'except',
            'filters' => [['field' => 'name', 'operator' => 'starts_with', 'value' => '-']],
        ];

        $plain = $this->previewWith(self::ANIME, $input, TagSyncChoices::none());
        $clash = $this->rowFor($plain, 'waiting-for-subs')->resolution;
        self::assertNotNull($clash);
        self::assertTrue($clash->nameTaken);
        self::assertSame($taken, $clash->takenByTagId);

        $choices = $this->choices([
            ['key' => '1', 'link' => (string) $taken],
            ['key' => '2', 'label' => 'Cutoff'],
            ['key' => '3', 'import' => '1'],
        ]);
        $preview = $this->previewWith(self::ANIME, $input, $choices);
        self::assertSame(TagSyncResolution::Chosen, $this->rowFor($preview, 'waiting-for-subs')->resolution?->resolution);
        self::assertSame('Cutoff', $this->rowFor($preview, 'cutoff-met')->tagLabel);
        self::assertSame(TagSyncRowKind::Import, $this->rowFor($preview, '-mark')->kind);
        self::assertSame(TagSyncSkipReason::Filter, $this->rowFor($preview, '-rawr')->skipReason);
        self::assertSame(['created' => 2, 'linked' => 1, 'skipped' => 1, 'review' => 0, 'renamed' => 0, 'remote_deleted' => 0, 'archived_in_use' => 0, 'titles' => 3], $preview->counts());

        $applied = $this->engine->applyPreviewed(self::ANIME, $input, $choices, $preview->fingerprint());
        self::assertTrue($applied->isSuccess(), $applied->getMessage());

        self::assertSame($preview->toArray(), $applied->getValue()->plan->toArray());
        $this->assertWrittenAsPlanned($applied->getValue()->plan);
        self::assertSame($taken, $this->scalarInt("SELECT tag_id FROM tag_mappings WHERE connection_id = 2 AND remote_key = '1'"));
        self::assertSame($taken, $this->scalarInt("SELECT tag_id FROM tag_mappings WHERE connection_id = 1 AND remote_key = '1'"));
        self::assertSame([10, 12], $this->assignedTitles($taken));
        self::assertSame('automatic', $this->scalarText('SELECT sync_kind FROM tag_sync_connections WHERE connection_id = 2'));
        self::assertSame('except', $this->scalarText('SELECT scope_kind FROM tag_sync_connections WHERE connection_id = 2'));
        self::assertSame([], $this->previewWith(self::ANIME, null, TagSyncChoices::none())->rowsOf(TagSyncRowKind::Import));
    }

    /** A confirm whose plan changed since its preview writes nothing, not even the settings. */
    public function testAConfirmWhosePlanChangedSinceThePreviewWritesNothing(): void
    {
        $this->catalog(self::SONARR, [1 => 'anime'], [10 => [1]]);
        $input = ['mode' => 'automatic', 'random_colors' => true];
        $preview = $this->previewWith(self::SONARR, $input, TagSyncChoices::none());
        $this->catalog(self::SONARR, [2 => 'kids'], [11 => [2]]);

        $applied = $this->engine->applyPreviewed(self::SONARR, $input, TagSyncChoices::none(), $preview->fingerprint());

        self::assertTrue($applied->isFailure());
        self::assertTrue($applied->isSubtype(ResultSubtype::UnexpectedValueFailure));
        self::assertSame(TagSyncEngine::CHANGED_SINCE_PREVIEW, $applied->getMessage());
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tags'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_sync_connections'));
    }

    /** A choice of a tag the user archived since the preview offered it fails the plan. */
    public function testAChosenTagTheUserArchivedFailsThePlan(): void
    {
        $this->catalog(self::SONARR, [1 => 'anime'], [10 => [1]]);
        $archived = $this->tag('Anime Shows');
        self::assertTrue($this->tags->setArchived($archived, true)->isSuccess());

        $plan = $this->engine->preview(self::SONARR, ['mode' => 'automatic'], $this->choices([['key' => '1', 'link' => (string) $archived]]));

        self::assertTrue($plan->isFailure());
        self::assertStringContainsString('"anime"', $plan->getMessage());
    }


    /** Existing connection links keep their tags while new matches prefer the oldest live remote name. */
    public function testConflictingSonarrRadarrAndPlexLinksKeepTheirOwnIdentity(): void
    {
        $local = $this->tag('Shared');
        $sonarr = $this->tag('Sonarr choice');
        $radarr = $this->tag('Radarr choice');
        $plex = $this->tag('Plex choice');
        $this->catalog(self::SONARR, [1 => 'shared'], [10 => [1]]);
        $this->catalog(self::RADARR, [8 => 'SHARED'], [11 => [8]]);
        $this->catalog(self::ANIME, [5 => 'Shared'], [12 => [5]]);
        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name, title_count)
            VALUES (4, 'plex', '900', 'Shared', 1)");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id,
            labels_json, created_at, updated_at) VALUES
            (13, 4, 'plex', 'rk-13', '[\"Shared\"]', '" . self::NOW . "', '" . self::NOW . "')");
        // A Servarr link keeps the name it was made on, so only the Plex link is renamed here.
        $this->link(self::RADARR, '8', 'SHARED', $radarr);
        $this->link(self::SONARR, '1', 'shared', $sonarr);
        $this->link(self::PLEX, 'SHARED', 'old plex name', $plex);
        foreach ([self::SONARR, self::RADARR, self::PLEX, self::ANIME] as $connectionId) {
            $this->saveSettings($connectionId, ['mode' => 'automatic']);
            $this->apply($connectionId);
        }

        self::assertSame(
            [[$sonarr, $radarr, $plex, $radarr], '1:1:shared,2:5:Shared,3:8:SHARED,4:SHARED:Shared',
                [[], [12], [], []], ['Shared', 'Sonarr choice', 'Radarr choice', 'Plex choice']],
            [array_map(intval(...), $this->column(
                'SELECT tag_id FROM tag_mappings ORDER BY CASE connection_id WHEN 1 THEN 1 WHEN 3 THEN 2 WHEN 4 THEN 3 ELSE 4 END',
            )),
                $this->links(), [$this->assignedTitles($local), $this->assignedTitles($radarr),
                    $this->assignedTitles($sonarr), $this->assignedTitles($plex)],
                $this->column('SELECT label FROM tags ORDER BY id')],
        );
    }

    /** A failed second link rolls back the first tag and link within the same engine apply. */
    public function testASecondLinkWriteFailureRollsBackTheWholePlan(): void
    {
        $this->catalog(self::SONARR, [1 => 'one', 2 => 'two'], [10 => [1, 2]]);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic']);
        $this->exec("CREATE TRIGGER fail_second_link BEFORE INSERT ON tag_mappings
            WHEN NEW.remote_key = '2' BEGIN SELECT RAISE(ABORT, 'second link refused'); END");

        $result = $this->engine->apply(self::SONARR);

        self::assertSame([true, ResultSubtype::DatabaseFailure, 0, 0, 0], [$result->isFailure(), $result->getSubtype(),
            $this->scalarInt('SELECT COUNT(*) FROM tags'), $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'),
            $this->scalarInt('SELECT COUNT(*) FROM media_title_tags')]);
    }

    /** An inbound failure preserves committed engine links while the assignment transaction rolls back. */
    public function testAnInboundFailureKeepsTheAppliedTagAndLink(): void
    {
        $this->catalog(self::SONARR, [1 => 'one'], [10 => [1]]);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic']);
        $this->exec("CREATE TRIGGER fail_assignment BEFORE INSERT ON media_title_tags
            BEGIN SELECT RAISE(ABORT, 'assignment refused'); END");

        $result = $this->engine->apply(self::SONARR);

        self::assertSame([true, ResultSubtype::DatabaseFailure, ['one|1|inbound'], 0], [$result->isFailure(), $result->getSubtype(), $this->column(
            "SELECT t.label || '|' || m.remote_key || '|' || m.direction FROM tags t
             JOIN tag_mappings m ON m.tag_id = t.id",
        ), $this->scalarInt('SELECT COUNT(*) FROM media_title_tags')]);
    }

    /** A saved filter keeps a remotely deleted tag from being deleted here. */
    public function testRemoteDeleteArchivesATagReferencedOnlyByASavedFilter(): void
    {
        $tag = $this->tag('Referenced');
        $key = $this->column('SELECT tag_key FROM tags WHERE id = ' . $tag)[0];
        $this->link(self::SONARR, '1', 'referenced', $tag);
        $this->catalog(self::SONARR, [9 => 'remaining', 5 => 'referenced'], []);
        $this->saveSettings(self::SONARR, ['mode' => 'review', 'remote_delete' => 'delete']);
        $this->exec("INSERT INTO ui_presets (kind, name, config_json) VALUES ('filter', 'Reference',
            '{\"source\":\"title\",\"field\":\"title_tags\",\"values\":[\"" . $key . "\"]}')");

        $applied = $this->engine->apply(self::SONARR);

        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame(TagRemoteDeleteOutcome::ArchiveInsteadOfDelete, $applied->getValue()->plan->rowsOf(TagSyncRowKind::RemoteDeleted)[0]->deleteOutcome);
        self::assertSame(1, $applied->getValue()->plan->counts()['archived_in_use']);
        self::assertSame(['Referenced'], $this->column('SELECT label FROM tags'));
        self::assertSame(1, $this->scalarInt('SELECT is_archived FROM tags WHERE id = ' . $tag));
    }

    /** A failed archive restore rolls back the new link and preserves the archive. */
    public function testFailedArchiveRestoreStopsTheAutomaticApply(): void
    {
        $tag = $this->tag('Kids');
        $this->exec("UPDATE tags SET is_archived = 1, archive_kind = 'remote_deleted', archive_connection_id = 1 WHERE id = " . $tag);
        $this->catalog(self::SONARR, [7 => 'kids'], []);
        $this->saveSettings(self::SONARR, ['mode' => 'automatic']);
        $this->exec("CREATE TRIGGER refuse_restore BEFORE UPDATE OF is_archived ON tags
            WHEN OLD.is_archived = 1 AND NEW.is_archived = 0 BEGIN SELECT RAISE(ABORT, 'restore refused'); END");

        $refused = $this->engine->apply(self::SONARR);

        self::assertTrue($refused->isFailure());
        self::assertSame(ResultSubtype::DatabaseFailure, $refused->getSubtype());
        self::assertSame(1, $this->scalarInt('SELECT is_archived FROM tags WHERE id = ' . $tag));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
    }

    /** A plan with no imported links reports zero assignment changes. */
    public function testReviewOnlyApplyReportsNoAssignmentChanges(): void
    {
        $this->catalog(self::SONARR, [1 => 'one'], [10 => [1]]);
        $this->saveSettings(self::SONARR, ['mode' => 'review']);
        $applied = $this->engine->apply(self::SONARR);

        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame(0, $applied->getValue()->added);
        self::assertSame(0, $applied->getValue()->removed);
        self::assertSame([], $applied->getValue()->linkIds);
        self::assertSame(1, $applied->getValue()->plan->counts()['review']);
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM tag_mappings'));
    }

    /**
     * @param array<string, mixed>|null $input
     */
    private function previewWith(int $connectionId, ?array $input, TagSyncChoices $choices): TagSyncPlan
    {
        $plan = $this->engine->preview($connectionId, $input, $choices);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());

        return $plan->getValue();
    }

    /** @param list<array<string, string>> $rows */
    private function choices(array $rows): TagSyncChoices
    {
        $choices = TagSyncChoices::fromArray($rows);
        self::assertTrue($choices->isSuccess(), $choices->getMessage());

        return $choices->getValue();
    }

    private function assertWrittenAsPlanned(TagSyncPlan $plan): void
    {
        $connectionId = $plan->connection->connectionId;
        foreach ($plan->rows as $row) {
            $written = $this->db->querySingle(sprintf(
                "SELECT t.label || '|' || COALESCE(t.color, '') || '|' || COALESCE(t.icon, '') || '|' || COALESCE(t.group_id, '')
                   FROM tag_mappings m JOIN tags t ON t.id = m.tag_id
                  WHERE m.connection_id = %d AND m.remote_key = '%s'",
                $connectionId,
                $row->remoteKey,
            ));
            if ($row->kind !== TagSyncRowKind::Import) {
                self::assertNull($written, $row->remoteName);
                continue;
            }
            $expected = $row->resolution?->resolution === TagSyncResolution::Created
                ? implode('|', [$row->tagLabel, $row->color ?? '', $row->icon ?? '', $row->groupId ?? ''])
                : null;
            if ($expected === null) {
                self::assertStringStartsWith($row->tagLabel . '|', RowCast::string($written));
                continue;
            }
            self::assertSame($expected, $written, $row->remoteName);
        }
    }

    /** @return array<string, string> each remote name to its tag's label, or its skip reason */
    private function outcomeByName(): array
    {
        $out = [];
        foreach ([self::SONARR, self::RADARR] as $connectionId) {
            foreach ($this->preview($connectionId)->rows as $row) {
                $out[$row->remoteName] = $row->skipReason->value ?? '?';
            }
        }
        $result = $this->db->query('SELECT m.remote_name, t.label FROM tag_mappings m JOIN tags t ON t.id = m.tag_id');
        self::assertNotFalse($result);
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $out[RowCast::string($row['remote_name'])] = RowCast::string($row['label']);
        }
        $result->finalize();
        ksort($out);

        return $out;
    }

    private function rowFor(TagSyncPlan $plan, string $remoteName, ?TagSyncRowKind $kind = null): TagSyncPlanRow
    {
        foreach ($plan->rows as $row) {
            if ($row->remoteName === $remoteName && ($kind === null || $row->kind === $kind)) {
                return $row;
            }
        }
        self::fail('No plan row for ' . $remoteName);
    }

    private function preview(int $connectionId): TagSyncPlan
    {
        $plan = $this->engine->preview($connectionId);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());

        return $plan->getValue();
    }

    private function apply(int $connectionId): TagSyncApplied
    {
        $applied = $this->engine->apply($connectionId);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());

        return $applied->getValue();
    }

    /** @param array<string, mixed> $input */
    private function saveSettings(int $connectionId, array $input): void
    {
        $saved = $this->settings->save($connectionId, $input);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
    }

    /**
     * Fills one Servarr connection's catalog and the titles that carry its tags, with each
     * tag's title count.
     *
     * @param array<int, string> $tags remote id to name
     * @param array<int, list<int>> $titles title id to the remote ids it carries
     */
    private function catalog(int $connectionId, array $tags, array $titles): void
    {
        $service = $this->scalarText("SELECT type FROM connections WHERE id = {$connectionId}");
        foreach ($tags as $id => $name) {
            $count = count(array_filter($titles, static fn(array $ids): bool => in_array($id, $ids, true)));
            $this->exec(sprintf(
                "INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count) VALUES (%d, '%s', '%d', '%s', %d)",
                $connectionId,
                $service,
                $id,
                $name,
                $count,
            ));
        }
        foreach ($titles as $titleId => $ids) {
            $this->exec(sprintf(
                "INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at)
                 VALUES (%d, %d, '%s', '%d', '%s', '%s', '%s')",
                $titleId,
                $connectionId,
                $service,
                $titleId,
                json_encode($ids),
                self::NOW,
                self::NOW,
            ));
        }
    }

    private function tag(string $label): int
    {
        $tag = $this->tags->save(null, $label);
        self::assertTrue($tag->isSuccess(), $tag->getMessage());

        return $tag->getValue()->id;
    }

    private function link(int $connectionId, string $remoteKey, string $remoteName, int $tagId): int
    {
        $this->exec(sprintf(
            "INSERT INTO tag_mappings (direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at)
             VALUES ('inbound', %d, '%s', '%s', %d, 1, '%s', '%s')",
            $connectionId,
            $remoteKey,
            $remoteName,
            $tagId,
            self::NOW,
            self::NOW,
        ));

        return $this->db->lastInsertRowID();
    }

    private function tagId(string $label): int
    {
        return $this->scalarInt(sprintf("SELECT id FROM tags WHERE label = '%s'", $label));
    }

    /** @return list<int> */
    private function assignedTitles(int $tagId): array
    {
        return array_map(intval(...), $this->column("SELECT DISTINCT media_title_id FROM media_title_tags WHERE tag_id = {$tagId} ORDER BY media_title_id"));
    }

    /** Every link as connection:key:remote name, in connection and key order. */
    private function links(): string
    {
        return implode(',', $this->column("SELECT connection_id || ':' || remote_key || ':' || remote_name FROM tag_mappings ORDER BY connection_id, remote_key"));
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $out = [];
        while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            $out[] = RowCast::string($row[0]);
        }
        $result->finalize();

        return $out;
    }

    private function scalarInt(string $sql): int
    {
        return RowCast::int($this->db->querySingle($sql));
    }

    private function scalarText(string $sql): string
    {
        return RowCast::string($this->db->querySingle($sql));
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
