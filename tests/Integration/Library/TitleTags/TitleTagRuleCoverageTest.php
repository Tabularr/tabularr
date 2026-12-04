<?php

declare(strict_types=1);

namespace Tests\Integration\Library\TitleTags;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\Result;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Models\TitleTagRule;
use App\Library\TitleTags\Models\TitleTagRuleMatchResult;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Remote\TitleTagPushEnqueuer;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagRuleMatcher;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagRuleService;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\MediaTableTitleTagRuleMatcher;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaServerGroupVisibility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** Pins rule ownership, scoped evaluation and failure propagation on migrated databases. */
final class TitleTagRuleCoverageTest extends TestCase
{
    use AssertsResults;
    use CreatesMigratedJobDatabase;
    use ProvidesDefaultExtensionGroups;

    private SqliteRunnerFactory $factory;
    private TitleTagRepository $tags;
    private TitleTagRuleRepository $repo;
    private TitleTagRuleService $service;
    private TitleTagRuleMatcher $matcher;
    private MediaWriteTransaction $transaction;
    private TitleTagPushEnqueuer $pushes;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->factory = new SqliteRunnerFactory();
        $this->tags = new TitleTagRepository($this->library, $this->logger, $this->factory);
        $this->repo = new TitleTagRuleRepository($this->library, $this->logger, $this->factory, resultHandler: new \App\Core\Utils\ResultHandler($this->logger), );
        $this->transaction = new MediaWriteTransaction($this->library, $this->logger, $this->factory);
        $this->pushes = new TitleTagPushEnqueuer(
            $this->library,
            $this->logger,
            $this->factory,
            new TitleTagOwedPushRepository($this->library, $this->logger, $this->factory),
        );
        $lookups = self::createStub(MediaManagerLookupRepository::class);
        $lookups->method('loadTagMapsByType')->willReturn(Result::successWithArray([]));
        $lookups->method('loadCustomFormatMapsByType')->willReturn(Result::successWithArray([]));
        $lookups->method('loadConnectionTypeMap')->willReturn(Result::successWithArray([]));
        $this->matcher = new MediaTableTitleTagRuleMatcher(
            $this->library,
            $this->logger,
            $this->factory,
            new MediaTableQueryBuilder(new FilterConditionBuilder()),
            new MediaFilterRuleResolver(
                $lookups,
                $this->logger,
                $this->extensionGroups(),
                new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
                $this->tags,
            ),
            FixedLibraryRegistry::of([]),
        );
        $this->service = $this->buildService($this->matcher);
        $this->db->exec("INSERT INTO tags (id, tag_key, label, label_normalized, is_archived, created_at, updated_at) VALUES
            (1, 'first', 'First', 'first', 0, '2026-10-06', '2026-10-06'), (2, 'second', 'Second', 'second', 0, '2026-10-06', '2026-10-06'),
            (3, 'archived', 'Archived', 'archived', 1, '2026-10-06', '2026-10-06')");
        $this->db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES
            (1, 'Alpha', '/titles/one', 'movie', '2026-10-06', '2026-10-06'), (2, 'Bravo', '/titles/two', 'episode', '2026-10-06', '2026-10-06'),
            (3, '', '/titles/three', 'movie', '2026-10-06', '2026-10-06'), (4, 'Delta', '/titles/four', 'movie', '2026-10-06', '2026-10-06')");
        $this->db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, 1, '2026-10-06', '2026-10-06'), (2, 2, '2026-10-06', '2026-10-06'), (3, 3, '2026-10-06', '2026-10-06'), (4, 4, '2026-10-06', '2026-10-06')");
        $this->db->exec("INSERT INTO media_files
            (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason) VALUES
            (1, 1, '/files/one.mkv', 'one.mkv', 'mkv', 1, 1, '2026-10-06', NULL, NULL),
            (2, 2, '/files/two.avi', 'two.avi', 'avi', 1, 1, '2026-10-06', NULL, NULL),
            (3, 3, '/files/three.mkv', 'three.mkv', 'mkv', 1, 1, '2026-10-06', '2026-10-06', 'missing'),
            (4, 4, '/files/four.mkv', 'four.mkv', 'mkv', 1, 1, '2026-10-06', '2026-10-06', 'trash')");
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** Saving normalizes conditions and editing preserves run statistics and unrelated ownership. */
    public function testCreateUpdateAndDeleteKeepOwnershipBoundaries(): void
    {
        $rule = self::assertSucceeded($this->service->save(null, '  Movie   rule  ', true, 'maintain', 'any_file', '', [
            'invalid', [], ['source' => ' title ', 'field' => ' kind ', 'operator' => ' eq ',
                'values' => [' movie ', '', 'movie'], 'connector' => 'OR', 'enabled' => false],
            self::condition(),
        ], [-1, 0, 1, 1, 2]));
        $created = [$rule->name, $rule->tagIds, $rule->conditions, $this->queueRows(), $this->assignmentRows()];
        self::assertSucceeded($this->service->run($rule->id));
        $stats = $this->db->querySingle('SELECT stats_json FROM tag_definitions WHERE id = ' . $rule->id);
        $this->db->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at) VALUES
            (1, 1, 'manual', 'manual', '2026-10-06', '2026-10-06'), (2, 1, 'rule', '999', '2026-10-06', '2026-10-06')");
        self::assertSucceeded($this->repo->deleteQueueItems($this->queueIds()));
        $edited = self::assertSucceeded($this->service->save(
            $rule->id,
            'Renamed',
            false,
            'add_only',
            'no_file',
            '',
            [self::condition()],
            [2],
        ));
        $updated = [$edited->id, $edited->name, $edited->enabled, $edited->assignmentMode,
            $edited->fileMatchMode, $edited->tagIds, $this->assignmentRows(), $this->queueRows(),
            $this->db->querySingle('SELECT stats_json FROM tag_definitions WHERE id = ' . $rule->id) === $stats];
        self::assertSucceeded($this->repo->queueTitles($rule->id, [1]));
        self::assertSucceeded($this->repo->setExclusion($rule->id, 2, true));
        $deleted = $this->outcome($this->service->delete($rule->id));
        self::assertSame([
            ['Movie   rule', [1, 2], [
                ['id' => '', 'source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['movie'], 'connector' => 'or', 'enabled' => false],
                self::condition(),
            ], [['id' => 1, 'definition_id' => $rule->id, 'media_title_id' => null, 'kind' => 'queued']], []],
            [$rule->id, 'Renamed', false, 'add_only', 'no_file', [2], [
                [1, 1, 'manual', 'manual'], [1, 2, 'rule', (string) $rule->id], [2, 1, 'rule', '999'],
            ], [], true],
            ['success', 1], [[1, 1, 'manual', 'manual'], [2, 1, 'rule', '999']], [],
            ['success', null], ['success', 0], 0,
        ], [$created, $updated, $deleted, $this->assignmentRows(), $this->queueRows(),
            $this->outcome($this->repo->findById($rule->id)), $this->outcome($this->service->delete($rule->id)),
            $this->db->querySingle('SELECT COUNT(*) FROM tag_definition_tags')]);
    }

    /**
     * Missing and trashed files keep durable titles but contribute no live match in any mode. Title
     * 3, whose one file went missing from disk, is undecided because the file may come back, and
     * title 4, whose one file was trashed, does not match.
     * @param list<int> $expected
     */
    #[DataProvider('fileModes')]
    public function testTitlesWithoutLiveFilesNeverMatch(string $mode, array $expected): void
    {
        $rule = $this->savedRule($mode);
        $preview = self::assertSucceeded($this->service->preview($rule->id));
        self::assertSucceeded($this->service->run($rule->id));
        self::assertSame([$expected, array_values(array_diff([1, 2, 4], $expected)), [3], $expected, 4], [
            $preview->matchingTitleIds, $preview->nonMatchingTitleIds, $preview->unknownTitleIds,
            self::assertSucceeded($this->repo->assignedTitleIds($rule->id)),
            $this->db->querySingle('SELECT COUNT(*) FROM media_titles'),
        ]);
    }

    /** @return array<string, array{string, list<int>}> */
    public static function fileModes(): array
    {
        return ['any' => ['any_file', [1]], 'every' => ['every_file', [1]], 'none' => ['no_file', [2]]];
    }

    /**
     * A rule on a file's media server row or episode is decided for a file that has none. No file of
     * titles 3 and 4 is live, and title 3's went missing from disk, so it is undecided.
     */
    #[DataProvider('emptyFields')]
    public function testIsEmptyTagsATitleWhoseFileHasNoRowThere(string $source, string $field): void
    {
        $rule = self::assertSucceeded($this->service->save(null, 'Empty', true, 'maintain', 'any_file', '', [self::condition($source, $field, 'is_null', [])], [1]));
        $preview = self::assertSucceeded($this->service->preview($rule->id));

        self::assertSame([[1, 2], [4], [3]], [$preview->matchingTitleIds, $preview->nonMatchingTitleIds, $preview->unknownTitleIds]);
    }

    /** @return array<string, array{string, string}> */
    public static function emptyFields(): array
    {
        return ['a media server file' => ['plex_file', 'edition_title'], 'an episode' => ['entry', 'name'], 'a season' => ['plex_volume', 'title']];
    }

    /** Changed paths queue deduplicated titles only for enabled rules and leave unqueued assignments alone. */
    public function testChangedPathsAndRuleEditsScopeReconciliation(): void
    {
        $rule = $this->savedRule();
        $other = self::assertSucceeded($this->service->save(null, 'Other', true, 'maintain', 'any_file', '', [self::condition()], [2]));
        self::assertSucceeded($this->service->save(null, 'Disabled', false, 'maintain', 'any_file', '', [self::condition()], [2]));
        self::assertSucceeded($this->service->reconcileQueued());
        $this->db->exec("UPDATE media_titles SET kind = 'episode' WHERE id = 1");
        $this->db->exec("UPDATE media_titles SET kind = 'movie' WHERE id = 2");
        $queued = $this->outcome($this->service->queueChangedTitlePaths([' ', ' /titles/two ', '/titles/two', '/not-found']));
        $reconciled = $this->outcome($this->service->reconcileQueued());
        $scoped = $this->assignmentRows();
        self::assertSucceeded($this->service->save($rule->id, 'Edited', true, 'maintain', 'any_file', '', [self::condition()], [1]));
        $edited = $this->outcome($this->service->reconcileQueued());
        self::assertSame([
            ['success', ['rules' => 2, 'titles' => 1, 'title_ids' => [2]]],
            ['success', ['rules' => 2, 'titles' => 2, 'assignments' => 2, 'failures' => []]],
            [[1, 1, 'rule', (string) $rule->id], [1, 2, 'rule', (string) $other->id],
                [2, 1, 'rule', (string) $rule->id], [2, 2, 'rule', (string) $other->id]],
            ['success', ['rules' => 1, 'titles' => 4, 'assignments' => 1, 'failures' => []]],
            [[1, 2, 'rule', (string) $other->id], [2, 1, 'rule', (string) $rule->id], [2, 2, 'rule', (string) $other->id]],
            ['success', ['rules' => 0, 'titles' => 0, 'assignments' => 0, 'failures' => []]],
            ['success', ['rules' => 0, 'titles' => 0, 'title_ids' => []]],
        ], [$queued, $reconciled, $scoped, $edited, $this->assignmentRows(),
            $this->outcome($this->service->reconcileQueued()), $this->outcome($this->service->queueChangedTitles([0, -1]))]);
    }

    /** Output replacement filters archived tags and the queue drain preserves exclusions. */
    public function testRepositoryQueueOutputsExclusionsAndSamples(): void
    {
        $rule = $this->savedRule();
        self::assertSucceeded($this->repo->deleteQueueItems($this->queueIds()));
        $outputs = $this->outcome($this->repo->replaceOutputTags($rule->id, [2, 2, 3, 999]));
        $queued = $this->outcome($this->repo->queueTitles($rule->id, [0, -1, 2, 2, 1]));
        $again = $this->outcome($this->repo->queueTitles($rule->id, [1, 2]));
        self::assertSucceeded($this->repo->setExclusion($rule->id, 1, true, ' Original '));
        self::assertSucceeded($this->repo->setExclusion($rule->id, 1, true, ' Updated '));
        $exclusionId = (int) $this->db->querySingle("SELECT id FROM tag_definition_titles WHERE kind = 'exclusion'");
        $scope = self::assertSucceeded($this->repo->queuedScope($rule->id, 0));
        self::assertSucceeded($this->repo->queueFullReconcile($rule->id));
        $full = self::assertSucceeded($this->repo->queuedScope($rule->id, 1));
        $deleted = $this->outcome($this->repo->deleteQueueItems([$exclusionId, ...$this->queueIds()]));
        $exclusion = [$this->db->querySingle("SELECT reason FROM tag_definition_titles WHERE kind = 'exclusion'"),
            self::assertSucceeded($this->repo->exclusionTitleIds($rule->id))];
        $cleared = $this->outcome($this->service->setExclusion($rule->id, 1, false));
        self::assertSame([
            ['success', 2], [2], ['success', 2], ['success', 0],
            [false, [2], 1], [true, [], 1], ['success', 3], ['Updated', [1]], ['success', 1], [],
            [['id' => 3, 'title' => '/titles/three'], ['id' => 1, 'title' => 'Alpha']],
            ['success', []], ['success', 0], ['success', []],
        ], [$outputs, $this->findRule($rule->id)->tagIds, $queued, $again,
            [$scope['full'], $scope['title_ids'], count($scope['queue_ids'])],
            [$full['full'], $full['title_ids'], count($full['queue_ids'])], $deleted, $exclusion, $cleared,
            self::assertSucceeded($this->repo->exclusionTitleIds($rule->id)),
            self::assertSucceeded($this->repo->titleSamples([3, 1, 3, 2], 2)),
            $this->outcome($this->repo->titleSamples([1], 0)), $this->outcome($this->repo->deleteQueueItems([])),
            $this->outcome($this->repo->titleIdsForPaths([' ', '']))]);
    }

    /** Validation failures preserve the database and identify the refused input. */
    #[DataProvider('validationFailures')]
    public function testValidationRefusals(string $operation, string $message): void
    {
        $rule = $this->savedRule();
        $before = $this->snapshot();
        $result = match ($operation) {
            'empty name' => $this->service->save(null, ' ', true, 'maintain', 'any_file', '', [self::condition()], [1]),
            'long name' => $this->service->save(null, str_repeat('é', 121), true, 'maintain', 'any_file', '', [self::condition()], [1]),
            'assignment mode' => $this->service->save(null, 'New', true, 'wrong', 'any_file', '', [self::condition()], [1]),
            'file mode' => $this->service->save(null, 'New', true, 'maintain', 'wrong', '', [self::condition()], [1]),
            'conditions' => $this->service->save(null, 'New', true, 'maintain', 'any_file', '', ['bad', [], ['source' => 'title']], [1]),
            'outputs' => $this->service->save(null, 'New', true, 'maintain', 'any_file', '', [self::condition()], [0, -1]),
            'self dependency' => $this->service->save(null, 'New', true, 'maintain', 'any_file', '', [self::condition('title', 'title_tags', 'has_any', ['first'])], [1]),
            'missing update' => $this->service->save(999, 'New', true, 'maintain', 'any_file', '', [self::condition()], [1]),
            'missing preview' => $this->service->preview(999),
            'missing run' => $this->service->run(999),
            'missing enable' => $this->service->setEnabled(999, true),
            'invalid delete' => $this->service->delete(0),
            'invalid exclusion rule' => $this->service->setExclusion(0, 1, true),
            'invalid exclusion title' => $this->service->setExclusion($rule->id, 0, true),
            'unsaved mode' => $this->service->previewConditions([self::condition()], 'wrong'),
            'unsaved conditions' => $this->service->previewConditions([], 'any_file'),
            'disabled run' => $this->disabledRun($rule),
            default => self::fail('Unknown validation operation: ' . $operation),
        };
        self::assertSame([['failure', 'invalid_argument_failure'], $message, $before], [
            $this->outcome($result), $result->getMessage(), $this->snapshot(),
        ]);
    }

    /** @return array<string, array{string, string}> */
    public static function validationFailures(): array
    {
        $messages = [
            'empty name' => 'Rule name is required and must be 120 characters or fewer.',
            'long name' => 'Rule name is required and must be 120 characters or fewer.',
            'assignment mode' => 'Choose add-only or maintain assignment behavior.',
            'file mode' => 'Choose any-file, every-file, or no-file matching.',
            'conditions' => 'Add at least one valid rule condition.',
            'outputs' => 'Choose at least one output tag.',
            'self dependency' => 'A rule cannot depend on a tag it outputs.',
            'missing update' => 'The title tag rule no longer exists.',
            'missing preview' => 'The title tag rule no longer exists.',
            'missing run' => 'The title tag rule no longer exists.',
            'missing enable' => 'The rule no longer exists.',
            'invalid delete' => 'Choose a title tag rule.',
            'invalid exclusion rule' => 'Choose a title and an Auto Tagging rule.',
            'invalid exclusion title' => 'Choose a title and an Auto Tagging rule.',
            'unsaved mode' => 'Choose any-file, every-file, or no-file matching.',
            'unsaved conditions' => 'Add at least one valid rule condition.',
            'disabled run' => 'Enable the title tag rule before running it.',
        ];
        $cases = [];
        foreach ($messages as $operation => $message) {
            $cases[$operation] = [$operation, $message];
        }
        return $cases;
    }

    /** Database refusals propagate from the selected statement and transactional writes roll back. */
    #[DataProvider('databaseFailures')]
    public function testDatabaseFailureResults(string $operation, string $context, int $occurrence, bool $atomic): void
    {
        $rule = $this->savedRule();
        self::assertSucceeded($this->service->run($rule->id));
        $matcher = self::createStub(TitleTagRuleMatcher::class);
        $matcher->method('match')->willReturn(Result::successWithObject(new TitleTagRuleMatchResult(
            $context === 'titleSamples' && $occurrence === 2 ? [1, 2] : [1],
            [2],
            [3],
            ['Missing'],
        )));
        $this->service = $this->buildService($matcher);
        $before = $this->snapshot();
        $hit = $this->denyStatement($context, $occurrence);
        try {
            $result = $this->operation($operation, $rule);
        } finally {
            $this->db->setAuthorizer(null);
            $this->db->enableExceptions(true);
        }
        self::assertSame([true, ['failure', 'database_failure'], true], [
            $hit(), $this->outcome($result), !$atomic || $this->snapshot() === $before,
        ]);
    }

    /** @return array<string, array{string, string, int, bool}> */
    public static function databaseFailures(): array
    {
        $cases = [];
        $operations = [
            'save' => ['loadKeyToIdMap', 'listRules', 'outputTagIdsByRule', 'saveRow insert', 'replaceOutputTags delete', 'replaceOutputTags insert', 'queue', 'findById', 'outputTagIdsForRule'],
            'edit' => ['findById', 'assignedTitleIds', 'deleteRuleAssignments', 'saveRow update'],
            'preview' => ['findById', 'outputTagIdsForRule', 'exclusionTitleIds', 'titleIdsHoldingLiveTags', 'titleSamples'],
            'run' => ['findById', 'insertRuleAssignments', 'pushing tag mappings', 'updateRunStats'],
            'queue titles' => ['listRules', 'queue'],
            'queue paths' => ['titleIdsForPaths'],
            'drain' => ['listRules', 'queuedScope', 'findById', 'deleteQueueItems'],
            'exclude' => ['setExclusion insert', 'findById', 'deleteRuleAssignments'],
            'enable' => ['findById', 'saveRow update'],
            'delete' => ['findById', 'outputTagIdsForRule', 'assignedTitleIds', 'deleteRuleAssignments',
                'deleteRule dependency tag_definition_titles', 'deleteRule dependency tag_definition_tags', 'deleteRule assignments', 'deleteRule row'],
            'repo paths' => ['titleIdsForPaths'],
            'repo list' => ['listRules', 'outputTagIdsByRule'],
            'repo find' => ['findById', 'outputTagIdsForRule'],
            'repo queue' => ['queue'],
            'repo scope' => ['queuedScope'],
            'repo exclusions' => ['exclusionTitleIds'],
            'repo assigned' => ['assignedTitleIds'],
            'repo samples' => ['titleSamples'],
            'repo reconcile' => ['insertRuleAssignments', 'deleteRuleAssignments'],
            'repo remove' => ['deleteRuleAssignments'],
        ];
        foreach ($operations as $operation => $contexts) {
            foreach ($contexts as $context) {
                $atomic = in_array($operation, ['save', 'edit', 'exclude', 'enable', 'delete'], true)
                    || ($operation === 'run' && in_array($context, ['insertRuleAssignments', 'pushing tag mappings', 'updateRunStats'], true));
                $cases[$operation . ': ' . $context] = [$operation, $context, 1, $atomic];
            }
        }
        $cases['preview: unknown samples'] = ['preview', 'titleSamples', 2, false];
        return $cases;
    }

    /**
     * Matcher failures record failed statistics and preserve queued work and assignments. A drain
     * names the rule and goes on.
     */
    #[DataProvider('evaluationFailures')]
    public function testEvaluationFailures(bool $statsFailure, bool $queued): void
    {
        $rule = $this->savedRule();
        $matcher = self::createStub(TitleTagRuleMatcher::class);
        $matcher->method('match')->willReturn(Result::invalidArgumentFailure('Evaluation refused.'));
        $this->service = $this->buildService($matcher);
        if ($statsFailure) {
            $this->denyStatement('updateRunStats');
        }
        try {
            $result = $queued ? $this->service->reconcileQueued() : $this->service->run($rule->id);
        } finally {
            $this->db->setAuthorizer(null);
            $this->db->enableExceptions(true);
        }
        $reloaded = $this->findRule($rule->id);
        self::assertSame([
            $queued
                ? ['success', ['rules' => 0, 'titles' => 0, 'assignments' => 0, 'failures' => ['The rule "Movies" was not applied. Evaluation refused.']]]
                : ['failure', $statsFailure ? 'database_failure' : 'invalid_argument_failure'],
            match (true) {
                $queued       => 'Reconciled 0 rule(s) across 0 title outcome(s). The rule "Movies" was not applied. Evaluation refused.',
                $statsFailure => 'Rule evaluation and status recording failed.',
                default       => 'Evaluation refused.',
            },
            $statsFailure ? null : 'failed', $statsFailure ? null : 'Evaluation refused.', 0, 0, 0, 0, 1, [],
        ], [$this->outcome($result), $result->getMessage(), $reloaded->lastRunStatus, $reloaded->lastRunMessage,
            $reloaded->lastMatchCount, $reloaded->lastUnknownCount, $reloaded->lastAddedCount, $reloaded->lastRemovedCount,
            count($this->queueRows()), $this->assignmentRows()]);
    }

    /** @return array<string, array{bool, bool}> */
    public static function evaluationFailures(): array
    {
        return ['recorded' => [false, false], 'status also fails' => [true, false], 'queued failure' => [false, true]];
    }

    /** Transaction refusals become database failures without changing rule state. */
    #[DataProvider('transactionFailures')]
    public function testTransactionRefusals(string $operation, string $stage): void
    {
        $rule = $this->savedRule();
        $before = $this->snapshot();
        $this->db->enableExceptions(false);
        $this->db->setAuthorizer(static fn(int $action, ?string $name): int
            => $action === 22 && $name === $stage ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        try {
            $result = $this->operation($operation, $rule);
        } finally {
            $this->db->setAuthorizer(null);
            $this->db->enableExceptions(true);
        }
        self::assertSame([['failure', 'database_failure'], $before], [$this->outcome($result), $this->snapshot()]);
    }

    /** @return array<string, array{string, string}> */
    public static function transactionFailures(): array
    {
        $cases = [];
        foreach (['save', 'run', 'exclude', 'delete'] as $operation) {
            foreach (['BEGIN', 'COMMIT'] as $stage) {
                $cases[$operation . ': ' . $stage] = [$operation, $stage];
            }
        }
        return $cases;
    }

    /** A post-queue deletion prevents a save from reporting an unreloadable rule as successful. */
    public function testSavedRuleThatDisappearsCannotSucceed(): void
    {
        $this->db->exec("CREATE TRIGGER erase_rule AFTER INSERT ON tag_definition_titles WHEN NEW.kind = 'queued'
            BEGIN DELETE FROM tag_definition_tags WHERE definition_id = NEW.definition_id;
                DELETE FROM tag_definition_titles WHERE definition_id = NEW.definition_id;
                DELETE FROM tag_definitions WHERE id = NEW.definition_id; END");
        $before = $this->snapshot();
        $result = $this->service->save(null, 'Disappears', true, 'maintain', 'any_file', '', [self::condition()], [1]);
        self::assertSame([['failure', 'database_failure'], 'The saved title tag rule could not be reloaded.', $before], [
            $this->outcome($result), $result->getMessage(), $this->snapshot(),
        ]);
    }

    /** A policy ID cannot become an Auto Tagging rule exclusion. */
    public function testExcludingThroughPolicyIdRollsBack(): void
    {
        $this->db->exec("INSERT INTO tag_definitions (id, kind, name, name_normalized, created_at, updated_at) VALUES (50, 'policy', 'Policy', 'policy', '2026-10-06', '2026-10-06')");
        $before = $this->snapshot();
        $result = $this->service->setExclusion(50, 1, true);
        self::assertSame([['failure', 'invalid_argument_failure'], 'The Auto Tagging rule no longer exists.', $before], [
            $this->outcome($result), $result->getMessage(), $this->snapshot(),
        ]);
    }

    /** A shared producer permits an acyclic graph and an update cannot introduce a cycle. */
    public function testDependencyDiamondAndCycleRefusal(): void
    {
        $root = $this->savedRule();
        $child = self::assertSucceeded($this->service->save(null, 'Child', true, 'maintain', 'any_file', '', [
            self::condition('title', 'title_tags', 'has_any', ['first']),
        ], [2]));
        $this->db->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at)
            VALUES (4, 'fourth', 'Fourth', 'fourth', '2026-10-06', '2026-10-06')");
        $leaf = $this->service->save(null, 'Leaf', true, 'maintain', 'any_file', '', [
            self::condition('title', 'title_tags', 'has_any', ['first', 'second']),
        ], [4]);
        $before = $this->snapshot();
        $cycle = $this->service->save($root->id, 'Cycle', true, 'maintain', 'any_file', '', [
            self::condition('title', 'title_tags', 'has_any', ['fourth']),
        ], [1]);
        self::assertSame([
            'success', [2], ['failure', 'invalid_argument_failure'],
            'This rule would create a title-tag dependency cycle.', $before,
        ], [$leaf->getStatus()->value, $child->tagIds, $this->outcome($cycle), $cycle->getMessage(), $this->snapshot()]);
    }

    /** A stored scalar condition value produces an explanation without an array value list. */
    public function testStoredScalarValueHasNoExplanationList(): void
    {
        $id = self::assertSucceeded($this->repo->saveRow(null, 'Scalar', 'scalar', true, 'maintain', 'any_file', '', [
            ['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => 'movie'],
        ]));
        $matcher = self::createStub(TitleTagRuleMatcher::class);
        $matcher->method('match')->willReturn(Result::successWithObject(new TitleTagRuleMatchResult([], [], [], [])));
        $result = $this->buildService($matcher)->preview($id);
        self::assertSame(['success', 'Any file: title.kind eq'], [
            $result->getStatus()->value, $result->isSuccess() ? $result->getValue()->explanation : null,
        ]);
    }

    /** The matcher and write transaction share the migrated connection. */
    private function buildService(TitleTagRuleMatcher $matcher): TitleTagRuleService
    {
        return new TitleTagRuleService($this->repo, $this->tags, $matcher, $this->transaction, $this->pushes, $this->extensionGroups());
    }

    /** Saves a maintained rule with one active output. */
    private function savedRule(string $mode = 'any_file'): TitleTagRule
    {
        return self::assertSucceeded($this->service->save(null, 'Movies', true, 'maintain', $mode, '', [self::condition()], [1]));
    }

    /**
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private static function condition(string $source = 'title', string $field = 'kind', string $operator = 'eq', array $values = ['movie']): array
    {
        return ['id' => 'condition', 'source' => $source, 'field' => $field, 'operator' => $operator,
            'values' => $values, 'connector' => 'and', 'enabled' => true];
    }

    /**
     * Disables the rule before checking the run guard.
     * @return Result<mixed>
     */
    private function disabledRun(TitleTagRule $rule): Result
    {
        $this->db->exec('UPDATE tag_definitions SET enabled = 0 WHERE id = ' . $rule->id);
        $result = $this->service->run($rule->id);
        $this->db->exec('UPDATE tag_definitions SET enabled = 1 WHERE id = ' . $rule->id);
        return $result;
    }

    /**
     * Executes one public operation against the fixture rule.
     * @return Result<mixed>
     */
    private function operation(string $operation, TitleTagRule $rule): Result
    {
        return match ($operation) {
            'save' => $this->service->save(null, 'New', true, 'maintain', 'any_file', '', [self::condition()], [1]),
            'edit' => $this->service->save($rule->id, 'Edited', true, 'maintain', 'any_file', '', [self::condition()], [2]),
            'preview' => $this->service->preview($rule->id),
            'run' => $this->service->run($rule->id),
            'queue titles' => $this->service->queueChangedTitles([1]),
            'queue paths' => $this->service->queueChangedTitlePaths(['/titles/one']),
            'drain' => $this->service->reconcileQueued(),
            'exclude' => $this->service->setExclusion($rule->id, 1, true),
            'enable' => $this->service->setEnabled($rule->id, true),
            'delete' => $this->service->delete($rule->id),
            'repo paths' => $this->repo->titleIdsForPaths(['/titles/one']),
            'repo list' => $this->repo->listRules(),
            'repo find' => $this->repo->findById($rule->id),
            'repo queue' => $this->repo->queueTitles($rule->id, [1]),
            'repo scope' => $this->repo->queuedScope($rule->id, 10),
            'repo exclusions' => $this->repo->exclusionTitleIds($rule->id),
            'repo assigned' => $this->repo->assignedTitleIds($rule->id),
            'repo samples' => $this->repo->titleSamples([1], 1),
            'repo reconcile' => $this->repo->reconcileAssignments($rule, [2], [1]),
            'repo remove' => $this->repo->removeAssignmentsForRule($rule, [1]),
            default => self::fail('Unknown database operation: ' . $operation),
        };
    }

    /** Denies preparation at a runner context without replacing the repository or its SQL. */
    private function denyStatement(string $context, int $occurrence = 1): \Closure
    {
        $this->factory->forgetCachedStatements();
        $this->db->enableExceptions(false);
        $seen = 0;
        $denied = false;
        $this->db->setAuthorizer(static function (int $action) use ($context, $occurrence, &$seen, &$denied): int {
            if (!in_array($action, [9, 18, 21, 23], true)) {
                return \Pdo\Sqlite::OK;
            }
            foreach (debug_backtrace() as $frame) {
                if (($frame['class'] ?? '') === \App\Core\Database\SqliteStatementRunner::class
                    && ($frame['args'][2] ?? null) === $context) {
                    if ($context === 'titleSamples' && $occurrence === 2) {
                        $rawBindings = $frame['args'][1] ?? null;
                        $bindings = is_array($rawBindings) ? array_values($rawBindings) : [];
                        $firstBinding = $bindings[0] ?? null;
                        if (!is_array($firstBinding) || ($firstBinding[0] ?? null) !== 3) {
                            break;
                        }
                    }
                    if ($context === 'titleSamples' && $occurrence === 2 || ++$seen >= $occurrence) {
                        $denied = true;
                        return \Pdo\Sqlite::DENY;
                    }
                    break;
                }
            }
            return \Pdo\Sqlite::OK;
        });
        return static function () use (&$denied): bool {
            return $denied;
        };
    }

    /** Returns a persisted rule or fails the fixture's setup. */
    private function findRule(int $id): TitleTagRule
    {
        $rule = self::assertSucceeded($this->repo->findById($id));
        if ($rule === null) {
            self::fail('The fixture rule does not exist.');
        }
        return $rule;
    }

    /** @return list<int> */
    private function queueIds(): array
    {
        return array_map(static fn(array $row): int => \App\Core\Utils\RowCast::int($row['id']), $this->queueRows());
    }

    /** @return list<array<string, mixed>> */
    private function queueRows(): array
    {
        return $this->rows('SELECT id, definition_id, media_title_id, kind FROM tag_definition_titles ORDER BY id');
    }

    /** @return list<list<mixed>> */
    private function assignmentRows(): array
    {
        return array_map(array_values(...), $this->rows(
            'SELECT media_title_id, tag_id, source_kind, source_key FROM media_title_tags ORDER BY media_title_id, tag_id, source_kind, source_key',
        ));
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function snapshot(): array
    {
        $state = [];
        foreach (['tag_definitions', 'tag_definition_tags', 'tag_definition_titles', 'media_title_tags'] as $table) {
            $state[$table] = $this->rows('SELECT * FROM ' . $table . ' ORDER BY rowid');
        }
        return $state;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        if ($result === false) {
            self::fail($this->db->lastErrorMsg());
        }
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }
        $result->finalize();
        return $rows;
    }
}
