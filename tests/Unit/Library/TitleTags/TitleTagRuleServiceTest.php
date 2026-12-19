<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\Models\TitleTagRule;
use App\Library\TitleTags\State\TitleTagSends;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Library\TitleTags\TitleTagConfigurationTransfer;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\Library\TitleTags\TitleTagPolicyService;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagRuleService;
use App\Library\TitleTags\TitleTagRunEffect;
use App\Library\TitleTags\TitleTagService;
use App\Library\TitleTags\TitleTagTaskScope;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\MediaTableTitleTagRuleMatcher;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaServerGroupVisibility;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\InMemoryTitleTagPinStore;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\RemoteTagPushFixture;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\TitleTagConfigurationTransferFixture;
use Tests\Support\TitleTagPolicyFixture;
use Tests\Support\TitleTagStackFactory;

/** End-to-end rule persistence, matching, provenance, safety, and cycle coverage. */
final class TitleTagRuleServiceTest extends TestCase
{
    use ProvidesDefaultExtensionGroups;

    private SqliteConnection $db;
    private TitleTagSends $owedPushes;

    private TitleTagStackFactory $stack;


    private TitleTagService $tags;
    private TitleTagRuleService $rules;
    private TitleTagRuleRepository $ruleRepository;
    private MainDatabase $mainDatabase;
    private LoggerInterface $logger;
    private SqliteRunnerFactory $runnerFactory;
    private MediaWriteTransaction $transaction;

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
        $this->mainDatabase = $mainDatabase;
        $this->logger = $logger;
        $this->runnerFactory = $factory;
        (new CurrentSchema(
            $mainDatabase,
            new SchemaDdlOperations($mainDatabase, $logger),
        ))->create();

        $tagRepository = new TitleTagRepository($mainDatabase, $logger, $factory);
        $transaction = new MediaWriteTransaction(
            $mainDatabase,
            $logger,
            $factory,
        );
        $this->transaction = $transaction;
        $this->stack = new TitleTagStackFactory($mainDatabase, $logger, $factory, $transaction);
        $assignmentRepository = new TitleTagAssignmentRepository($mainDatabase, $logger, $factory, $this->stack->changes);
        $presets = new UiPresetRepository(
            $mainDatabase,
            $logger,
            new ResultHandler($logger),
            $factory,
        );
        $this->owedPushes = $this->stack->sends;
        $this->tags = $this->stack->tagService($tagRepository, $assignmentRepository, $presets, new InMemoryTitleTagPinStore());
        $servarrLookups = self::createStub(MediaManagerLookupRepository::class);
        $servarrLookups->method('loadTagMapsByType')->willReturn(Result::successWithArray([]));
        $servarrLookups->method('loadCustomFormatMapsByType')->willReturn(Result::successWithArray([]));
        $servarrLookups->method('loadConnectionTypeMap')->willReturn(Result::successWithArray([]));
        $resolver = new MediaFilterRuleResolver(
            $servarrLookups,
            $logger,
            $this->extensionGroups(),
            new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
            $tagRepository,
        );
        $matcher = new MediaTableTitleTagRuleMatcher(
            $mainDatabase,
            $logger,
            $factory,
            new MediaTableQueryBuilder(new FilterConditionBuilder()),
            $resolver,
            FixedLibraryRegistry::of([
                new Library('work', 'work', '', [new LibraryPath('/work', 'unknown', 1, null, false)], LibraryKind::WorkFolder),
            ]),
        );
        $this->ruleRepository = new TitleTagRuleRepository($mainDatabase, $logger, $factory, resultHandler: new \App\Core\Utils\ResultHandler($logger), );
        $this->rules = new TitleTagRuleService(
            $this->ruleRepository,
            $tagRepository,
            $matcher,
            $transaction,
            $this->stack->changes,
            $this->extensionGroups(),
        );

        $this->seedTitle(1, 'movie', [[10, 100, '/media/Movie.mkv']]);
        $this->seedTitle(2, 'episode', [
            [20, 200, '/media/Show/S01E01.mkv'],
            [21, 201, '/media/Show/S01E02.avi'],
        ]);
        $this->seedTitle(3, 'movie', [[30, 300, '/media/Unknown.mkv']]);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testSavingQueuesInsteadOfRunningAndAddOnlyNeverRemoves(): void
    {
        $tag = $this->createTag('Movies');
        $saved = $this->saveRule('Movie rule', [$tag->id], 'add_only', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);
        self::assertSame(0, $this->countAssignments($saved->id));
        self::assertSame(1, $this->queueCount($saved->id));

        $preview = $this->rules->preview($saved->id);
        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame([1, 3], $preview->getValue()->matchingTitleIds);
        self::assertSame([1, 3], $preview->getValue()->assignmentTitleIdsToAdd);

        $run = $this->rules->run($saved->id);
        self::assertTrue($run->isSuccess(), $run->getMessage());
        self::assertSame(2, $this->countAssignments($saved->id));
        self::assertTrue($this->db->exec("UPDATE media_titles SET kind = 'episode' WHERE id = 1"));
        $rerun = $this->rules->run($saved->id);
        self::assertTrue($rerun->isSuccess(), $rerun->getMessage());
        self::assertSame(2, $this->countAssignments($saved->id), 'Add-only retains old matches.');
    }

    /** The run's message is the notice the rules pane shows, so it counts in words a person reads. */
    public function testARunSaysWhatItAddedAndRemoved(): void
    {
        $tag = $this->createTag('Movies');
        $saved = $this->saveRule('Movie rule', [$tag->id], 'maintain', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);

        $first = $this->rules->run($saved->id);
        $again = $this->rules->run($saved->id);
        self::assertTrue($this->db->exec("UPDATE media_titles SET kind = 'episode' WHERE id = 1"));
        $shrunk = $this->rules->run($saved->id);

        self::assertTrue($first->isSuccess() && $again->isSuccess() && $shrunk->isSuccess());
        self::assertSame('The rule turned 2 tags on and no tags off.', $first->getMessage());
        self::assertSame('The rule turned no tags on and no tags off.', $again->getMessage());
        self::assertSame('The rule turned no tags on and 1 tag off.', $shrunk->getMessage());
        self::assertSame(LogLevel::Info, $first->getLogLevel());
        self::assertSame(LogLevel::Debug, $again->getLogLevel());
        self::assertSame(LogLevel::Info, $shrunk->getLogLevel());
    }

    /** The On switch saves through save(), so a rule keeps its outputs and turning it on queues it again. */
    public function testTheOnSwitchKeepsTheRuleAndQueuesItOnlyWhenTurnedOn(): void
    {
        $tag = $this->createTag('Movies');
        $saved = $this->saveRule('Movie rule', [$tag->id], 'maintain', 'every_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);
        self::assertTrue($this->db->exec("DELETE FROM tag_definition_titles WHERE kind = 'queued'"));

        $off = $this->rules->setEnabled($saved->id, false);
        self::assertTrue($off->isSuccess(), $off->getMessage());
        self::assertSame('Movie rule is off.', $off->getMessage());
        self::assertFalse($off->getValue()->enabled);
        self::assertSame(0, $this->queueCount($saved->id));

        $on = $this->rules->setEnabled($saved->id, true);
        self::assertTrue($on->isSuccess(), $on->getMessage());
        self::assertSame(NameMark::fromStars('Movie rule is on. The next *Sync Title Tags* run applies it.'), $on->getMessage());
        self::assertSame(1, $this->queueCount($saved->id));
        self::assertSame([$tag->id], $on->getValue()->tagIds);
        self::assertSame('maintain', $on->getValue()->assignmentMode);
        self::assertSame('every_file', $on->getValue()->fileMatchMode);
        self::assertSame($saved->conditions, $on->getValue()->conditions);
    }

    /**
     * A tag archived after its rule was saved stays on the rule through an edit and the On
     * switch, gives no title anything while it is archived, and comes back to work with the
     * rest of the rule when it is restored.
     */
    public function testAnArchivedOutputTagStaysOnItsRuleAndAddsNothingUntilRestored(): void
    {
        $movies = $this->createTag('Movies');
        $kept = $this->createTag('Kept');
        $saved = $this->saveRule('Movie rule', [$movies->id, $kept->id], 'maintain', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);
        self::assertTrue($this->tags->setArchived($movies->id, true)->isSuccess());

        $edited = $this->rules->save($saved->id, 'Movie rule', true, 'maintain', 'any_file', '', $saved->conditions, [$movies->id, $kept->id]);
        self::assertTrue($edited->isSuccess(), $edited->getMessage());
        self::assertSame([$movies->id, $kept->id], $edited->getValue()->tagIds, 'An edit keeps the archived tag.');
        self::assertTrue($this->rules->setEnabled($saved->id, false)->isSuccess());
        $on = $this->rules->setEnabled($saved->id, true);
        self::assertTrue($on->isSuccess(), $on->getMessage());
        self::assertSame([$movies->id, $kept->id], $on->getValue()->tagIds, 'The On switch keeps the archived tag.');

        $run = $this->rules->run($saved->id);
        self::assertTrue($run->isSuccess(), $run->getMessage());
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM media_title_tags WHERE tag_id = {$movies->id}"), 'An archived tag is given to no title.');
        self::assertSame(2, (int) $this->db->querySingle("SELECT COUNT(*) FROM media_title_tags WHERE tag_id = {$kept->id}"));

        self::assertTrue($this->db->exec("DELETE FROM tag_definition_titles WHERE kind = 'queued'"));
        self::assertTrue($this->tags->setArchived($movies->id, false)->isSuccess());
        self::assertSame(1, $this->queueCount($saved->id), 'Restoring the tag queues its rule over every title.');
        $restored = $this->rules->run($saved->id);
        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(2, (int) $this->db->querySingle("SELECT COUNT(*) FROM media_title_tags WHERE tag_id = {$movies->id}"));
    }

    /** A save never makes a tag that is archived now into a new output of a rule. */
    public function testASaveAddsNoArchivedTagTheRuleDidNotHold(): void
    {
        $movies = $this->createTag('Movies');
        $archived = $this->createTag('Archived');
        self::assertTrue($this->tags->setArchived($archived->id, true)->isSuccess());
        $saved = $this->saveRule('Movie rule', [$movies->id, $archived->id], 'add_only', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);

        self::assertSame([$movies->id], $saved->tagIds);
    }

    /** A rule condition keeps its track position, so a tag rule can name the first audio track. */
    public function testASavedConditionKeepsItsTrackPosition(): void
    {
        $tag = $this->createTag('Japanese first');
        $saved = $this->saveRule('Japanese first audio', [$tag->id], 'maintain', 'any_file', [
            ['track' => 1] + $this->condition('audio', 'language_normalized', 'eq', ['ja']),
            ['track' => 2] + $this->condition('title', 'kind', 'eq', ['movie']),
        ]);

        self::assertSame(1, $saved->conditions[0]['track'] ?? null);
        self::assertArrayNotHasKey('track', $saved->conditions[1]);
    }

    /**
     * Tag rule conditions compile through the filter's code, so Any checks each rule against
     * every track and Same ties the rules to one track. Title 1's file has an English AAC
     * track and a Japanese FLAC track, title 2 has English and Japanese in separate files,
     * and title 3 has one English AAC track.
     */
    public function testConditionsOnAnyTrackCheckEachTrackAndSameConditionsShareOne(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO mediainfo_audio_tracks (media_file_id, stream_kind_order, language_normalized, format) VALUES
                (100, 0, 'en', 'AAC'), (100, 1, 'ja', 'FLAC'),
                (200, 0, 'en', 'FLAC'), (201, 0, 'ja', 'AAC'),
                (300, 0, 'en', 'AAC')",
        ));

        $bothLanguages = $this->rules->previewConditions([
            ['id' => 'en'] + $this->condition('audio', 'language_normalized', 'eq', ['en']),
            ['id' => 'ja'] + $this->condition('audio', 'language_normalized', 'eq', ['ja']),
        ], 'any_file');
        self::assertTrue($bothLanguages->isSuccess(), $bothLanguages->getMessage());
        self::assertSame([1], $bothLanguages->getValue()->matchingTitleIds);

        $englishAac = $this->rules->previewConditions([
            ['track' => 'same'] + $this->condition('audio', 'language_normalized', 'eq', ['en']),
            ['track' => 'same'] + $this->condition('audio', 'format', 'eq', ['AAC']),
        ], 'any_file');
        self::assertTrue($englishAac->isSuccess(), $englishAac->getMessage());
        self::assertSame([1, 3], $englishAac->getValue()->matchingTitleIds);
    }

    public function testTheOnSwitchOfAMissingRuleIsRefused(): void
    {
        $result = $this->rules->setEnabled(999, true);

        self::assertTrue($result->isFailure());
        self::assertSame('The rule no longer exists.', $result->getMessage());
    }

    public function testMaintainRemovesOnlyItsOwnAssignmentAndPreservesManual(): void
    {
        $tag = $this->createTag('Maintain');
        $saved = $this->saveRule('Maintain movies', [$tag->id], 'maintain', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);
        // A person turned the tag on for title 1 before the rule ran, so the rule's run finds it
        // on and the tag stays the person's.
        self::assertTrue($this->tags->saveForTitle(1, [$tag->id])->isSuccess());
        self::assertTrue($this->rules->run($saved->id)->isSuccess());
        self::assertTrue($this->db->exec("UPDATE media_titles SET kind = 'episode' WHERE id = 1"));

        $run = $this->rules->run($saved->id);

        self::assertTrue($run->isSuccess(), $run->getMessage());
        self::assertSame(
            0,
            (int) $this->db->querySingle(
                "SELECT COUNT(*) FROM media_title_tags
                  WHERE media_title_id = 1 AND source_kind = 'rule'",
            ),
        );
        self::assertSame(
            1,
            (int) $this->db->querySingle(
                "SELECT COUNT(*) FROM media_title_tags
                  WHERE media_title_id = 1 AND source_kind = 'person'",
            ),
        );
    }

    public function testUnknownDoesNotRemoveMaintainAssignment(): void
    {
        $tag = $this->createTag('Plex');
        $saved = $this->saveRule('Plex linked', [$tag->id], 'maintain', 'any_file', [
            $this->condition('plex_title', 'title', 'contains', ['Movie']),
        ]);
        $now = '2026-07-29 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, created_at, updated_at)
             VALUES (1, 'plex-test', 'Plex', 'plex', 1, '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_titles
                (media_title_id, connection_id, service, remote_id, title, created_at, updated_at)
             VALUES (1, 1, 'plex', 10, 'Movie', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->rules->run($saved->id, [1])->isSuccess());
        self::assertSame(1, $this->countAssignments($saved->id));
        self::assertTrue($this->db->exec('DELETE FROM mediaserver_titles WHERE media_title_id = 1'));

        $preview = $this->rules->preview($saved->id, [1]);
        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame([1], $preview->getValue()->unknownTitleIds);
        self::assertSame([], $preview->getValue()->assignmentTitleIdsToRemove);
        self::assertTrue($this->rules->run($saved->id, [1])->isSuccess());
        self::assertSame(1, $this->countAssignments($saved->id));
    }

    public function testExclusionPreventsReapplication(): void
    {
        $tag = $this->createTag('Excluded');
        $saved = $this->saveRule('Movies', [$tag->id], 'maintain', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);
        self::assertTrue($this->rules->setExclusion($saved->id, 1, true, 'User choice')->isSuccess());

        $preview = $this->rules->preview($saved->id);
        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertContains(1, $preview->getValue()->excludedTitleIds);
        self::assertNotContains(1, $preview->getValue()->matchingTitleIds);
        self::assertTrue($this->rules->run($saved->id)->isSuccess());
        self::assertSame(
            0,
            (int) $this->db->querySingle(
                "SELECT COUNT(*) FROM media_title_tags
                  WHERE media_title_id = 1 AND source_kind = 'rule'",
            ),
        );
    }

    public function testAnyEveryAndNoFileModesPinMixedTitleSemantics(): void
    {
        $tagAny = $this->createTag('Any MKV');
        $any = $this->saveRule('Any MKV', [$tagAny->id], 'add_only', 'any_file', [
            $this->condition('file', 'file_extension', 'eq', ['mkv']),
        ]);
        self::assertSame([1, 2, 3], $this->rules->preview($any->id)->getValue()->matchingTitleIds);

        $tagEvery = $this->createTag('Every MKV');
        $every = $this->saveRule('Every MKV', [$tagEvery->id], 'add_only', 'every_file', [
            $this->condition('file', 'file_extension', 'eq', ['mkv']),
        ]);
        self::assertSame([1, 3], $this->rules->preview($every->id)->getValue()->matchingTitleIds);

        $tagNone = $this->createTag('No AVI');
        $none = $this->saveRule('No AVI', [$tagNone->id], 'add_only', 'no_file', [
            $this->condition('file', 'file_extension', 'eq', ['avi']),
        ]);
        self::assertSame([1, 3], $this->rules->preview($none->id)->getValue()->matchingTitleIds);
    }

    /**
     * A condition on a service with no connection matches nothing in every mode, so no title gets
     * the tag through it and none loses one. What no file matches is every title's answer where
     * the condition finds no file, so that mode answers no title.
     */
    public function testAConditionOnAServiceWithNoConnectionTagsNoTitle(): void
    {
        foreach (['eq', 'neq', 'is_null', 'is_not_null'] as $operator) {
            foreach (['any_file', 'every_file', 'no_file'] as $mode) {
                $rule = $this->saveRule("{$operator} {$mode}", [$this->createTag("{$operator} {$mode}")->id], 'maintain', $mode, [
                    $this->condition('themoviedb_title', 'title', $operator, ['Alien']),
                ]);
                $preview = $this->rules->preview($rule->id)->getValue();

                self::assertSame([[], [], [1, 2, 3], ['TMDB is not connected']], [
                    $preview->matchingTitleIds, $preview->nonMatchingTitleIds, $preview->unknownTitleIds, $preview->unknownReasons,
                ], "{$operator} {$mode}");
            }
        }
        $either = [['connector' => 'or'] + $this->condition('themoviedb_title', 'title', 'is_null', []), $this->condition('file', 'file_extension', 'eq', ['mkv'])];
        $expected = ['any_file' => [1, 2, 3], 'every_file' => [1, 3], 'no_file' => []];
        foreach ($expected as $mode => $titles) {
            $rule = $this->saveRule("Either {$mode}", [$this->createTag("Either {$mode}")->id], 'maintain', $mode, $either);
            self::assertSame($titles, $this->rules->preview($rule->id)->getValue()->matchingTitleIds, $mode);
            self::assertSame([], $this->rules->preview($rule->id)->getValue()->nonMatchingTitleIds, $mode);
        }
    }

    /**
     * A condition that cannot be read tags no title in any mode, and no title loses the tag. In the
     * mode for titles no file of which matches, so does a condition some of whose values can be
     * read, and such a condition takes no tag away in the others.
     */
    public function testAConditionThatCannotBeReadTagsNoTitle(): void
    {
        foreach (['any_file', 'every_file', 'no_file'] as $mode) {
            $rule = $this->saveRule("Broken {$mode}", [$this->createTag("Broken {$mode}")->id], 'maintain', $mode, [
                $this->condition('file', 'file_extension', 'eq', ['avi']),
                $this->condition('file', 'file_size', 'neq', ['garbage']),
            ]);
            $preview = $this->rules->preview($rule->id)->getValue();
            self::assertSame([[], [], [1, 2, 3], ['The condition File Size ≠ “garbage” cannot be read, because “garbage” is not a size']], [
                $preview->matchingTitleIds, $preview->nonMatchingTitleIds, $preview->unknownTitleIds, $preview->unknownReasons,
            ], $mode);

            $partly = $this->saveRule("Partly {$mode}", [$this->createTag("Partly {$mode}")->id], 'maintain', $mode, [
                $this->condition('file', 'file_extension', 'eq', ['avi', '@nope']),
            ]);
            $preview = $this->rules->preview($partly->id)->getValue();
            self::assertSame([$mode === 'any_file' ? [2] : [], []], [$preview->matchingTitleIds, $preview->nonMatchingTitleIds], $mode);
            self::assertSame(['The condition File Extension = “avi” is read in part, because “@nope” is not an extension group'], $preview->unknownReasons);
        }

        // A rule an earlier version stored names a field this one does not have.
        $stored = $this->saveRule('Stored', [$this->createTag('Stored')->id], 'maintain', 'no_file', [$this->condition('file', 'file_extension', 'eq', ['avi'])]);
        $this->db->exec("UPDATE tag_definitions SET config_json = json_set(config_json, '$.conditions[0].field', 'gone') WHERE id = {$stored->id}");
        $preview = $this->rules->preview($stored->id)->getValue();
        self::assertSame([[], [], [1, 2, 3]], [$preview->matchingTitleIds, $preview->nonMatchingTitleIds, $preview->unknownTitleIds]);

        // A rule whose extensions name a group someone deleted after the save leaves every title
        // undecided, and the reason sends the person to the extensions in the rule's sentence.
        $orphan = $this->saveRule('Orphan', [$this->createTag('Orphan')->id], 'maintain', 'any_file', [$this->condition('file', 'file_extension', 'eq', ['avi'])]);
        $this->db->exec("UPDATE tag_definitions SET config_json = json_set(config_json, '$.file_extensions', '@gone') WHERE id = {$orphan->id}");
        $preview = $this->rules->preview($orphan->id)->getValue();
        self::assertSame([[], [], [1, 2, 3]], [$preview->matchingTitleIds, $preview->nonMatchingTitleIds, $preview->unknownTitleIds]);
        self::assertSame(['The extensions in the rule\'s sentence name @gone, and Tabularr has no extension group by that name'], $preview->unknownReasons);

        // Every File Matches cannot say that every file matches either, because the group's files are unknown.
        $this->db->exec("UPDATE tag_definitions SET config_json = json_set(config_json, '$.file_match_mode', 'every_file', '$.file_extensions', 'avi, @gone') WHERE id = {$orphan->id}");
        $preview = $this->rules->preview($orphan->id)->getValue();
        self::assertSame([[], [], [1, 2, 3]], [$preview->matchingTitleIds, $preview->nonMatchingTitleIds, $preview->unknownTitleIds]);
    }

    /** A stored condition with no value tags no title, and its OR group's neighbors still match. */
    public function testAConditionWithNoValueTagsNoTitle(): void
    {
        $avi = $this->condition('file', 'file_extension', 'eq', ['avi']);
        $valueless = $this->condition('file', 'file_size', 'gt', []);
        foreach (['any_file', 'every_file', 'no_file'] as $mode) {
            foreach (['alone' => [$valueless], 'in an AND' => [$avi, $valueless]] as $where => $conditions) {
                $rule = $this->saveRule("{$mode} {$where}", [$this->createTag("{$mode} {$where}")->id], 'maintain', $mode, $conditions);
                $preview = $this->rules->preview($rule->id)->getValue();
                self::assertSame([[], [], [1, 2, 3], ['The condition File Size > cannot be read, because it has no value']], [
                    $preview->matchingTitleIds, $preview->nonMatchingTitleIds, $preview->unknownTitleIds, $preview->unknownReasons,
                ], "{$mode}, {$where}");
            }
        }
        $or = $this->saveRule('Either', [$this->createTag('Either')->id], 'maintain', 'any_file', [['connector' => 'or'] + $valueless, $avi]);
        $preview = $this->rules->preview($or->id)->getValue();
        self::assertSame([[2], [], [1, 3]], [$preview->matchingTitleIds, $preview->nonMatchingTitleIds, $preview->unknownTitleIds]);

        // The rule can still be turned off and on.
        self::assertTrue($this->rules->setEnabled($or->id, false)->isSuccess());
        self::assertTrue($this->rules->setEnabled($or->id, true)->isSuccess());
    }

    /** A preview of a rule somebody is still building leaves out a condition with no value. */
    public function testAPreviewLeavesOutAConditionWithNoValueYet(): void
    {
        $avi = $this->condition('file', 'file_extension', 'eq', ['avi']);
        $mkv = $this->condition('file', 'file_extension', 'eq', ['mkv']);
        $valueless = $this->condition('file', 'file_size', 'gt', []);
        $matching = fn(array ...$conditions): array => $this->rules->previewConditions($conditions, 'any_file')->getValue()->matchingTitleIds;
        self::assertSame([2], $matching($avi, $valueless));
        self::assertSame($matching(['connector' => 'or'] + $avi, $mkv), $matching($avi, ['connector' => 'or'] + $valueless, $mkv));
        self::assertTrue($this->rules->previewConditions([$valueless], 'any_file')->isInvalidArgumentFailure());
    }

    /** A row left out of a save keeps the OR that ended the group before it, and a space stays text. */
    public function testASaveKeepsTheOrOfARowLeftOut(): void
    {
        $avi = $this->condition('file', 'file_extension', 'eq', ['avi']);
        $blank = ['source' => '', 'field' => '', 'operator' => 'eq', 'values' => [], 'connector' => 'or'];
        $rule = $this->saveRule('Either', [$this->createTag('Either')->id], 'maintain', 'any_file', [$blank, $avi, $blank, $this->condition('file', 'filename', 'contains', [' ', ' b '])]);
        self::assertSame([['or', ['avi']], ['and', [' ', 'b']]], array_map(static fn(array $condition): array => [$condition['connector'], $condition['values']], $rule->conditions));
    }

    /** A library can be named by its name. */
    public function testAConditionNamesALibrary(): void
    {
        $this->db->exec("INSERT OR REPLACE INTO libraries (id, config_key, name, kind) VALUES (1, 'movies', 'Movies', 'library')");
        $this->db->exec('UPDATE media_files SET library_id = 1 WHERE id IN (SELECT mf.id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE mi.media_title_id = 2)');
        $matching = fn(string $operator, string $name): array => $this->rules->previewConditions([$this->condition('file', 'library_id', $operator, [$name])], 'any_file')->getValue()->matchingTitleIds;
        self::assertContains(2, $matching('eq', 'movies'));
        self::assertNotContains(2, $matching('neq', 'Movies'));
        self::assertSame([], $matching('neq', 'Gone'));
    }

    /**
     * A work folder's title is in none of the three answers, so a rule neither adds its tag
     * nor removes one. Title 4 holds an MKV and no AVI, as title 1 does, and has no Plex row.
     */
    public function testAWorkFolderTitleIsInNoAnswer(): void
    {
        $this->seedTitle(4, 'movie', [[40, 400, '/work/Loose.mkv']], '/work/Loose.mkv');

        $any = $this->saveRule('Any MKV', [$this->createTag('Any MKV')->id], 'add_only', 'any_file', [
            $this->condition('file', 'file_extension', 'eq', ['mkv']),
        ]);
        $every = $this->saveRule('Every MKV', [$this->createTag('Every MKV')->id], 'add_only', 'every_file', [
            $this->condition('file', 'file_extension', 'eq', ['mkv']),
        ]);
        $none = $this->saveRule('No AVI', [$this->createTag('No AVI')->id], 'add_only', 'no_file', [
            $this->condition('file', 'file_extension', 'eq', ['avi']),
        ]);
        $plex = $this->saveRule('Plex', [$this->createTag('Plex')->id], 'maintain', 'any_file', [
            $this->condition('plex_title', 'title', 'contains', ['Movie']),
        ]);

        self::assertSame([1, 2, 3], $this->rules->preview($any->id)->getValue()->matchingTitleIds);
        self::assertSame([1, 3], $this->rules->preview($every->id)->getValue()->matchingTitleIds);
        self::assertSame([1, 3], $this->rules->preview($none->id)->getValue()->matchingTitleIds);
        self::assertNotContains(4, $this->rules->preview($any->id)->getValue()->nonMatchingTitleIds);
        self::assertSame([1, 2, 3], $this->rules->preview($plex->id)->getValue()->unknownTitleIds);
    }

    public function testUnsavedConditionsPreviewThroughTheRuleMatcherWithoutPersisting(): void
    {
        $preview = $this->rules->previewConditions([
            $this->condition('title', 'kind', 'eq', ['movie']),
        ], 'any_file');

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame([1, 3], $preview->getValue()->matchingTitleIds);
        self::assertSame(0, (int) $this->db->querySingle(
            "SELECT COUNT(*) FROM tag_definitions WHERE kind = 'rule'",
        ));
    }

    public function testUnsavedConditionsPreviewRejectsInvalidFileMode(): void
    {
        $preview = $this->rules->previewConditions([
            $this->condition('title', 'kind', 'eq', ['movie']),
        ], 'some_file');

        self::assertTrue($preview->isFailure());
        self::assertSame('Choose any-file, every-file, or no-file matching.', $preview->getMessage());
    }

    public function testSavedRulePreviewBehaviorRemainsUnchanged(): void
    {
        $tag = $this->createTag('Saved preview');
        $saved = $this->saveRule('Saved preview', [$tag->id], 'add_only', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['episode']),
        ]);

        $preview = $this->rules->preview($saved->id);

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame([2], $preview->getValue()->matchingTitleIds);
    }

    public function testCrossRuleTagDependencyCyclesAreRejected(): void
    {
        $tagA = $this->createTag('A');
        $tagB = $this->createTag('B');
        $ruleA = $this->saveRule('A from B', [$tagA->id], 'add_only', 'any_file', [
            $this->condition('title', 'title_tags', 'has_any', [$tagB->tagKey]),
        ]);
        self::assertGreaterThan(0, $ruleA->id);

        $ruleB = $this->rules->save(
            null,
            'B from A',
            true,
            'add_only',
            'any_file',
            '',
            [$this->condition('title', 'title_tags', 'has_any', [$tagA->tagKey])],
            [$tagB->id],
        );

        self::assertTrue($ruleB->isFailure());
        self::assertStringContainsString('cycle', strtolower($ruleB->getMessage()));
    }

    public function testTaskScopeResolvesCurrentRequiredAndExcludedTags(): void
    {
        $required = $this->createTag('Run Me');
        $excluded = $this->createTag('Protected');
        self::assertTrue($this->tags->saveForTitle(1, [$required->id])->isSuccess());
        self::assertTrue($this->tags->saveForTitle(2, [$required->id, $excluded->id])->isSuccess());

        $scope = new TitleTagTaskScope($this->mainDatabase, $this->logger, $this->runnerFactory);
        $result = $scope->resolve(
            ['/media'],
            [$required->tagKey],
            [$excluded->tagKey],
            'any',
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['/media/Movie.mkv'], $result->getValue()['paths']);
    }

    public function testSafetyPolicyBlocksOnlyTaggedMutationTargets(): void
    {
        $protected = $this->createTag('Protected');
        self::assertTrue($this->tags->saveForTitle(1, [$protected->id])->isSuccess());
        $policies = new TitleTagPolicyService(
            $this->mainDatabase,
            $this->logger,
            $this->runnerFactory,
            $this->transaction,
            TitleTagPolicyFixture::noTitlePaths(),
        );
        self::assertTrue($policies->save(
            null,
            'Protect favorites',
            'protect_destructive',
            true,
            [$protected->id],
        )->isSuccess());

        $removal = new TitleTagRunEffect(changesFiles: true, removesFiles: true);
        self::assertSame('Protect favorites', $policies->guardLaunch($removal, ['/media/Movie.mkv'])->getValue()?->protection->policyName);
        self::assertNull($policies->guardLaunch($removal, ['/media/Show/S01E01.mkv'])->getValue());
    }

    public function testAnInboundServarrLinkReadsAnAdditionAndARemovalThere(): void
    {
        $tag = $this->createTag('Servarr Anime');
        $now = '2026-07-29 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type)
             VALUES (8, 'sonarr-test', 'Sonarr', 'sonarr')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_titles
                (media_title_id, connection_id, remote_id, title, tags_json, created_at, updated_at, service)
             VALUES (1, 8, '101', 'Movie', '[7]', '{$now}', '{$now}', (SELECT type FROM connections WHERE id = 8))",
        ));
        $integrations = new TitleTagIntegrationService(
            $this->mainDatabase,
            $this->logger,
            $this->runnerFactory,
            $this->transaction,
            $this->owedPushes,
            RemoteTagPushFixture::registry(),
        );
        self::assertTrue($integrations->saveMapping(
            null,
            'sonarr',
            'inbound',
            8,
            '7',
            $tag->id,
            true,
        )->isSuccess());

        $sync = $this->stack->reads->record(8, null, true);
        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame(1, (int) $this->db->querySingle(
            "SELECT COUNT(*) FROM media_title_tags
              WHERE media_title_id = 1 AND tag_id = {$tag->id} AND source_kind = 'connection' AND source_key = '8'",
        ), 'The first read of the new link takes the tag Sonarr holds as added there.');

        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[]' WHERE media_title_id = 1"));
        self::assertTrue($this->stack->reads->record(8, null, true)->isSuccess());
        self::assertSame(0, (int) $this->db->querySingle(
            "SELECT COUNT(*) FROM media_title_tags WHERE media_title_id = 1 AND tag_id = {$tag->id}",
        ), 'A read that finds the tag gone takes it as removed in Sonarr.');
    }

    /** A description a tag set brought stays through an edit in the rule dialog, which has no field for it. */
    public function testAnEditKeepsTheDescriptionATagSetBrought(): void
    {
        $tag = $this->createTag('Described');
        $id = $this->ruleRepository->saveRow(null, 'From a set', 'from a set', false, 'add_only', 'any_file', '', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ], 'Tags every movie.');
        self::assertTrue($id->isSuccess(), $id->getMessage());
        self::assertTrue($this->ruleRepository->replaceOutputTags($id->getValue(), [$tag->id])->isSuccess());
        $rule = $this->ruleRepository->findById($id->getValue())->getValue();
        self::assertNotNull($rule);
        self::assertSame('Tags every movie.', $rule->description);

        $saved = $this->rules->save($rule->id, 'Renamed', false, 'maintain', 'any_file', '', $rule->conditions, [$tag->id]);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame('Tags every movie.', $saved->getValue()->description);
        self::assertSame('Renamed', $saved->getValue()->name);
    }

    public function testEditingRuleOutputsKeepsATagTakenOffAndAddsEveryCurrentOutput(): void
    {
        $first = $this->createTag('First');
        $second = $this->createTag('Second');
        $third = $this->createTag('Third');
        $rule = $this->saveRule('Multiple outputs', [$first->id, $second->id], 'maintain', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);
        self::assertTrue($this->rules->run($rule->id, [1])->isSuccess());
        self::assertSame(2, (int) $this->db->querySingle(
            "SELECT COUNT(*) FROM media_title_tags WHERE media_title_id = 1 AND source_key = '{$rule->id}'",
        ));

        $saved = $this->rules->save(
            $rule->id,
            $rule->name,
            true,
            'maintain',
            'any_file',
            '',
            $rule->conditions,
            [$second->id, $third->id],
        );
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertTrue($this->rules->run($rule->id, [1])->isSuccess());

        self::assertSame(1, (int) $this->db->querySingle(
            "SELECT COUNT(*) FROM media_title_tags
              WHERE media_title_id = 1 AND tag_id = {$first->id} AND source_key = '{$rule->id}'",
        ), 'A tag taken off the rule stays on, as deleting the rule leaves it.');
        self::assertSame(3, (int) $this->db->querySingle(
            "SELECT COUNT(*) FROM media_title_tags WHERE media_title_id = 1 AND source_key = '{$rule->id}'",
        ));
    }

    public function testMergeRewritesRuleConditionTagKeysAndMovesRuleOutputs(): void
    {
        $retired = $this->createTag('Merge Origin');
        $winner = $this->createTag('Merge Winner');
        $output = $this->createTag('Merge Output');
        $dependent = $this->saveRule('Depends on origin', [$output->id], 'add_only', 'any_file', [
            $this->condition('title', 'title_tags', 'has_any', [$retired->tagKey]),
        ]);
        $producer = $this->saveRule('Outputs origin', [$retired->id], 'add_only', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);

        $merge = $this->tags->merge($retired->id, $winner->id);
        self::assertTrue($merge->isSuccess(), $merge->getMessage());

        $conditionsJson = $this->db->querySingle(
            "SELECT json_extract(config_json, '$.conditions')
               FROM tag_definitions WHERE id = {$dependent->id} AND kind = 'rule'",
        );
        self::assertIsString($conditionsJson);
        $conditions = json_decode($conditionsJson, true);
        self::assertIsArray($conditions);
        $condition = $conditions[0];
        self::assertIsArray($condition);
        self::assertSame(
            [$winner->tagKey],
            $condition['values'],
            'A merged-away dependency key would compile to "matches nothing" forever.',
        );
        self::assertSame(1, (int) $this->db->querySingle(
            "SELECT COUNT(*) FROM tag_definition_tags
              WHERE definition_id = {$producer->id} AND tag_id = {$winner->id}",
        ));
        self::assertSame(0, (int) $this->db->querySingle(
            "SELECT COUNT(*) FROM tag_definition_tags WHERE tag_id = {$retired->id}",
        ));
    }

    public function testChangingALinksTagLeavesTheTitlesTheOldTagAndReadsTheNewOne(): void
    {
        $original = $this->createTag('Original Cohort');
        $replacement = $this->createTag('Replacement Cohort');
        $now = '2026-07-29 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type)
             VALUES (9, 'radarr-test', 'Radarr', 'radarr')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_titles
                (media_title_id, connection_id, remote_id, title, tags_json, created_at, updated_at, service)
             VALUES (1, 9, '101', 'Movie', '[4]', '{$now}', '{$now}', (SELECT type FROM connections WHERE id = 9))",
        ));
        $integrations = new TitleTagIntegrationService(
            $this->mainDatabase,
            $this->logger,
            $this->runnerFactory,
            $this->transaction,
            $this->owedPushes,
            RemoteTagPushFixture::registry(),
        );
        self::assertTrue($integrations->saveMapping(
            null,
            'radarr',
            'inbound',
            9,
            '4',
            $original->id,
            true,
        )->isSuccess());
        self::assertTrue($this->stack->reads->record(9, null, true)->isSuccess());
        $mappingId = (int) $this->db->querySingle('SELECT id FROM tag_mappings LIMIT 1');
        self::assertSame(1, (int) $this->db->querySingle(
            "SELECT COUNT(*) FROM media_title_tags WHERE tag_id = {$original->id} AND source_kind = 'connection' AND source_key = '9'",
        ));

        self::assertTrue($integrations->saveMapping(
            $mappingId,
            'radarr',
            'inbound',
            9,
            '4',
            $replacement->id,
            true,
        )->isSuccess());

        self::assertSame(
            1,
            (int) $this->db->querySingle("SELECT COUNT(*) FROM media_title_tags WHERE tag_id = {$original->id}"),
            'The title keeps the tag the link gave it, as unlinking leaves it.',
        );
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM tag_mapping_titles WHERE mapping_id = {$mappingId}"), 'The link forgets what it confirmed under its old tag.');
        self::assertTrue($this->stack->reads->record(9, null, true)->isSuccess());
        self::assertSame(1, (int) $this->db->querySingle(
            "SELECT COUNT(*) FROM media_title_tags WHERE tag_id = {$replacement->id} AND source_kind = 'connection' AND source_key = '9'",
        ), 'Its next read takes the tag Radarr holds as the new tag, added there.');
    }

    public function testConfigurationExportRestoresAnEmptyCatalog(): void
    {
        $tag = $this->createTag('Portable');
        $rule = $this->saveRule('Portable movies', [$tag->id], 'add_only', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);
        $transfer = $this->transfer();
        $export = $transfer->export();
        self::assertTrue($export->isSuccess(), $export->getMessage());

        self::assertTrue($this->rules->delete($rule->id)->isSuccess());
        self::assertTrue($this->db->exec('DELETE FROM tags WHERE id = ' . $tag->id));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'));

        $import = $transfer->import($export->getValue());
        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'));
        self::assertSame(1, (int) $this->db->querySingle(
            "SELECT COUNT(*) FROM tag_definitions WHERE kind = 'rule'",
        ));
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM tag_definition_tags'));
    }

    /** A rule a file adds is off and queues no title, and turning it on covers every title. */
    public function testAnImportedRuleCoversEveryTitleOnceItIsTurnedOn(): void
    {
        $tag = $this->createTag('Portable');
        $rule = $this->saveRule('Portable movies', [$tag->id], 'add_only', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);
        $expected = $this->rules->run($rule->id)->getValue()->matchingTitleIds;
        self::assertNotSame([], $expected);
        $transfer = $this->transfer();
        $export = $transfer->export();
        self::assertTrue($this->rules->delete($rule->id)->isSuccess());
        // The library the rule comes to has the tag on no title, as another install's has.
        self::assertTrue($this->db->exec('DELETE FROM media_title_tags WHERE tag_id = ' . $tag->id));
        self::assertTrue($transfer->import($export->getValue())->isSuccess());
        $imported = (int) $this->db->querySingle("SELECT id FROM tag_definitions WHERE kind = 'rule'");
        $queued = "SELECT COUNT(*) FROM tag_definition_titles WHERE kind = 'queued'";

        // A scan queues no title for a rule that is off, and a run leaves every title alone.
        self::assertTrue($this->rules->queueChangedTitles([1])->isSuccess());
        self::assertSame(0, (int) $this->db->querySingle($queued));
        self::assertSame(0, $this->rules->reconcileQueued()->getValue()['rules']);
        self::assertSame(0, $this->countAssignments($imported));

        self::assertTrue($this->rules->setEnabled($imported, true)->isSuccess());
        self::assertSame(1, $this->rules->reconcileQueued()->getValue()['rules']);
        self::assertSame(count($expected), $this->countAssignments($imported));
        self::assertSame(0, (int) $this->db->querySingle($queued));
    }

    /** A rule a sealed file brings on is applied to every title, as one a person switches on is. */
    public function testARuleThatArrivesOnCoversEveryTitleAtTheNextRun(): void
    {
        $tag = $this->createTag('Portable');
        $rule = $this->saveRule('Portable movies', [$tag->id], 'add_only', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);
        $expected = $this->rules->run($rule->id)->getValue()->matchingTitleIds;
        self::assertNotSame([], $expected);
        $transfer = $this->transfer();
        $export = $transfer->export();
        self::assertTrue($this->rules->delete($rule->id)->isSuccess());
        // The library the rule comes to has the tag on no title, as another install's has.
        self::assertTrue($this->db->exec('DELETE FROM media_title_tags WHERE tag_id = ' . $tag->id));

        self::assertTrue($transfer->import($export->getValue(), true)->isSuccess());
        $imported = (int) $this->db->querySingle("SELECT id FROM tag_definitions WHERE kind = 'rule'");
        self::assertSame(0, $this->countAssignments($imported), 'The import itself tags nothing.');
        self::assertSame(1, $this->rules->reconcileQueued()->getValue()['rules']);

        self::assertSame(count($expected), $this->countAssignments($imported));
    }

    private function transfer(): TitleTagConfigurationTransfer
    {
        return TitleTagConfigurationTransferFixture::create(
            $this->mainDatabase,
            $this->logger,
            $this->runnerFactory,
            $this->transaction,
            new TitleTagIntegrationService(
                $this->mainDatabase,
                $this->logger,
                $this->runnerFactory,
                $this->transaction,
                $this->owedPushes,
                RemoteTagPushFixture::registry(),
            ),
            self::createStub(Config::class),
        );
    }

    /** Rule output counts and queued operations cover additions and removals together. */
    public function testRulePushesEveryOutputAndItsRemovedTitles(): void
    {
        $first = $this->createTag('First output');
        $second = $this->createTag('Second output');
        $rule = $this->saveRule('Movies', [$first->id, $second->id], 'maintain', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr', 'Sonarr', 'sonarr')"));
        foreach ([$first->id, $second->id] as $tagId) {
            self::assertTrue($this->db->exec("INSERT INTO tag_mappings
                (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at)
                VALUES ({$tagId}, 'outbound', 1, '{$tagId}', 'Remote {$tagId}', {$tagId}, '2026-01-01', '2026-01-01')"));
        }
        foreach ([1, 3] as $titleId) {
            self::assertTrue($this->db->exec("INSERT INTO mediamanager_titles
                (media_title_id, connection_id, service, remote_id, created_at, updated_at)
                VALUES ({$titleId}, 1, 'sonarr', '{$titleId}', '2026-01-01', '2026-01-01')"));
        }
        $this->itemsRead(1);
        $added = $this->rules->run($rule->id);
        self::assertTrue($added->isSuccess(), $added->getMessage());
        self::assertSame(4, $this->ruleRepository->findById($rule->id)->getValue()?->lastAddedCount);
        self::assertSame('1:add,3:add,1:add,3:add', $this->db->querySingle(
            "SELECT GROUP_CONCAT(media_title_id || ':' || send_operation) FROM (SELECT * FROM tag_mapping_titles WHERE send_state IS NOT NULL ORDER BY mapping_id, media_title_id)",
        ));
        // Sonarr took both tags, and its next read confirms the sends.
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[{$first->id},{$second->id}]'"));
        self::assertTrue($this->stack->reads->record(1, null, true)->isSuccess());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
        self::assertTrue($this->db->exec("UPDATE media_titles SET kind = 'episode' WHERE id IN (1, 3)"));
        $removed = $this->rules->run($rule->id);
        self::assertTrue($removed->isSuccess(), $removed->getMessage());
        self::assertSame(4, $this->ruleRepository->findById($rule->id)->getValue()?->lastRemovedCount);
        self::assertSame('1:remove,3:remove,1:remove,3:remove', $this->db->querySingle(
            "SELECT GROUP_CONCAT(media_title_id || ':' || send_operation) FROM (SELECT * FROM tag_mapping_titles WHERE send_state IS NOT NULL ORDER BY mapping_id, media_title_id)",
        ));
        self::assertSame(0, $this->countAssignments($rule->id));
    }

    /**
     * A tag a person gave a title in the app, which a library read of the app stored before any
     * pull read it, has no owner here yet. A rule about another tag does not take it off in the app.
     */
    public function testARuleRunLeavesAnAppTagNoPullHasReadYet(): void
    {
        $appTag = $this->createTag('Keep Forever');
        $ruleTag = $this->createTag('Movies');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (9, 'radarr', 'Radarr', 'radarr')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings (id, connection_id, remote_key, remote_name, direction, tag_id, enabled, created_at, updated_at)
            VALUES (40, 9, '5', 'keep-forever', 'bidirectional', {$appTag->id}, 1, '2000-01-01', '2000-01-01')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (9, 'radarr', '5', 'keep-forever')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_titles
            (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at)
            VALUES (1, 9, 'radarr', '77', '[5]', '2026-01-01', '2026-01-01')"));
        $rule = $this->saveRule('Movie rule', [$ruleTag->id], 'add_only', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);

        $run = $this->rules->run($rule->id);

        self::assertTrue($run->isSuccess(), $run->getMessage());
        self::assertSame([1, 3], $this->assignedTitles($rule->id));
        self::assertSame(
            0,
            $this->db->querySingle("SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL AND send_operation = 'remove'"),
            'The run queued the removal of a tag the person gave the title in the app.',
        );
    }

    /** A deleted rule changes no title: its tag stays on its titles, here and in the app. */
    public function testADeletedRuleLeavesItsTagOnItsTitles(): void
    {
        [$rule] = $this->ruleWhoseTagReachedTheApp();
        $tagId = $rule->tagIds[0];

        $deleted = $this->rules->delete($rule->id);

        self::assertTrue($deleted->isSuccess(), $deleted->getMessage());
        self::assertSame([1, 3], $this->integerColumn("SELECT media_title_id FROM media_title_tags WHERE tag_id = {$tagId} ORDER BY media_title_id"));
        self::assertSame([], $this->integerColumn('SELECT media_title_id FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
    }

    /** A save that takes a tag off a rule changes no title, as deleting the rule does. */
    public function testATagTakenOffARuleStaysOnItsTitles(): void
    {
        [$rule, $condition] = $this->ruleWhoseTagReachedTheApp();
        $tagId = $rule->tagIds[0];
        $other = $this->createTag('Another output');

        $saved = $this->rules->save($rule->id, $rule->name, true, 'maintain', 'any_file', '', $condition, [$other->id]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertTrue($this->rules->run($rule->id)->isSuccess());

        self::assertSame([1, 3], $this->integerColumn("SELECT media_title_id FROM media_title_tags WHERE tag_id = {$tagId} ORDER BY media_title_id"));
        self::assertSame([], $this->integerColumn("SELECT media_title_id FROM tag_mapping_titles WHERE send_state IS NOT NULL AND send_operation = 'remove'"));
    }

    /** A title a person excludes from a rule loses the rule's tag in the app too. */
    public function testATitleExcludedFromARuleLosesTheTagInTheApp(): void
    {
        [$rule] = $this->ruleWhoseTagReachedTheApp();

        $excluded = $this->rules->setExclusion($rule->id, 1, true, 'Not this one');

        self::assertTrue($excluded->isSuccess(), $excluded->getMessage());
        self::assertSame([1], $this->integerColumn("SELECT media_title_id FROM tag_mapping_titles WHERE send_state IS NOT NULL AND send_operation = 'remove' ORDER BY media_title_id"));
    }

    /**
     * A Maintain rule over the two movies whose tag is linked Both Ways to Radarr, after its
     * sends went out and the next read of Radarr confirmed them.
     *
     * @return array{TitleTagRule, list<array<string, mixed>>}
     */
    private function ruleWhoseTagReachedTheApp(): array
    {
        $tag = $this->createTag('Keep Forever');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (9, 'radarr', 'Radarr', 'radarr')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings (id, connection_id, remote_key, remote_name, direction, tag_id, enabled, created_at, updated_at)
            VALUES (40, 9, '5', 'keep-forever', 'bidirectional', {$tag->id}, 1, '2000-01-01', '2000-01-01')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (9, 'radarr', '5', 'keep-forever')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_titles
            (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at)
            VALUES (1, 9, 'radarr', '77', '[]', '2026-01-01', '2026-01-01'), (3, 9, 'radarr', '78', '[]', '2026-01-01', '2026-01-01')"));
        $this->itemsRead(9);
        $condition = [$this->condition('title', 'kind', 'eq', ['movie'])];
        $rule = $this->saveRule('Movie rule', [$tag->id], 'maintain', 'any_file', $condition);
        self::assertTrue($this->rules->run($rule->id)->isSuccess());
        self::assertSame(2, $this->db->querySingle("SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL AND send_operation = 'add'"));
        self::assertTrue($this->db->exec("UPDATE tag_mapping_titles SET send_state = 'sent'"));
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[5]'"));
        self::assertTrue($this->stack->reads->record(9, null, true)->isSuccess());

        return [$rule, $condition];
    }

    /**
     * A Maintain rule lets go of a title that stopped matching while the title holds only some of
     * the rule's tags, as it does after an edit gave the rule one more tag and before the next run.
     */
    public function testMaintainLetsGoOfATitleThatHoldsOnlySomeOfTheRulesTags(): void
    {
        $first = $this->createTag('First output');
        $second = $this->createTag('Second output');
        $condition = [$this->condition('title', 'kind', 'eq', ['movie'])];
        $rule = $this->saveRule('Movies', [$first->id], 'maintain', 'any_file', $condition);
        self::assertTrue($this->rules->run($rule->id)->isSuccess());
        self::assertSame([1, 3], $this->assignedTitles($rule->id));
        $edited = $this->rules->save($rule->id, 'Movies', true, 'maintain', 'any_file', '', $condition, [$first->id, $second->id]);
        self::assertTrue($edited->isSuccess(), $edited->getMessage());
        self::assertTrue($this->db->exec("UPDATE media_titles SET kind = 'episode' WHERE id = 1"));

        $preview = $this->rules->preview($rule->id);
        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame([1], $preview->getValue()->assignmentTitleIdsToRemove);
        self::assertSame([3], $preview->getValue()->assignmentTitleIdsToAdd);
        $run = $this->rules->run($rule->id);

        self::assertTrue($run->isSuccess(), $run->getMessage());
        self::assertSame(
            [3, 3],
            $this->integerColumn("SELECT media_title_id FROM media_title_tags WHERE source_kind = 'rule' ORDER BY media_title_id"),
            'Title 1 no longer matches, so the rule lets go of the tag it gave it.',
        );
    }

    /**
     * That no file matches is undecided while MediaInfo has not read a file the rule looks at,
     * because the unread file may be the one that matches. Once it is read, the rule decides.
     */
    public function testNoFileMatchesIsUndecidedWhileAFileIsUnread(): void
    {
        $tag = $this->createTag('Not HEVC');
        $rule = $this->saveRule('Not HEVC', [$tag->id], 'maintain', 'no_file', [
            $this->condition('video', 'format', 'eq', ['HEVC']),
        ]);
        self::assertTrue($this->db->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, file_size, created_at, updated_at)
            VALUES (100, 1, 1, 1, '2026-01-01', '2026-01-01')"));

        $preview = $this->rules->preview($rule->id);

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame([1], $preview->getValue()->matchingTitleIds, 'Title 1 has its one file read, with no HEVC track.');
        self::assertSame([2, 3], $preview->getValue()->unknownTitleIds);
        self::assertTrue($this->rules->run($rule->id)->isSuccess());
        self::assertSame([1], $this->assignedTitles($rule->id));
    }

    /**
     * A title with an unread file matches an Any File rule once another of its files matches, so
     * it is not unknown, and a preview with no unknown title gives no reason why titles are
     * unknown, which the Preview dialog would show beside "0 unknown".
     */
    public function testAPreviewWithNoUnknownTitleGivesNoReasonForOne(): void
    {
        $tag = $this->createTag('HEVC');
        $rule = $this->saveRule('HEVC', [$tag->id], 'maintain', 'any_file', [
            $this->condition('video', 'format', 'eq', ['HEVC']),
        ]);
        foreach ([100, 200, 300] as $fileId) {
            self::assertTrue($this->db->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, file_size, created_at, updated_at)
                VALUES ({$fileId}, 1, 1, 1, '2026-01-01', '2026-01-01')"));
        }
        self::assertTrue($this->db->exec("INSERT INTO mediainfo_video_tracks (media_file_id, format) VALUES (200, 'HEVC')"));

        $preview = $this->rules->preview($rule->id);

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame([2], $preview->getValue()->matchingTitleIds, 'Title 2 matches through its read file, though its other file is unread.');
        self::assertSame([], $preview->getValue()->unknownTitleIds);
        self::assertSame([], $preview->getValue()->unknownReasons);
    }

    /**
     * A Maintain rule keeps its tag on a title whose only file the rule looks at is missing, because
     * the file may come back, as one on a drive that is not mounted does, and a title that never had
     * such a file stays one the rule does not match.
     */
    public function testAMissingFileLeavesItsTitleUndecidedAndKeepsTheTag(): void
    {
        $tag = $this->createTag('Matroska');
        $rule = $this->saveRule('Matroska', [$tag->id], 'maintain', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ], 'mkv');
        self::assertTrue($this->rules->run($rule->id)->isSuccess());
        self::assertSame([1, 3], $this->assignedTitles($rule->id));
        self::assertTrue($this->db->exec("UPDATE media_files SET deleted_at = '2026-12-01', deleted_reason = 'missing' WHERE id = 100"));
        $this->seedTitle(4, 'movie', [[40, 400, '/media/Other.mp4']]);

        $preview = $this->rules->preview($rule->id);

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame([3], $preview->getValue()->matchingTitleIds);
        self::assertSame([1], $preview->getValue()->unknownTitleIds, 'Title 1 has only a missing file the rule looks at.');
        self::assertContains(4, $preview->getValue()->nonMatchingTitleIds, 'Title 4 never had a file the rule looks at.');
        self::assertContains('Every file of the title that the rule looks at is missing', $preview->getValue()->unknownReasons);
        self::assertSame([], $preview->getValue()->assignmentTitleIdsToRemove);
        self::assertTrue($this->rules->run($rule->id)->isSuccess());
        self::assertSame([1, 3], $this->assignedTitles($rule->id));

        self::assertTrue($this->db->exec("UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = 100"));
        self::assertTrue($this->db->exec("UPDATE media_titles SET kind = 'episode' WHERE id = 1"));
        self::assertTrue($this->rules->run($rule->id)->isSuccess());
        self::assertSame([3], $this->assignedTitles($rule->id), 'Once the file is back, the rule judges the title again.');
    }

    /** A refused rule enqueue rolls back assignments and completed statistics. */
    public function testARefusedRulePushRollsBackAssignmentsAndStatistics(): void
    {
        $tag = $this->createTag('Output');
        $rule = $this->saveRule('Movies', [$tag->id], 'maintain', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr', 'Sonarr', 'sonarr')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings
            (id, direction, connection_id, remote_key, tag_id, created_at, updated_at)
            VALUES (1, 'outbound', 1, '1', {$tag->id}, '2026-01-01', '2026-01-01')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_titles
            (media_title_id, connection_id, service, remote_id, created_at, updated_at)
            VALUES (1, 1, 'sonarr', '1', '2026-01-01', '2026-01-01')"));
        $this->itemsRead(1);
        $before = $this->db->querySingle('SELECT stats_json FROM tag_definitions WHERE id = ' . $rule->id);
        self::assertTrue($this->db->exec("CREATE TRIGGER refuse_rule_push BEFORE INSERT ON tag_mapping_titles
            BEGIN SELECT RAISE(ABORT, 'push refused'); END"));

        $result = $this->rules->run($rule->id);

        self::assertTrue($result->isFailure());
        self::assertSame(\App\Core\Models\ResultSubtype::DatabaseFailure, $result->getSubtype());
        self::assertSame(0, $this->countAssignments($rule->id));
        self::assertSame($before, $this->db->querySingle('SELECT stats_json FROM tag_definitions WHERE id = ' . $rule->id));
    }

    /** A disabled or empty rule does not prevent later queued rules from running. */
    public function testQueuedReconcileContinuesPastDisabledAndEmptyRules(): void
    {
        $tag = $this->createTag('Output');
        $conditions = [$this->condition('title', 'kind', 'eq', ['movie'])];
        $disabled = $this->saveRule('A disabled', [$tag->id], 'maintain', 'any_file', $conditions);
        $empty = $this->saveRule('B empty', [$tag->id], 'maintain', 'any_file', $conditions);
        $active = $this->saveRule('C active', [$tag->id], 'maintain', 'any_file', $conditions);
        self::assertTrue($this->rules->setEnabled($disabled->id, false)->isSuccess());
        self::assertTrue($this->db->exec("DELETE FROM tag_definition_titles WHERE kind = 'queued'"));
        $queued = $this->rules->queueChangedTitles([1, 2, 3]);
        self::assertTrue($queued->isSuccess(), $queued->getMessage());
        self::assertSame(['rules' => 2, 'titles' => 3, 'title_ids' => [1, 2, 3]], $queued->getValue());
        self::assertSame(LogLevel::Verbose, $queued->getLogLevel());
        self::assertSame('Queued 3 changed title(s) for 2 rule(s).', $queued->getMessage());
        self::assertTrue($this->db->exec("DELETE FROM tag_definition_titles WHERE definition_id = {$empty->id} AND kind = 'queued'"));
        self::assertTrue($this->ruleRepository->queueFullReconcile($active->id)->isSuccess());

        $result = $this->rules->reconcileQueued();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['rules' => 1, 'titles' => 3, 'assignments' => 2, 'failures' => []], $result->getValue());
        self::assertSame(LogLevel::Verbose, $result->getLogLevel());
        self::assertSame('Reconciled 1 rule(s) across 3 title outcome(s).', $result->getMessage());
        self::assertSame(2, $this->countAssignments($active->id));
        self::assertSame(0, $this->queueCount($active->id));

        $idle = $this->rules->reconcileQueued();
        self::assertTrue($idle->isSuccess(), $idle->getMessage());
        self::assertSame(LogLevel::Debug, $idle->getLogLevel());
        self::assertSame('Reconciled 0 rule(s) across 0 title outcome(s).', $idle->getMessage());

        $empty = $this->rules->queueChangedTitles([]);
        self::assertTrue($empty->isSuccess(), $empty->getMessage());
        self::assertSame(LogLevel::Debug, $empty->getLogLevel());
        self::assertSame('No changed titles.', $empty->getMessage());
    }

    /** A stored rule whose conditions cannot be read fails alone, and its queue waits for the fix. */
    public function testARuleThatCannotBeReadDoesNotStopTheOthers(): void
    {
        $tag = $this->createTag('Output');
        $conditions = [$this->condition('title', 'kind', 'eq', ['movie'])];
        $broken = $this->saveRule('A broken', [$tag->id], 'maintain', 'any_file', $conditions);
        $active = $this->saveRule('B active', [$tag->id], 'maintain', 'any_file', $conditions);
        self::assertTrue($this->db->exec("UPDATE tag_definitions SET config_json = '{\"conditions\":[[[1]],{\"a\":null}]}' WHERE id = {$broken->id}"));

        $result = $this->rules->reconcileQueued();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue()['rules']);
        self::assertSame(['The rule "A broken" was not applied. The title tag rule has no valid conditions.'], $result->getValue()['failures']);
        self::assertSame(LogLevel::Warning, $result->getLogLevel());
        self::assertSame(2, $this->countAssignments($active->id));
        self::assertSame([1, 0], [$this->queueCount($broken->id), $this->queueCount($active->id)]);
        $listed = $this->ruleRepository->findById($broken->id);
        self::assertTrue($listed->isSuccess(), $listed->getMessage());
        self::assertSame('failed', $listed->getValue()?->lastRunStatus);
    }

    /**
     * A scan's titles get their rule tags when the scan ends. Only those titles are run, their
     * queued rows go, the full run a save queued waits for Sync Title Tags, and the rule's last
     * run still describes the whole library.
     */
    public function testTheTitlesAScanChangedAreTaggedAtOnce(): void
    {
        $tag = $this->createTag('Movies');
        $rule = $this->saveRule('Movie rule', [$tag->id], 'maintain', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);
        self::assertTrue($this->rules->queueChangedTitles([1, 2])->isSuccess());
        self::assertSame(3, $this->queueCount($rule->id));

        $applied = $this->rules->applyToChangedTitles([1, 2, 2, 0]);

        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame(['rules' => 1, 'assignments' => 1, 'failures' => []], $applied->getValue());
        self::assertSame(NameMark::fromStars('Applied 1 *Auto Tagging* rule to 2 titles a scan changed, with 1 tag change.'), $applied->getMessage());
        self::assertSame(LogLevel::Info, $applied->getLogLevel());
        self::assertSame([1], $this->assignedTitles($rule->id));
        self::assertSame(1, $this->queueCount($rule->id), 'The full run the save queued stays.');
        $stored = $this->ruleRepository->findById($rule->id);
        self::assertTrue($stored->isSuccess(), $stored->getMessage());
        self::assertNull($stored->getValue()?->lastRunStatus);
    }

    /**
     * A Maintain rule that lets go of a title takes off only the tag it turned on last. A tag the
     * app turned on before the rule ran stays the app's, because the rule's run found it on and
     * changed nothing.
     */
    public function testMaintainLetsGoOnlyOfTheTagItTurnedOnLast(): void
    {
        $tag = $this->createTag('Movies');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (9, 'radarr', 'Radarr', 'radarr')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings (id, connection_id, remote_key, remote_name, direction, tag_id, enabled, created_at, updated_at)
            VALUES (40, 9, '5', 'movies', 'bidirectional', {$tag->id}, 1, '2000-01-01', '2000-01-01')"));
        self::assertTrue($this->db->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
            VALUES (3, {$tag->id}, 'connection', '9', '2026-11-26 10:00:00')"));
        $rule = $this->saveRule('Movie rule', [$tag->id], 'maintain', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);
        self::assertTrue($this->rules->run($rule->id)->isSuccess());
        self::assertSame([1], $this->assignedTitles($rule->id), 'The rule turned the tag on for title 1 only.');
        self::assertTrue($this->db->exec("UPDATE media_titles SET kind = 'episode' WHERE id IN (1, 3)"));

        self::assertTrue($this->rules->run($rule->id)->isSuccess());

        self::assertSame([], $this->assignedTitles($rule->id));
        self::assertSame([3], $this->integerColumn("SELECT media_title_id FROM media_title_tags WHERE tag_id = {$tag->id} AND source_kind = 'connection'"));
        self::assertSame([], $this->integerColumn("SELECT media_title_id FROM media_title_tags WHERE tag_id = {$tag->id} AND media_title_id = 1"));
    }

    /**
     * The app's read of the tag the rule sent confirms the send and is no change of the app's, so
     * the tag stays the rule's, and the rule that lets go of the titles takes it off here and in
     * the app.
     */
    public function testTheReadOfTheRulesOwnSendLeavesTheTagTheRules(): void
    {
        $tag = $this->createTag('Movies');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (9, 'radarr', 'Radarr', 'radarr')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings (id, connection_id, remote_key, remote_name, direction, tag_id, enabled, created_at, updated_at)
            VALUES (40, 9, '5', 'movies', 'bidirectional', {$tag->id}, 1, '2000-01-01', '2000-01-01')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at)
            VALUES (1, 9, 'radarr', '77', '[]', '2026-01-01', '2026-01-01'), (3, 9, 'radarr', '78', '[]', '2026-01-01', '2026-01-01')"));
        $this->itemsRead(9);
        $rule = $this->saveRule('Movie rule', [$tag->id], 'maintain', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);
        self::assertTrue($this->rules->run($rule->id)->isSuccess());
        self::assertSame([1, 3], $this->integerColumn("SELECT media_title_id FROM tag_mapping_titles WHERE send_operation = 'add' ORDER BY media_title_id"));
        self::assertTrue($this->db->exec("UPDATE tag_mapping_titles SET send_state = 'sent'"));
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[5]'"));
        self::assertTrue($this->stack->reads->record(9, null, true)->isSuccess());
        self::assertSame([1, 3], $this->assignedTitles($rule->id), 'The read confirmed the sends and changed no title.');
        self::assertTrue($this->db->exec("UPDATE media_titles SET kind = 'episode' WHERE id IN (1, 3)"));

        self::assertTrue($this->rules->run($rule->id)->isSuccess());

        self::assertSame([], $this->assignedTitles($rule->id));
        self::assertSame([1, 3], $this->integerColumn("SELECT media_title_id FROM tag_mapping_titles WHERE send_state IS NOT NULL AND send_operation = 'remove' ORDER BY media_title_id"));
    }

    /**
     * A tag the app's own Auto Tagging rule turned on there, which a read took as the app's change,
     * stays when a Maintain rule here lets go of the title, and no removal is sent.
     */
    public function testATagTheAppsRuleTurnedOnStaysWhenTheRuleLetsGo(): void
    {
        $tag = $this->createTag('Movies');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (9, 'sonarr', 'Sonarr', 'sonarr')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings (id, connection_id, remote_key, remote_name, direction, tag_id, enabled, created_at, updated_at)
            VALUES (40, 9, '5', 'movies', 'bidirectional', {$tag->id}, 1, '2000-01-01', '2000-01-01')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json) VALUES (9, 1, 'Films', 0, '[5]')"));
        self::assertTrue($this->db->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
            VALUES (1, {$tag->id}, 'connection', '9', '2026-11-26 10:00:00')"));
        $rule = $this->saveRule('Movie rule', [$tag->id], 'maintain', 'any_file', [
            $this->condition('title', 'kind', 'eq', ['movie']),
        ]);
        self::assertTrue($this->rules->run($rule->id)->isSuccess());
        self::assertTrue($this->db->exec("UPDATE media_titles SET kind = 'episode' WHERE id = 1"));

        self::assertTrue($this->rules->run($rule->id)->isSuccess());

        self::assertSame([1], $this->integerColumn("SELECT media_title_id FROM media_title_tags WHERE tag_id = {$tag->id} AND source_kind = 'connection'"));
        self::assertSame([], $this->integerColumn("SELECT media_title_id FROM tag_mapping_titles WHERE send_state IS NOT NULL"));
    }

    /** Marks every item of a connection read since the update, so the comparison sends to it. */
    private function itemsRead(int $connectionId): void
    {
        self::assertTrue($this->db->exec("INSERT OR IGNORE INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at)
            SELECT connection_id, media_title_id, COALESCE(remote_id, media_title_id), '2026-01-01' FROM mediamanager_titles WHERE connection_id = {$connectionId}"));
    }

    /** @return list<int> */
    private function integerColumn(string $sql): array
    {
        $rows = [];
        $query = $this->db->query($sql);
        self::assertNotFalse($query);
        while (is_array($row = $query->fetchArray(SQLITE3_NUM))) {
            $rows[] = \App\Core\Utils\RowCast::int($row[0]);
        }
        $query->finalize();

        return $rows;
    }

    /**
     * A preview says what the rule asks as a person says it, And and Or included, rather than in
     * the builder's symbols, which read "No file matches: Title Kind = “Movie” or File Filename
     * contains “2160p”" on develop 528e928e9.
     */
    public function testAPreviewSaysTheRuleInTheBuildersWords(): void
    {
        $preview = $this->rules->previewConditions([
            ['connector' => 'or'] + $this->condition('title', 'kind', 'eq', ['movie']),
            $this->condition('file', 'filename', 'contains', ['2160p']),
        ], 'no_file');

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame('A title matches when none of its files matches: Title Kind is Movie, or File Filename contains “2160p”.', $preview->getValue()->explanation);
    }

    /** A preview says the Same track conditions of a rule as one track with what it is. */
    public function testAPreviewSaysTheConditionsOfOneTrackAsOneTrack(): void
    {
        $preview = $this->rules->previewConditions([
            ['track' => 'same'] + $this->condition('video', 'width', 'gte', ['3840']),
            ['track' => 'same'] + $this->condition('video', 'format', 'neq', ['PNG', 'V_MJPEG', 'JPEG']),
        ], 'every_file');

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame(
            'A title matches when every one of its files matches: it has a video track whose Width is 3840 or more and whose Format is not PNG, V_MJPEG, or JPEG.',
            $preview->getValue()->explanation,
        );
    }

    /** A preview names the files the rule looks at, so a person reads why a cover image does not count. */
    public function testAPreviewNamesTheFilesTheRuleLooksAt(): void
    {
        $preview = $this->rules->previewConditions([
            $this->condition('title', 'kind', 'eq', ['movie']),
        ], 'any_file', fileExtensions: '@VIDEO, .iso');

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame('A title matches when any of its @video or iso files matches: Title Kind is Movie.', $preview->getValue()->explanation);
    }

    /** Three or more groups and extensions read as a list, with commas and "or" before the last. */
    public function testAPreviewJoinsThreeFileGroupsWithCommasAndOr(): void
    {
        $preview = $this->rules->previewConditions([
            $this->condition('title', 'kind', 'eq', ['movie']),
        ], 'every_file', fileExtensions: '@video, @disc, iso');

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame('A title matches when every one of its @video, @disc, or iso files matches: Title Kind is Movie.', $preview->getValue()->explanation);
    }

    /**
     * A rule saved before its sentence joined the file groups with "or" keeps the field as it was
     * stored, and its preview reads it with "or" all the same; one group reads alone, and a field
     * stored with capitals, dots, and semicolons by hand reads as the groups it names.
     */
    public function testASavedRuleNamesItsFileGroupsWithOrWhateverItsStoredForm(): void
    {
        $rule = $this->saveRule('Stored', [$this->createTag('Stored')->id], 'maintain', 'any_file', [$this->condition('title', 'kind', 'eq', ['movie'])]);
        foreach ([
            '@video, @disc' => 'any of its @video or @disc files',
            '@video' => 'any of its @video files',
            '@VIDEO;.ISO ,  @disc' => 'any of its @video, iso, or @disc files',
        ] as $stored => $files) {
            $statement = $this->db->prepare("UPDATE tag_definitions SET config_json = json_set(config_json, '$.file_extensions', :scope) WHERE id = :id");
            self::assertNotFalse($statement);
            $statement->bindValue(':scope', $stored, SQLITE3_TEXT);
            $statement->bindValue(':id', $rule->id, SQLITE3_INTEGER);
            $statement->execute();

            $preview = $this->rules->preview($rule->id);

            self::assertTrue($preview->isSuccess(), $preview->getMessage());
            self::assertSame('A title matches when ' . $files . ' matches: Title Kind is Movie.', $preview->getValue()->explanation, $stored);
        }
    }

    /** A rule that cannot be read keeps its queued titles for Sync Title Tags, and the others run. */
    public function testAScanLeavesAnUnreadableRuleQueued(): void
    {
        $tag = $this->createTag('Output');
        $conditions = [$this->condition('title', 'kind', 'eq', ['movie'])];
        $broken = $this->saveRule('A broken', [$tag->id], 'add_only', 'any_file', $conditions);
        $active = $this->saveRule('B active', [$tag->id], 'add_only', 'any_file', $conditions);
        self::assertTrue($this->db->exec("DELETE FROM tag_definition_titles WHERE kind = 'queued'"));
        self::assertTrue($this->rules->queueChangedTitles([3])->isSuccess());
        self::assertTrue($this->db->exec("UPDATE tag_definitions SET config_json = '{\"conditions\":[[[1]],{\"a\":null}]}' WHERE id = {$broken->id}"));

        $applied = $this->rules->applyToChangedTitles([3]);

        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame([NameMark::fromStars('The rule "A broken" waits for *Sync Title Tags*. The title tag rule has no valid conditions.')], $applied->getValue()['failures']);
        self::assertSame(LogLevel::Warning, $applied->getLogLevel());
        self::assertSame([1, 0], [$this->queueCount($broken->id), $this->queueCount($active->id)]);
        self::assertSame([3], $this->assignedTitles($active->id));
        self::assertSame([['rules' => 0, 'assignments' => 0, 'failures' => []], LogLevel::Debug], [
            $this->rules->applyToChangedTitles([])->getValue(),
            $this->rules->applyToChangedTitles([])->getLogLevel(),
        ]);
    }

    /** @return list<int> */
    private function assignedTitles(int $ruleId): array
    {
        $rows = [];
        $query = $this->db->query("SELECT media_title_id FROM media_title_tags WHERE source_kind = 'rule' AND source_key = '{$ruleId}' ORDER BY media_title_id");
        self::assertNotFalse($query);
        while (is_array($row = $query->fetchArray(SQLITE3_NUM))) {
            $rows[] = \App\Core\Utils\RowCast::int($row[0]);
        }
        $query->finalize();

        return $rows;
    }

    private function createTag(string $label): TitleTag
    {
        $result = $this->tags->save(null, $label);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        return $result->getValue();
    }

    /**
     * @param list<int> $tagIds
     * @param list<array<string, mixed>> $conditions
     */
    private function saveRule(
        string $name,
        array $tagIds,
        string $assignmentMode,
        string $fileMatchMode,
        array $conditions,
        string $fileExtensions = '',
    ): \App\Library\TitleTags\Models\TitleTagRule {
        $result = $this->rules->save(
            null,
            $name,
            true,
            $assignmentMode,
            $fileMatchMode,
            $fileExtensions,
            $conditions,
            $tagIds,
        );
        self::assertTrue($result->isSuccess(), $result->getMessage());
        return $result->getValue();
    }

    /**
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private function condition(string $source, string $field, string $operator, array $values): array
    {
        return [
            'id' => $source . '-' . $field,
            'source' => $source,
            'field' => $field,
            'operator' => $operator,
            'values' => $values,
            'connector' => 'and',
            'enabled' => true,
        ];
    }

    /** @param list<array{0: int, 1: int, 2: string}> $files */
    private function seedTitle(int $titleId, string $kind, array $files, ?string $titlePath = null): void
    {
        $now = '2026-07-29 00:00:00';
        $titlePath ??= '/media/title-' . $titleId;
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles
                (id, title, title_path, kind, created_at, updated_at)
             VALUES
                ({$titleId}, 'Title {$titleId}', '{$titlePath}', '{$kind}', '{$now}', '{$now}')",
        ));
        foreach ($files as [$itemId, $fileId, $path]) {
            $filename = basename($path);
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            self::assertTrue($this->db->exec(
                "INSERT INTO media_items (id, media_title_id, created_at, updated_at)
                 VALUES ({$itemId}, {$titleId}, '{$now}', '{$now}')",
            ));
            self::assertTrue($this->db->exec(
                "INSERT INTO media_files
                    (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                 VALUES
                    ({$fileId}, {$itemId}, '{$path}', '{$filename}', '{$extension}', 1, 1, '{$now}')",
            ));
        }
    }

    private function countAssignments(int $ruleId): int
    {
        return (int) $this->db->querySingle(
            "SELECT COUNT(*) FROM media_title_tags
              WHERE source_kind = 'rule' AND source_key = '{$ruleId}'",
        );
    }

    private function queueCount(int $ruleId): int
    {
        return (int) $this->db->querySingle(
            "SELECT COUNT(*) FROM tag_definition_titles
              WHERE definition_id = {$ruleId} AND kind = 'queued'",
        );
    }
}
