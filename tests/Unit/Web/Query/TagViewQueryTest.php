<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Sync\TagAppearancePicker;
use App\Library\TitleTags\Sync\TagNameResolver;
use App\Library\TitleTags\Sync\TagNameSmartCaseConverter;
use App\Library\TitleTags\Sync\TagReviewService;
use App\Library\TitleTags\Sync\TagSkipRepository;
use App\Library\TitleTags\Sync\TagSyncEngine;
use App\Library\TitleTags\Sync\TagSyncPlanner;
use App\Library\TitleTags\Sync\TagSyncRepository;
use App\Library\TitleTags\Sync\TagSyncRowKind;
use App\Library\TitleTags\Sync\TagSyncSettingsRepository;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TagGroupService;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\Library\TitleTags\TitleTagRepository;
use App\MediaTable\Presets\UiPresetRepository;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\TitleTagSyncSchedules;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Query\TagViewDefinitionRow;
use App\Web\Query\TagViewQuery;
use App\Web\Query\TagViewRemoteRow;
use App\Web\Query\TagViewTagRow;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryTitleTagPinStore;
use Tests\Support\RecordingSqliteConnection;
use Tests\Support\RemoteTagPushFixture;
use Tests\Support\TitleTagStackFactory;

/** Runs every tag view against the production schema. */
final class TagViewQueryTest extends TestCase
{
    private const string NOW = '2026-09-27 00:00:00';

    private RecordingSqliteConnection $db;
    private TagViewQuery $query;
    private TagGroupService $groups;
    private TagSyncEngine $engine;
    private TagSyncSettingsService $settings;

    protected function setUp(): void
    {
        $this->db = new RecordingSqliteConnection(':memory:');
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
        $tags = $stack->tagService($tagRepository, new TitleTagAssignmentRepository($main, $logger, $factory, $stack->changes), $presets, new InMemoryTitleTagPinStore());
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
        $groups = new TagGroupService($groupRepository, $transaction);
        $this->groups = $groups;
        $this->engine = new TagSyncEngine(
            $this->settings,
            $syncRepository,
            new TagSyncPlanner($resolver, new TagAppearancePicker()),
            $groups,
            $groupRepository,
            $tags,
            $tagRepository,
            $presets,
            $integration,
            $transaction,
            new TagSkipRepository($main, $logger, $factory),
            $stack->reads,
        );
        $skips = new TagSkipRepository($main, $logger, $factory);
        $this->query = new TagViewQuery(
            $main,
            $logger,
            $factory,
            $this->engine,
            $this->settings,
            new TagReviewService(
                $this->settings,
                $this->engine,
                $skips,
                $integration,
                $tagRepository,
                $tags,
                $groupRepository,
                $transaction,
                $stack->remoteClear,
                $stack->reads,
                new ResultHandler($logger),
            ),
            $skips,
            new ResultHandler($logger),
            new \App\Library\TitleTags\Sync\RuleTagSendService($main, $logger, $factory, new \App\Library\TitleTags\Sync\TagLinkService(
                $main,
                $logger,
                $factory,
                $this->settings,
                $integration,
                $tagRepository,
                $skips,
                $owedPushes,
                $transaction,
                $stack->reads,
            ), $this->settings),
        );

        $now = self::NOW;
        $this->write("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'sa', 'Sonarr A', 'sonarr'), (2, 'sb', 'Sonarr B', 'sonarr'), (3, 'p', 'Plex', 'plex')");
        $this->write("INSERT INTO tag_groups (id, name, name_normalized, join_filters_json, created_at, updated_at)
            VALUES (1, 'Family', 'family', '[]', '{$now}', '{$now}')");
        $this->write("INSERT INTO tags
            (id, tag_key, label, label_normalized, group_id, is_archived, archived_at, archive_kind,
             archive_connection_id, created_at, updated_at) VALUES
            (1, 'kids', 'Kids', 'kids', 1, 0, NULL, NULL, NULL, '{$now}', '{$now}'),
            (2, 'local', 'Local', 'local', NULL, 0, NULL, NULL, NULL, '{$now}', '{$now}'),
            (3, 'old', 'Old', 'old', 1, 1, '{$now}', 'remote_deleted', 2, '{$now}', '{$now}'),
            (4, 'netflix', 'Netflix', 'netflix', NULL, 0, NULL, NULL, NULL, '{$now}', '{$now}')");
        $this->write("INSERT INTO media_titles
            (id, title, title_normalized, title_path, kind, created_at, updated_at) VALUES
            (101, 'One', 'one', '/one', 'movie', '{$now}', '{$now}'),
            (102, 'Two', 'two', '/two', 'movie', '{$now}', '{$now}')");
        $this->write("INSERT INTO media_title_tags
            (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES
            (101, 2, 'rule', '1', '{$now}'),
            (102, 2, 'person', '', '{$now}'),
            (101, 1, 'connection', COALESCE((SELECT CAST(connection_id AS TEXT) FROM tag_mappings WHERE id = 10), ''), '{$now}')");
        $this->write("INSERT INTO mediamanager_tags
            (connection_id, service, remote_tag_id, name, title_count) VALUES
            (1, 'sonarr', '7', 'faraway', 4), (1, 'sonarr', '8', '-rawr', 2),
            (1, 'sonarr', '9', 'Lost', 1), (2, 'sonarr', '7', 'Other', 9)");
        $this->write("INSERT INTO mediaserver_labels
            (connection_id, service, remote_tag_id, name, title_count) VALUES
            (3, 'plex', '900', 'NETFLIX', 13)");
        $this->write("INSERT INTO tag_mappings
            (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at) VALUES
            (10, 'inbound', 1, '7', 'faraway', 1, 1, '{$now}', '{$now}'),
            (11, 'inbound', 3, 'Netflix', 'Netflix', 4, 1, '{$now}', '{$now}')");
        $this->write("INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at)
            VALUES (1, '9', 'skipped', '{$now}')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testLocalViewsSearchSortPageGroupsAndArchiveProvenance(): void
    {
        $all = $this->query->tags('all', 'titles', 'desc', '', 1, 2);
        self::assertTrue($all->isSuccess(), $all->getMessage());
        self::assertSame(3, $all->getValue()->total);
        self::assertSame(['Local', 'Kids'], array_map(
            static fn(TagViewTagRow $row): string => $row->tag->label,
            $all->getValue()->rows,
        ));
        self::assertSame(2, $all->getValue()->rows[0]->titleCount);
        self::assertSame(1, $all->getValue()->rows[0]->manualAssignmentCount);
        self::assertSame(1, $all->getValue()->rows[0]->ruleAssignmentCount);
        self::assertSame(4, $all->getValue()->rows[1]->links[0]->titleCount);
        self::assertSame(1, $all->getValue()->rows[1]->tag->groupId);
        self::assertSame('Netflix', $this->query->tags('all', 'titles', 'desc', '', 2, 2)->getValue()->rows[0]->tag->label);
        self::assertSame(['Kids', 'Local', 'Netflix'], array_map(
            static fn(TagViewTagRow $row): string => $row->tag->label,
            $this->query->tags('all')->getValue()->rows,
        ));
        self::assertSame(['Local', 'Kids', 'Netflix'], array_map(
            static fn(TagViewTagRow $row): string => $row->tag->label,
            $this->query->tags('all', 'linked', 'asc')->getValue()->rows,
        ));

        $remoteSearch = $this->query->tags('all', 'tag', 'asc', 'FARAWAY');
        self::assertTrue($remoteSearch->isSuccess(), $remoteSearch->getMessage());
        self::assertSame('Kids', $remoteSearch->getValue()->rows[0]->tag->label);
        self::assertSame(1, $remoteSearch->getValue()->total);
        self::assertSame(1, $this->query->tags('local')->getValue()->total);
        self::assertSame(1, $this->query->tags('group:1')->getValue()->total);
        self::assertSame(2, $this->query->tags('ungrouped')->getValue()->total);
        self::assertSame(1, $this->groups->counts()->getValue()->tagCounts[1]);
        self::assertSame(2, $this->groups->counts()->getValue()->ungroupedTagCount);

        $archived = $this->query->tags('archived');
        self::assertTrue($archived->isSuccess(), $archived->getMessage());
        self::assertSame('remote_deleted', $archived->getValue()->rows[0]->tag->archiveKind);
        self::assertSame('Sonarr B', $archived->getValue()->rows[0]->archiveConnectionName);
        self::assertSame('sonarr', $archived->getValue()->rows[0]->archiveConnectionType);
        self::assertSame(self::NOW, $archived->getValue()->rows[0]->tag->archivedAt);
    }

    /**
     * Each view, sort, direction, and search gives the tags, the counts, and the order that counting the
     * titles of every tag gives, on each page.
     */
    public function testEverySortAndSearchPagesTheSameTagsAndCounts(): void
    {
        $now = self::NOW;
        // Many tags share a group, a count, or no link, so the ties of a sort cross the pages.
        for ($id = 5; $id <= 34; $id++) {
            $label = ['Drama', 'drama', 'Élan', 'Zebra'][$id % 4] . ' ' . $id;
            $group = $id % 3 === 0 ? '1' : 'NULL';
            $archived = $id % 5 === 0 ? 1 : 0;
            $this->write("INSERT INTO tags (id, tag_key, label, label_normalized, group_id, is_archived, archived_at, archive_kind, created_at, updated_at)
                VALUES ({$id}, 'tag-{$id}', '{$label}', '" . mb_strtolower($label) . "', {$group}, {$archived}, " . ($archived === 1 ? "'2026-09-0" . ($id % 3 + 1) . "', 'user'" : 'NULL, NULL') . ", '{$now}', '{$now}')");
            $this->write("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                VALUES (" . (200 + $id) . ", 'T{$id}', 't{$id}', '/t{$id}', 'movie', '{$now}', '{$now}')");
        }
        foreach (range(5, 34) as $tag) {
            for ($title = 5; $title < 5 + $tag % 7; $title++) {
                $kind = ['person', 'rule', 'tabularr'][($tag + $title) % 3];
                $this->write("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES (" . (200 + $title) . ", {$tag}, '{$kind}', '', '{$now}')");
            }
        }

        $compared = 0;
        foreach (['all', 'local', 'archived', 'group:1', 'ungrouped', 'panel:shown'] as $view) {
            foreach (['tag', 'linked', 'group', 'assigned', 'when', 'why', 'titles'] as $sort) {
                foreach (['asc', 'desc'] as $dir) {
                    foreach (['', 'dra', 'FARAWAY'] as $q) {
                        $expected = $this->tagsByCountingEveryTag($view, $sort, $dir, $q);
                        $paged = [];
                        for ($page = 1; $page <= 5; $page++) {
                            $read = $this->query->tags($view, $sort, $dir, $q, $page, 7);
                            self::assertTrue($read->isSuccess(), $read->getMessage());
                            self::assertSame(count($expected), $read->getValue()->total);
                            foreach ($read->getValue()->rows as $row) {
                                $paged[] = [$row->tag->id, $row->titleCount, $row->manualAssignmentCount, $row->ruleAssignmentCount];
                            }
                        }
                        self::assertSame($expected, $paged, "{$view}, by {$sort} {$dir}, search '{$q}'");
                        $compared += count($expected);
                    }
                }
            }
        }
        self::assertGreaterThan(1000, $compared, 'The views hold tags.');
    }

    /** Only a sort by the number of titles reads the titles of the tags that are not on the page. */
    public function testOnlyASortByTheNumberOfTitlesCountsEveryTag(): void
    {
        $counting = [];
        foreach (['all', 'local', 'archived'] as $view) {
            foreach (['tag', 'linked', 'group', 'assigned', 'when', 'why', 'titles'] as $sort) {
                $this->db->prepared = [];
                self::assertTrue($this->query->tags($view, $sort)->isSuccess());
                $statements = array_values(array_filter($this->db->prepared, static fn(string $sql): bool => str_contains($sql, 'FROM media_title_tags')));
                if ($statements === []) {
                    // The runner keeps its statements, and this sort has the statement of one before it.
                    continue;
                }
                self::assertCount(1, $statements);
                $plan = '';
                $rows = $this->db->query('EXPLAIN QUERY PLAN ' . $statements[0]);
                self::assertNotFalse($rows);
                while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
                    self::assertIsString($row['detail']);
                    $plan .= $row['detail'] . "\n";
                }
                self::assertMatchesRegularExpression('/(SCAN|SEARCH) media_title_tags/', $plan);
                if (str_contains($plan, 'SCAN media_title_tags')) {
                    $counting[$view][] = $sort;
                }
            }
        }

        self::assertSame([
            'all'      => ['assigned'],
            'local'    => ['assigned', 'when'],
            'archived' => ['assigned'],
        ], $counting);
    }

    public function testPanelViewsExcludeArchivedTagsAndKeepSearchSortAndPagination(): void
    {
        $this->write('UPDATE tags SET show_in_media_panel = 0 WHERE id IN (2, 3, 4)');
        $shown = $this->query->tags('panel:shown');
        self::assertTrue($shown->isSuccess(), $shown->getMessage());
        self::assertSame(1, $shown->getValue()->total);
        self::assertSame('Kids', $shown->getValue()->rows[0]->tag->label);

        $hidden = $this->query->tags('panel:hidden', 'titles', 'desc', '', 2, 1);
        self::assertTrue($hidden->isSuccess(), $hidden->getMessage());
        self::assertSame(2, $hidden->getValue()->total);
        self::assertSame('Netflix', $hidden->getValue()->rows[0]->tag->label);
        self::assertSame(1, $this->query->tags('panel:hidden', q: 'NETFLIX')->getValue()->total);
        self::assertSame(0, $this->query->tags('panel:shown', q: 'NETFLIX')->getValue()->total);
        self::assertTrue($this->query->tags('panel:invalid')->isFailure());
    }

    public function testTagPagesCanShowFiveHundredRowsButNeverGrowWithoutBound(): void
    {
        $values = [];
        for ($id = 5; $id <= 506; $id++) {
            $values[] = "({$id}, 'bulk-{$id}', 'Bulk {$id}', 'bulk {$id}', '" . self::NOW . "', '" . self::NOW . "')";
        }
        $this->write('INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES ' . implode(',', $values));

        $first = $this->query->tags('all', page: 1, per: 500)->getValue();
        self::assertSame(505, $first->total);
        self::assertSame(500, $first->per);
        self::assertCount(500, $first->rows);
        self::assertCount(5, $this->query->tags('all', page: 2, per: 500)->getValue()->rows);

        $bounded = $this->query->tags('all', per: 100000)->getValue();
        self::assertSame(500, $bounded->per);
        self::assertCount(500, $bounded->rows);
    }

    public function testAppViewsUseCatalogCountsPerConnectionAndPreviewSkipReasons(): void
    {
        $saved = $this->settings->save(1, [
            'mode' => 'review',
            'scope' => 'except',
            'filters' => [['field' => 'name', 'operator' => 'starts_with', 'value' => '-']],
        ]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertTrue($this->settings->save(2, ['mode' => 'review'])->isSuccess());

        $imported = $this->query->app(1);
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(4, $imported->getValue()->rows[0]->titleCount);
        self::assertSame('faraway', $imported->getValue()->rows[0]->remoteName);
        self::assertSame(1, $this->query->review()->getValue()->total);
        self::assertSame(9, $this->query->review()->getValue()->rows[0]->titleCount);

        $plex = $this->query->app(3);
        self::assertTrue($plex->isSuccess(), $plex->getMessage());
        self::assertSame(13, $plex->getValue()->rows[0]->titleCount);
        self::assertSame('NETFLIX', $plex->getValue()->rows[0]->remoteName);

        $preview = $this->engine->preview(1);
        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        $expected = [];
        foreach ($preview->getValue()->rowsOf(TagSyncRowKind::Skip) as $row) {
            $expected[$row->remoteKey] = [$row->skipReason?->value, $row->filterNumber, $row->filter?->toArray()];
        }
        $skipped = $this->query->app(1, 'skipped', 'tag', 'asc');
        self::assertTrue($skipped->isSuccess(), $skipped->getMessage());
        self::assertSame(2, $skipped->getValue()->total);
        foreach ($skipped->getValue()->rows as $row) {
            self::assertInstanceOf(TagViewRemoteRow::class, $row);
            self::assertSame($expected[$row->remoteKey], [$row->skipReason, $row->filterNumber, $row->filter]);
        }
        self::assertSame(3, $this->query->app(1, 'all')->getValue()->total);
        self::assertSame(1, $this->query->app(1, 'all', q: 'faraway')->getValue()->total);
    }

    /** A held link's row shows the name it was made on and carries the name the app shows now. */
    public function testAHeldLinkShowsItsKeptNameAndTheAppsNewOne(): void
    {
        $this->write("UPDATE mediamanager_tags SET name = 'decoy' WHERE connection_id = 1 AND remote_tag_id = '7'");

        $link = $this->query->tags('all', 'tag', 'asc')->getValue()->rows[0]->links[0];

        self::assertSame(['faraway', 'decoy', true], [$link->remoteName, $link->appName, $link->isHeld()]);
    }

    public function testATagLinkedOnlyOnADeletedConnectionIsLocal(): void
    {
        $this->write("UPDATE connections SET deleted_at = '" . self::NOW . "' WHERE id = 3");

        $local = $this->query->tags('local', 'tag', 'asc');

        self::assertTrue($local->isSuccess(), $local->getMessage());
        self::assertSame(['Local', 'Netflix'], array_map(
            static fn(TagViewTagRow $row): string => $row->tag->label,
            $local->getValue()->rows,
        ));
        self::assertSame([], $local->getValue()->rows[1]->links);
    }

    public function testRuleAndPolicyViewsArePagedSeparately(): void
    {
        $now = self::NOW;
        $this->write("INSERT INTO tag_definitions
            (kind, name, name_normalized, config_json, stats_json, created_at, updated_at) VALUES
            ('rule', 'Rule A', 'rule a', '{}', '{}', '{$now}', '{$now}'),
            ('rule', 'Rule B', 'rule b', '{}', '{}', '{$now}', '{$now}'),
            ('policy', 'Policy A', 'policy a', '{}', '{}', '{$now}', '{$now}')");

        $rules = $this->query->definitions('rules', per: 1, page: 2);
        self::assertTrue($rules->isSuccess(), $rules->getMessage());
        self::assertSame(2, $rules->getValue()->total);
        self::assertInstanceOf(TagViewDefinitionRow::class, $rules->getValue()->rows[0]);
        self::assertSame('Rule B', $rules->getValue()->rows[0]->name);
        self::assertSame(1, $this->query->definitions('policies')->getValue()->total);
    }

    /** A rule row carries the tags it assigns by label, its decoded rule, and sorts by its last run's titles. */
    public function testARuleRowCarriesItsTagsAndSortsByTheTitlesItsLastRunMatched(): void
    {
        $now = self::NOW;
        $this->write("INSERT INTO tag_definitions
            (id, kind, name, name_normalized, config_json, stats_json, created_at, updated_at) VALUES
            (20, 'rule', 'Few', 'few', '{\"assignment_mode\":\"maintain\"}', '{\"matches\":3}', '{$now}', '{$now}'),
            (21, 'rule', 'Many', 'many', '{}', '{\"matches\":40}', '{$now}', '{$now}'),
            (22, 'policy', 'Guard', 'guard', '{\"policy_type\":\"block_mutation\"}', '{}', '{$now}', '{$now}')");
        $this->write('INSERT INTO tag_definition_tags (definition_id, tag_id) VALUES (20, 4), (20, 1), (22, 2)');

        $rules = $this->query->definitions('rules', 'titles', 'desc');
        self::assertTrue($rules->isSuccess(), $rules->getMessage());
        self::assertSame(['Many', 'Few'], array_map(static fn(TagViewDefinitionRow $row): string => $row->name, $rules->getValue()->rows));
        $few = $rules->getValue()->rows[1];
        self::assertInstanceOf(TagViewDefinitionRow::class, $few);
        self::assertSame(['Kids', 'Netflix'], array_map(static fn($tag): string => $tag->label, $few->tags));
        self::assertSame([1, 4], $few->tagIds());
        self::assertNotNull($few->rule);
        self::assertSame('maintain', $few->rule->assignmentMode);
        self::assertSame(3, $few->rule->lastMatchCount);
        self::assertSame([], $rules->getValue()->rows[0]->tags);

        $policy = $this->query->definitions('policies')->getValue()->rows[0];
        self::assertInstanceOf(TagViewDefinitionRow::class, $policy);
        self::assertNull($policy->rule);
        self::assertSame('block_mutation', $policy->policyType);
        self::assertSame(['Local'], array_map(static fn($tag): string => $tag->label, $policy->tags));
    }

    public function testARulesSearchMatchesTheName(): void
    {
        $now = self::NOW;
        $this->write("INSERT INTO tag_definitions (kind, name, name_normalized, config_json, stats_json, created_at, updated_at) VALUES
            ('rule', 'Anime titles', 'anime titles', '{}', '{}', '{$now}', '{$now}'),
            ('rule', 'Kids films', 'kids films', '{}', '{}', '{$now}', '{$now}')");

        $found = $this->query->definitions('rules', q: 'anim');

        self::assertTrue($found->isSuccess(), $found->getMessage());
        self::assertSame(1, $found->getValue()->total);
        self::assertSame(['Anime titles'], array_map(static fn(TagViewDefinitionRow $row): string => $row->name, $found->getValue()->rows));
    }

    /** The dialogs' pickers get every tag by label, archived ones flagged, and each picker decides. */
    public function testThePickerTagsIncludeArchivedOnes(): void
    {
        $tags = $this->query->pickerTags();

        self::assertTrue($tags->isSuccess(), $tags->getMessage());
        self::assertSame(
            [['Kids', false], ['Local', false], ['Netflix', false], ['Old', true]],
            array_map(static fn($tag): array => [$tag->label, $tag->isArchived], $tags->getValue()),
        );
    }

    public function testOffConnectionStillShowsItsRememberedSkip(): void
    {
        $available = $this->query->app(2, 'all');
        self::assertTrue($available->isSuccess(), $available->getMessage());
        self::assertSame(1, $available->getValue()->total);
        self::assertSame('new', $available->getValue()->rows[0]->state);

        $now = self::NOW;
        $this->write("INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at)
            VALUES (2, '7', 'unlinked', '{$now}')");

        $skipped = $this->query->app(2, 'skipped');
        self::assertTrue($skipped->isSuccess(), $skipped->getMessage());
        self::assertSame(1, $skipped->getValue()->total);
        self::assertSame('unlinked', $skipped->getValue()->rows[0]->skipReason);
        self::assertSame(9, $skipped->getValue()->rows[0]->titleCount);
        self::assertSame(1, $this->query->app(2, 'all')->getValue()->total);
    }

    public function testUnlinkedViewListsSavedBlocksAcrossAppsWithoutAStoredTag(): void
    {
        $now = self::NOW;
        $this->write("INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at) VALUES
            (1, '8', 'unlinked', '{$now}'), (2, 'missing', 'unlinked', '{$now}'),
            (3, 'netflix', 'unlinked', '{$now}')");

        $page = $this->query->unlinked();
        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertSame(3, $page->getValue()->total);
        self::assertSame(['-rawr', 'missing', 'NETFLIX'], array_map(
            static fn(TagViewRemoteRow $row): string => $row->remoteName,
            $page->getValue()->rows,
        ));
        self::assertSame([2, 0, 13], array_map(
            static fn(TagViewRemoteRow $row): int => $row->titleCount,
            $page->getValue()->rows,
        ));
        self::assertSame(1, $this->query->unlinked(q: 'sonarr b')->getValue()->total);
        self::assertSame('NETFLIX', $this->query->unlinked(sort: 'titles', dir: 'desc', page: 1, per: 1)->getValue()->rows[0]->remoteName);
    }

    public function testAnAppViewCountsEachStateAndDatesItsSkips(): void
    {
        self::assertTrue($this->settings->save(1, [
            'mode' => 'automatic',
            'scope' => 'except',
            'filters' => [['field' => 'name', 'operator' => 'starts_with', 'value' => '-']],
        ])->isSuccess());
        $this->write("UPDATE tags SET color = 'style-teal', icon = 'fa-solid fa-star' WHERE id = 1");
        $this->write("UPDATE tag_remote_skips SET created_at = '2026-09-20 10:00:00'");

        foreach (['imported', 'skipped', 'all'] as $state) {
            $page = $this->query->app(1, $state);
            self::assertTrue($page->isSuccess(), $page->getMessage());
            self::assertSame(['imported' => 1, 'skipped' => 2, 'all' => 3], $page->getValue()->counts, $state);
        }
        $imported = $this->query->app(1)->getValue()->rows[0];
        self::assertSame(['style-teal', 'fa-solid fa-star'], [$imported->tagColor, $imported->tagIcon]);
        $skipped = $this->query->app(1, 'skipped', 'remote', 'asc')->getValue()->rows;
        self::assertSame(['-rawr', 'Lost'], array_map(static fn(TagViewRemoteRow $row): string => $row->remoteName, $skipped));
        self::assertSame([null, '2026-09-20 10:00:00'], array_map(static fn(TagViewRemoteRow $row): ?string => $row->skippedAt, $skipped));
        self::assertSame(['import', 'restore'], array_map(static fn(TagViewRemoteRow $row): ?string => $row->skipAction(), $skipped));
        // Sonarr B's tag 7 shares the id and none of this: its own counts stay its own.
        self::assertSame(['imported' => 0, 'skipped' => 0, 'all' => 1], $this->query->app(2)->getValue()->counts);
    }

    public function testImportedStillListsWhenThePreviewFails(): void
    {
        // The plan reads the former links for its name index, and the Imported rows do not.
        $this->write('DROP TABLE tag_former_links');

        $imported = $this->query->app(1);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(['imported' => 1], $imported->getValue()->counts);
        self::assertSame('faraway', $imported->getValue()->rows[0]->remoteName);
        self::assertTrue($this->query->app(1, 'skipped')->isFailure());
    }

    public function testReviewCountsEachConnectionFiltersToOneAndListsAFailingOne(): void
    {
        $this->write("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count)
            VALUES (2, 'sonarr', '8', 'local', 3)");
        self::assertTrue($this->settings->save(1, ['mode' => 'review'])->isSuccess());
        self::assertTrue($this->settings->save(2, ['mode' => 'review'])->isSuccess());
        self::assertTrue($this->settings->save(3, ['mode' => 'review'])->isSuccess());
        $this->write("UPDATE tags SET color = 'style-rose' WHERE id = 2");
        $this->write('DROP TABLE mediaserver_labels');

        $all = $this->query->review();
        self::assertTrue($all->isSuccess(), $all->getMessage());
        self::assertSame(['all' => 3, 'app:1' => 1, 'app:2' => 2], $all->getValue()->counts);
        self::assertSame(3, $all->getValue()->total);
        self::assertCount(1, $all->getValue()->failures);
        self::assertSame(['error', 'Plex'], [$all->getValue()->failures[0]->state, $all->getValue()->failures[0]->connectionName]);
        self::assertNotNull($all->getValue()->failures[0]->error);
        // Sonarr B's local lands on the unlinked tag Local here, and carries its color into Becomes.
        $local = array_values(array_filter($all->getValue()->rows, static fn(TagViewRemoteRow $row): bool => $row->remoteName === 'local'))[0];
        self::assertSame([2, 'label', 'style-rose'], [$local->tagId, $local->resolution, $local->tagColor]);

        $one = $this->query->review(connectionId: 2);
        self::assertTrue($one->isSuccess(), $one->getMessage());
        self::assertSame(['Other', 'local'], array_map(static fn(TagViewRemoteRow $row): string => $row->remoteName, $one->getValue()->rows));
        self::assertSame(['all' => 3, 'app:1' => 1, 'app:2' => 2], $one->getValue()->counts);
        self::assertSame([], $one->getValue()->failures);
    }

    /** Unlinking leaves the titles their tags (decision 4 A), so the Unlink dialog names the link and counts nothing. */
    public function testImportedLinkNamesTheLinkTheUnlinkDialogShows(): void
    {
        $link = $this->query->importedLink(1, '7');
        self::assertTrue($link->isSuccess(), $link->getMessage());
        self::assertSame('faraway', $link->getValue()->remoteName);

        self::assertSame('This connection tag is not linked.', $this->query->importedLink(2, '7')->getMessage());
        // A Plex link keys by the label name without case, and shows the catalog's spelling.
        self::assertSame('NETFLIX', $this->query->importedLink(3, 'netflix')->getValue()->remoteName);
    }

    /** Empty catalogs still return a page with the requested pagination. */
    public function testNoTagsReturnsAnEmptyPageAndPicker(): void
    {
        $this->write('DELETE FROM media_title_tags; DELETE FROM tag_mappings; DELETE FROM tags');
        $page = $this->query->tags('all', page: 3, per: 7);
        $picker = $this->query->pickerTags();
        self::assertSame([true, [[], 0, 3, 7], true, []], [
            $page->isSuccess(), $page->isSuccess() ? [
                $page->getValue()->rows, $page->getValue()->total,
                $page->getValue()->page, $page->getValue()->per,
            ] : null,
            $picker->isSuccess(), $picker->isSuccess() ? $picker->getValue() : null,
        ]);
    }

    /** Title tags keep their assignment counts after the title's only file is deleted. */
    public function testADeletedFileDoesNotRemoveItsTitlesTag(): void
    {
        $this->write("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at)
            VALUES (501, 102, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->write("INSERT INTO media_files
            (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (501, 501, '/two/movie.mkv', 'movie.mkv', 'mkv', 100, 0, '" . self::NOW . "')");
        $this->write("UPDATE media_files SET deleted_at = '" . self::NOW . "' WHERE id = 501");
        $page = $this->query->tags('all', q: 'lOcAl');
        self::assertSame([true, 1, [['Local', 2, 1, 1]]], [
            $page->isSuccess(), $page->isSuccess() ? $page->getValue()->total : null,
            $page->isSuccess() ? array_map(static fn(TagViewTagRow $row): array => [
                $row->tag->label, $row->titleCount, $row->manualAssignmentCount, $row->ruleAssignmentCount,
            ], $page->getValue()->rows) : null,
        ]);
    }

    /** A denied read returns a database failure without poisoning the next request. */
    #[\PHPUnit\Framework\Attributes\DataProvider('deniedReads')]
    public function testDatabaseReadFailuresPropagateAndTheNextReadRecovers(string $method, string $table, ?string $column): void
    {
        $now = self::NOW;
        $this->write("INSERT INTO tag_definitions (id, kind, name, name_normalized, config_json, stats_json, created_at, updated_at)
            VALUES (50, 'rule', 'Rule', 'rule', '{}', '{}', '{$now}', '{$now}')");
        $this->db->setAuthorizer(static fn(int $action, ?string $readTable, ?string $readColumn): int
            => $action === \SQLite3::READ && $readTable === $table && ($column === null || $readColumn === $column)
                ? \SQLite3::DENY : \SQLite3::OK);
        try {
            $result = match ($method) {
                'tags' => $this->query->tags('all'),
                'definitions' => $this->query->definitions('rules'),
                'app' => $this->query->app(1),
                'importedLink' => $this->query->importedLink(1, '7'),
                'unlinked' => $this->query->unlinked(),
                'linkableTags' => $this->query->linkableTags(),
                default => $this->query->pickerTags(),
            };
        } finally {
            $this->db->setAuthorizer(null);
        }
        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame(\App\Core\Models\ResultSubtype::DatabaseFailure, $result->getSubtype());
        $recovered = $this->query->tags('all');
        self::assertTrue($recovered->isSuccess(), $recovered->getMessage());
        self::assertSame(3, $recovered->getValue()->total);
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function deniedReads(): iterable
    {
        yield 'tag count' => ['tags', 'tags', null];
        yield 'tag rows' => ['tags', 'tags', 'label'];
        yield 'tag links' => ['tags', 'tag_mappings', 'remote_key'];
        yield 'definition count' => ['definitions', 'tag_definitions', null];
        yield 'definition rows' => ['definitions', 'tag_definitions', 'name'];
        yield 'definition tags' => ['definitions', 'tag_definition_tags', null];
        yield 'connection imported rows' => ['app', 'tag_mappings', null];
        yield 'imported link' => ['importedLink', 'tag_mappings', null];
        yield 'unlinked rows' => ['unlinked', 'tag_remote_skips', null];
        yield 'linkable tags' => ['linkableTags', 'tags', null];
        yield 'picker tags' => ['pickerTags', 'tags', null];
    }

    /** Invalid views fail while valid searches clamp nonpositive page parameters. */
    public function testInvalidViewsAndNonpositivePaginationHaveExplicitOutcomes(): void
    {
        foreach (['group', 'group:0', 'group:-1', 'group:bad', 'unknown'] as $view) {
            $result = $this->query->tags($view);
            self::assertTrue($result->isFailure(), $view);
            self::assertSame(\App\Core\Models\ResultSubtype::InvalidArgumentFailure, $result->getSubtype());
        }
        self::assertTrue($this->query->definitions('unknown')->isFailure());
        self::assertTrue($this->query->app(1, 'unknown')->isFailure());
        $page = $this->query->tags('all', q: ' Local ', dir: 'ASC', page: 0, per: 0);
        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertSame([1, 1, 1, 'Local'], [$page->getValue()->page, $page->getValue()->per, $page->getValue()->total, $page->getValue()->rows[0]->tag->label]);
        $remote = $this->query->app(1, 'all', q: ' faraway ', page: -1, per: -1);
        self::assertTrue($remote->isSuccess(), $remote->getMessage());
        self::assertSame([1, 1, 1, 'faraway'], [$remote->getValue()->page, $remote->getValue()->per, $remote->getValue()->total, $remote->getValue()->rows[0]->remoteName]);
    }

    /**
     * The tags of a view in one order, each with its ID and its counts, from one statement that counts
     * the titles of every tag before it sorts them.
     *
     * @return list<array{int, int, int, int}>
     */
    private function tagsByCountingEveryTag(string $view, string $sort, string $dir, string $q): array
    {
        $titles = '(SELECT COUNT(*) FROM media_title_tags x WHERE x.tag_id = t.id)';
        $rules = "(SELECT COUNT(*) FROM media_title_tags x WHERE x.tag_id = t.id AND x.source_kind = 'rule')";
        $persons = "(SELECT COUNT(*) FROM media_title_tags x WHERE x.tag_id = t.id AND x.source_kind = 'person')";
        $where = match ($view) {
            'archived'    => 't.is_archived = 1',
            'local'       => 't.is_archived = 0 AND t.id NOT IN (SELECT tag_id FROM tag_mappings WHERE tag_id IS NOT NULL)',
            'group:1'     => 't.is_archived = 0 AND t.group_id = 1',
            'ungrouped'   => 't.is_archived = 0 AND t.group_id IS NULL',
            'panel:shown' => 't.is_archived = 0 AND t.show_in_media_panel = 1',
            default       => 't.is_archived = 0',
        };
        if ($q !== '') {
            $where .= " AND (t.label LIKE '%{$q}%' OR t.id IN (SELECT tag_id FROM tag_mappings WHERE remote_name LIKE '%{$q}%'))";
        }
        $order = match (true) {
            $sort === 'tag' => 't.label_normalized',
            $sort === 'linked' => '(SELECT MIN(remote_name COLLATE NOCASE) FROM tag_mappings m WHERE m.tag_id = t.id) COLLATE NOCASE',
            $sort === 'group' => in_array($view, ['all', 'local', 'panel:shown'], true) ? '(SELECT name FROM tag_groups g WHERE g.id = t.group_id) COLLATE NOCASE' : 't.label_normalized',
            $sort === 'assigned' && $view === 'local' => $rules,
            $sort === 'assigned', $view !== 'archived' => $titles,
            $sort === 'why' => 't.archive_kind',
            default => 't.archived_at',
        };
        $rows = $this->db->query("SELECT t.id, {$titles} AS titles, {$persons} AS persons, {$rules} AS rules FROM tags t WHERE {$where} ORDER BY {$order} {$dir}, t.label_normalized, t.id");
        self::assertNotFalse($rows);
        $tags = [];
        while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            self::assertIsInt($row['id']);
            self::assertIsInt($row['titles']);
            self::assertIsInt($row['persons']);
            self::assertIsInt($row['rules']);
            $tags[] = [$row['id'], $row['titles'], $row['persons'], $row['rules']];
        }

        return $tags;
    }

    private function write(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
