<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Remote\TitleTagPushEnqueuer;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagRuleService;
use App\Library\TitleTags\TitleTagService;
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

/**
 * Holds every Auto Tagging rule to a slow and simple answer over random small libraries.
 *
 * Each round invents a library of a few titles and files and a rule over it, and works out in
 * plain PHP what the rule's conditions and files describe for every title: a match, no match, or
 * undecided because MediaInfo has not read a file the answer depends on, or because every file
 * the rule looks at went missing from disk. The rule engine must tag no title the simple answer does not call
 * a match, let go of none it does not call no match, and agree with it exactly once MediaInfo has
 * read every file. The round then holds
 * Run Now to the preview: the titles that gain a tag are the preview's titles to add, the titles
 * that lose one are its titles to remove, a second run changes nothing, and no run touches a tag
 * a person or an app gave.
 */
final class TitleTagRulePropertyTest extends TestCase
{
    use ProvidesDefaultExtensionGroups;

    private const int ROUNDS = 600;
    private const string NOW = '2026-11-30 00:00:00';

    private SqliteConnection $db;
    private TitleTagService $tags;
    private TitleTagRuleService $rules;

    /** @var array<string, list<string>> */
    private array $groups;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();

        $tagRepository = new TitleTagRepository($mainDatabase, $logger, $factory);
        $transaction = new MediaWriteTransaction($mainDatabase, $logger, $factory);
        $enqueuer = new TitleTagPushEnqueuer($mainDatabase, $logger, $factory, new TitleTagOwedPushRepository($mainDatabase, $logger, $factory));
        $this->tags = new TitleTagService(
            $tagRepository,
            new TitleTagAssignmentRepository($mainDatabase, $logger, $factory),
            new UiPresetRepository($mainDatabase, $logger, new ResultHandler($logger), $factory),
            new InMemoryTitleTagPinStore(),
            $transaction,
            $enqueuer,
            RemoteTagPushFixture::drainer($mainDatabase, $logger, $factory, $transaction),
            new ResultHandler($logger),
        );
        $lookups = self::createStub(MediaManagerLookupRepository::class);
        $lookups->method('loadTagMapsByType')->willReturn(Result::successWithArray([]));
        $lookups->method('loadCustomFormatMapsByType')->willReturn(Result::successWithArray([]));
        $lookups->method('loadConnectionTypeMap')->willReturn(Result::successWithArray([]));
        $extensionGroups = $this->extensionGroups();
        $this->groups = $extensionGroups->getMergedGroups();
        $resolver = new MediaFilterRuleResolver(
            $lookups,
            $logger,
            $extensionGroups,
            new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
            $tagRepository,
        );
        $this->rules = new TitleTagRuleService(
            new TitleTagRuleRepository($mainDatabase, $logger, $factory, new ResultHandler($logger)),
            $tagRepository,
            new MediaTableTitleTagRuleMatcher($mainDatabase, $logger, $factory, new MediaTableQueryBuilder(new FilterConditionBuilder()), $resolver, FixedLibraryRegistry::of([])),
            $transaction,
            $enqueuer,
            $extensionGroups,
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEveryRuleTagsWhatItsConditionsAndFilesDescribeAndRunNowDoesWhatThePreviewLists(): void
    {
        for ($round = 1; $round <= self::ROUNDS; $round++) {
            mt_srand($round);
            $this->emptyLibrary();
            $library = $this->inventLibrary();
            $this->writeLibrary($library);
            $rule = $this->inventRule($round);
            $where = 'Round ' . $round . ', ' . json_encode($rule + ['library' => $library]);

            $saved = $this->rules->save(null, 'Rule ' . $round, true, $rule['assignment'], $rule['mode'], $rule['extensions'], $rule['conditions'], $rule['tag_ids']);
            self::assertTrue($saved->isSuccess(), $saved->getMessage() . ' ' . $where);
            $ruleId = $saved->getValue()->id;
            if ($rule['archived_tag_id'] !== null) {
                self::assertTrue($this->tags->setArchived($rule['archived_tag_id'], true)->isSuccess(), $where);
            }
            foreach ($rule['excluded'] as $titleId) {
                self::assertTrue($this->rules->setExclusion($ruleId, $titleId, true)->isSuccess(), $where);
            }
            $this->giveByHandAndByApp($rule['tag_ids']);
            $othersBefore = $this->rowsOfOthers();

            $this->holdToTheSimpleAnswer($ruleId, $library, $rule, $where);
            $this->holdRunNowToThePreview($ruleId, $rule, $where);

            // The library changes under the rule, as a scan changes it, and the same holds again,
            // now with the tags of the first run to keep or to let go of.
            $library = $this->changeLibrary($library);
            $this->emptyFiles();
            $this->writeLibrary($library, titles: false);
            $where .= ', then ' . json_encode($library);
            $this->holdToTheSimpleAnswer($ruleId, $library, $rule, $where);
            $this->holdRunNowToThePreview($ruleId, $rule, $where);

            self::assertSame($othersBefore, $this->rowsOfOthers(), 'A run changed a tag a person or an app gave. ' . $where);
        }
    }

    /**
     * @param array<int, array{kind: string, files: list<array{id: int, extension: string, remux: bool, live: bool, read: bool, hevc: bool}>}> $library
     * @param array{mode: string, extensions: string, kinds: list<string>, any: bool, excluded: list<int>} $rule
     */
    private function holdToTheSimpleAnswer(int $ruleId, array $library, array $rule, string $where): void
    {
        $preview = $this->rules->preview($ruleId);
        self::assertTrue($preview->isSuccess(), $preview->getMessage() . ' ' . $where);
        $answer = $this->simpleAnswer($library, $rule);
        $tagged = [...$preview->getValue()->matchingTitleIds, ...$preview->getValue()->excludedTitleIds];
        sort($tagged);

        self::assertSame([], array_values(array_diff($tagged, $answer['match'])), 'The rule matches a title its conditions and files do not describe. ' . $where);
        self::assertSame([], array_values(array_diff($preview->getValue()->nonMatchingTitleIds, $answer['no_match'])), 'The rule rules out a title its conditions and files do not rule out. ' . $where);
        $unread = array_filter(array_merge(...array_column($library, 'files')), static fn(array $file): bool => $file['live'] && !$file['read']);
        if ($unread === [] || !in_array('hevc', $rule['kinds'], true)) {
            self::assertSame($answer['match'], $tagged, 'With every file read, the rule matches exactly what it describes. ' . $where);
            self::assertSame($answer['no_match'], $preview->getValue()->nonMatchingTitleIds, $where);
            self::assertSame($answer['undecided'], $preview->getValue()->unknownTitleIds, 'With every file read, only a title whose files are all missing is undecided. ' . $where);
        }
        $every = [...$tagged, ...$preview->getValue()->nonMatchingTitleIds, ...$preview->getValue()->unknownTitleIds];
        sort($every);
        self::assertSame(array_keys($library), $every, 'Each title is in exactly one answer. ' . $where);
    }

    /** @param array{tag_ids: list<int>, archived_tag_id: int|null, excluded: list<int>} $rule */
    private function holdRunNowToThePreview(int $ruleId, array $rule, string $where): void
    {
        $preview = $this->rules->preview($ruleId);
        self::assertTrue($preview->isSuccess(), $preview->getMessage() . ' ' . $where);
        $before = $this->ruleRows($ruleId);

        $run = $this->rules->run($ruleId);

        self::assertTrue($run->isSuccess(), $run->getMessage() . ' ' . $where);
        $after = $this->ruleRows($ruleId);
        $gained = [];
        $lost = [];
        foreach (array_diff($after, $before) as $row) {
            $gained[(int) explode(':', $row)[0]] = true;
        }
        foreach (array_diff($before, $after) as $row) {
            $lost[(int) explode(':', $row)[0]] = true;
        }
        ksort($gained);
        ksort($lost);
        $toAdd = $preview->getValue()->assignmentTitleIdsToAdd;
        $toRemove = $preview->getValue()->assignmentTitleIdsToRemove;
        sort($toAdd);
        sort($toRemove);
        self::assertSame($toAdd, array_keys($gained), 'Run Now tagged other titles than the preview listed to add. ' . $where);
        self::assertSame($toRemove, array_keys($lost), 'Run Now let go of other titles than the preview listed to remove. ' . $where);
        self::assertSame([], array_values(array_intersect(array_keys($gained), $rule['excluded'])), 'A title the rule is kept off was tagged. ' . $where);
        foreach ($after as $row) {
            self::assertNotSame($rule['archived_tag_id'], (int) explode(':', $row)[1], 'A run gave an archived tag. ' . $where);
        }

        $again = $this->rules->preview($ruleId);
        self::assertTrue($again->isSuccess(), $again->getMessage() . ' ' . $where);
        self::assertSame([], $again->getValue()->assignmentTitleIdsToAdd, 'A preview after the run still lists titles to add. ' . $where);
        self::assertSame([], $again->getValue()->assignmentTitleIdsToRemove, 'A preview after the run still lists titles to remove. ' . $where);
        self::assertTrue($this->rules->run($ruleId)->isSuccess(), $where);
        self::assertSame($after, $this->ruleRows($ruleId), 'A second run changed a tag. ' . $where);
    }

    /**
     * What the rule describes, worked out one title and one file at a time. A file's answer is
     * true, false, or null where MediaInfo has not read a file whose video track decides it, and a
     * title with no live file the rule looks at is undecided when one of them went missing from disk.
     *
     * @param array<int, array{kind: string, files: list<array{id: int, extension: string, remux: bool, live: bool, read: bool, hevc: bool}>}> $library
     * @param array{mode: string, extensions: string, kinds: list<string>, any: bool} $rule
     * @return array{match: list<int>, no_match: list<int>, undecided: list<int>}
     */
    private function simpleAnswer(array $library, array $rule): array
    {
        $scope = $this->extensionsOf($rule['extensions']);
        $answer = ['match' => [], 'no_match' => [], 'undecided' => []];
        foreach ($library as $titleId => $title) {
            $files = [];
            $missing = false;
            foreach ($title['files'] as $file) {
                if ($scope !== null && !in_array($file['extension'], $scope, true)) {
                    continue;
                }
                if (!$file['live']) {
                    $missing = $missing || self::goneReason($file['id']) === DeleteReason::MISSING;
                    continue;
                }
                $parts = [];
                foreach ($rule['kinds'] as $kind) {
                    $parts[] = match ($kind) {
                        'movie' => $title['kind'] === 'movie',
                        'remux' => $file['remux'],
                        default => $file['read'] ? $file['hevc'] : null,
                    };
                }
                $decider = $rule['any'] ? true : false;
                $files[] = in_array($decider, $parts, true) ? $decider : (in_array(null, $parts, true) ? null : !$decider);
            }
            $verdict = match (true) {
                $files === [] => $missing ? null : false,
                $rule['mode'] === 'any_file' => in_array(true, $files, true) ? true : (in_array(null, $files, true) ? null : false),
                $rule['mode'] === 'every_file' => in_array(false, $files, true) ? false : (in_array(null, $files, true) ? null : true),
                default => in_array(true, $files, true) ? false : (in_array(null, $files, true) ? null : true),
            };
            $answer[$verdict === null ? 'undecided' : ($verdict ? 'match' : 'no_match')][] = $titleId;
        }

        return $answer;
    }

    /**
     * Why a file that is not live is gone: an odd id went missing from disk, and an even id was
     * moved to the trash, so a round holds both a file that may come back and one that will not.
     */
    private static function goneReason(int $fileId): string
    {
        return $fileId % 2 === 1 ? DeleteReason::MISSING : DeleteReason::TRASHED;
    }

    /** @return list<string>|null the extensions a rule's field names, or null for every file */
    private function extensionsOf(string $field): ?array
    {
        if ($field === '') {
            return null;
        }
        $extensions = [];
        foreach (explode(', ', $field) as $word) {
            $extensions = [...$extensions, ...(str_starts_with($word, '@') ? $this->groups[substr($word, 1)] : [$word])];
        }

        return $extensions;
    }

    /** @return array<int, array{kind: string, files: list<array{id: int, extension: string, remux: bool, live: bool, read: bool, hevc: bool}>}> */
    private function inventLibrary(): array
    {
        $library = [];
        $fileId = 100;
        foreach (range(1, mt_rand(1, 6)) as $titleId) {
            $files = [];
            for ($count = mt_rand(0, 3); $count > 0; $count--) {
                $files[] = [
                    'id' => $fileId++,
                    'extension' => ['mkv', 'mp4', 'srt', 'jpg', 'iso', 'flac'][mt_rand(0, 5)],
                    'remux' => mt_rand(0, 2) === 0,
                    'live' => mt_rand(0, 5) !== 0,
                    'read' => mt_rand(0, 3) !== 0,
                    'hevc' => mt_rand(0, 1) === 0,
                ];
            }
            $library[$titleId] = ['kind' => mt_rand(0, 1) === 0 ? 'movie' : 'series', 'files' => $files];
        }

        return $library;
    }

    /**
     * The same titles after a scan: a title changes its kind, a file goes or comes back, and
     * MediaInfo reads files it had not read.
     *
     * @param array<int, array{kind: string, files: list<array{id: int, extension: string, remux: bool, live: bool, read: bool, hevc: bool}>}> $library
     * @return array<int, array{kind: string, files: list<array{id: int, extension: string, remux: bool, live: bool, read: bool, hevc: bool}>}>
     */
    private function changeLibrary(array $library): array
    {
        foreach ($library as $titleId => $title) {
            if (mt_rand(0, 2) === 0) {
                $library[$titleId]['kind'] = $title['kind'] === 'movie' ? 'series' : 'movie';
            }
            $files = [];
            foreach ($title['files'] as $file) {
                $file['live'] = mt_rand(0, 3) === 0 ? !$file['live'] : $file['live'];
                $file['read'] = $file['read'] || mt_rand(0, 1) === 0;
                $file['hevc'] = mt_rand(0, 4) === 0 ? !$file['hevc'] : $file['hevc'];
                $files[] = $file;
            }
            $library[$titleId]['files'] = $files;
        }

        return $library;
    }

    /**
     * @return array{assignment: string, mode: string, extensions: string, kinds: list<string>, any: bool,
     *     conditions: list<array<string, mixed>>, tag_ids: list<int>, archived_tag_id: int|null, excluded: list<int>}
     */
    private function inventRule(int $round): array
    {
        $kinds = ['movie', 'remux', 'hevc'];
        shuffle($kinds);
        $kinds = array_slice($kinds, 0, mt_rand(1, 3));
        $any = mt_rand(0, 1) === 0;
        $conditions = [];
        foreach ($kinds as $kind) {
            [$source, $field, $operator, $value] = match ($kind) {
                'movie' => ['title', 'kind', 'eq', 'movie'],
                'remux' => ['file', 'filename', 'contains', 'remux'],
                default => ['video', 'format', 'eq', 'HEVC'],
            };
            $conditions[] = ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => [$value], 'connector' => $any ? 'or' : 'and', 'enabled' => true];
        }
        $tagIds = [];
        foreach (range(1, mt_rand(1, 2)) as $number) {
            $tag = $this->tags->save(null, 'Tag ' . $round . ' ' . $number);
            self::assertTrue($tag->isSuccess(), $tag->getMessage());
            $tagIds[] = $tag->getValue()->id;
        }

        return [
            'assignment' => mt_rand(0, 2) === 0 ? 'add_only' : 'maintain',
            'mode' => ['any_file', 'every_file', 'no_file'][mt_rand(0, 2)],
            'extensions' => ['', '@video', 'mkv', '@video, @disc', 'srt, jpg', '@audio'][mt_rand(0, 5)],
            'kinds' => $kinds,
            'any' => $any,
            'conditions' => $conditions,
            'tag_ids' => $tagIds,
            'archived_tag_id' => count($tagIds) === 2 && mt_rand(0, 2) === 0 ? $tagIds[1] : null,
            'excluded' => mt_rand(0, 3) === 0 ? [1] : [],
        ];
    }

    /**
     * @param array<int, array{kind: string, files: list<array{id: int, extension: string, remux: bool, live: bool, read: bool, hevc: bool}>}> $library
     */
    private function writeLibrary(array $library, bool $titles = true): void
    {
        $now = self::NOW;
        foreach ($library as $titleId => $title) {
            if ($titles) {
                self::assertTrue($this->db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at)
                    VALUES ({$titleId}, 'Title {$titleId}', '/media/title-{$titleId}', '{$title['kind']}', '{$now}', '{$now}')"));
            } else {
                self::assertTrue($this->db->exec("UPDATE media_titles SET kind = '{$title['kind']}' WHERE id = {$titleId}"));
            }
            foreach ($title['files'] as $file) {
                $name = ($file['remux'] ? 'Remux ' : 'Plain ') . $file['id'] . '.' . $file['extension'];
                $deleted = $file['live'] ? 'NULL' : "'{$now}'";
                $reason = $file['live'] ? 'NULL' : "'" . self::goneReason($file['id']) . "'";
                self::assertTrue($this->db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ({$file['id']}, {$titleId}, '{$now}', '{$now}')"));
                self::assertTrue($this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason)
                    VALUES ({$file['id']}, {$file['id']}, '/media/title-{$titleId}/{$name}', '{$name}', '{$file['extension']}', 1, 1, '{$now}', {$deleted}, {$reason})"));
                if (!$file['read']) {
                    continue;
                }
                self::assertTrue($this->db->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, file_size, created_at, updated_at)
                    VALUES ({$file['id']}, 1, 1, 1, '{$now}', '{$now}')"));
                if ($file['hevc']) {
                    self::assertTrue($this->db->exec("INSERT INTO mediainfo_video_tracks (media_file_id, format) VALUES ({$file['id']}, 'HEVC')"));
                }
            }
        }
    }

    /**
     * A person gives title 1 the rule's first tag by hand and an app's link gives it to title 2,
     * so a run that takes its own tag off has two neighbors it must leave.
     *
     * @param list<int> $tagIds
     */
    private function giveByHandAndByApp(array $tagIds): void
    {
        $now = self::NOW;
        self::assertTrue($this->db->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at)
            SELECT id, {$tagIds[0]}, CASE id WHEN 1 THEN 'manual' ELSE 'integration' END, CASE id WHEN 1 THEN 'manual' ELSE 'mapping:999' END, '{$now}', '{$now}'
              FROM media_titles WHERE id IN (1, 2)"));
    }

    private function emptyLibrary(): void
    {
        $this->emptyFiles();
        foreach (['media_title_tags', 'tag_definition_titles', 'tag_definition_tags', 'tag_definitions', 'media_titles'] as $table) {
            self::assertTrue($this->db->exec('DELETE FROM ' . $table));
        }
    }

    private function emptyFiles(): void
    {
        foreach (['mediainfo_video_tracks', 'mediainfo_general_tracks', 'media_files', 'media_items'] as $table) {
            self::assertTrue($this->db->exec('DELETE FROM ' . $table));
        }
    }

    /** @return list<string> each row the rule owns, as title and tag */
    private function ruleRows(int $ruleId): array
    {
        return $this->column("SELECT media_title_id || ':' || tag_id FROM media_title_tags WHERE source_kind = 'rule' AND source_key = '{$ruleId}' ORDER BY media_title_id, tag_id");
    }

    /** @return list<string> each row a person or an app owns */
    private function rowsOfOthers(): array
    {
        return $this->column("SELECT media_title_id || ':' || tag_id || ':' || source_kind || ':' || source_key FROM media_title_tags WHERE source_kind <> 'rule' ORDER BY 1");
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $rows = [];
        $query = $this->db->query($sql);
        self::assertNotFalse($query);
        while (is_array($row = $query->fetchArray(SQLITE3_NUM))) {
            $rows[] = RowCast::string($row[0]);
        }
        $query->finalize();

        return $rows;
    }
}
