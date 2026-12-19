<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Libraries\LibraryRepository;
use App\MediaTable\Presets\UiPreset;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\StyleWhenQueryBuilder;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\MediaRowEnrichmentRepository;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\StyleEvaluator;
use App\Web\Services\StyleWhenMatcher;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * Only When groups answered from the database. File 1 is French with a default English dub and
 * a forced subtitle, file 2 is English with a commentary, and file 3 has no tracks.
 */
final class StyleWhenMatcherTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
        self::assertTrue($this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (1, '/a.mkv', 'a.mkv', 'mkv', 10, 0, '2026-01-01'), (2, '/b.mkv', 'b.mkv', 'mkv', 20, 0, '2026-01-01'), (3, '/c.mp4', 'c.mp4', 'mp4', 30, 0, '2026-01-01')"));
        self::assertTrue($this->db->exec('INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, stream_kind_order, language, "default") VALUES
            (1, 1, 0, \'fr\', 0), (1, 2, 1, \'en\', 1), (2, 1, 0, \'en\', 1), (2, 2, 1, \'en\', 0)'));
        self::assertTrue($this->db->exec('INSERT INTO mediainfo_text_tracks (media_file_id, stream_order, stream_kind_order, language, forced) VALUES (1, 3, 0, \'en\', 1), (2, 3, 0, \'en\', 0)'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testASameRuleOnTheCellsSourceTestsTheCellsTrack(): void
    {
        self::assertSame([[1, 1], [2, 0]], $this->decorated('audio.language', [self::rule('audio', 'default', '1', ['track' => 'same'])]));
    }

    public function testEverySameRuleOnTheCellsSourceHoldsOnTheCellsTrack(): void
    {
        self::assertSame([[2, 1]], $this->decorated('audio.language', [
            self::rule('audio', 'language', 'en', ['track' => 'same']),
            self::rule('audio', 'default', '0', ['track' => 'same']),
        ]));
    }

    public function testANegatedSameRuleTestsTheCellsTrack(): void
    {
        self::assertSame([[1, 0]], $this->decorated('audio.language', [
            ['operator' => 'neq'] + self::rule('audio', 'language', 'en', ['track' => 'same']),
        ]));
    }

    public function testARuleOnAnyTrackTestsTheFile(): void
    {
        self::assertSame([[1, 0], [1, 1]], $this->decorated('audio.language', [self::rule('text', 'forced', '1')]));
    }

    public function testASameRuleOnAnotherSourceMeansAnyTrackOfIt(): void
    {
        self::assertSame([[1, 0], [1, 1]], $this->decorated('audio.language', [self::rule('text', 'forced', '1', ['track' => 'same'])]));
    }

    public function testTheCellsTrackAndTheFileAreAnded(): void
    {
        self::assertSame([[1, 1]], $this->decorated('audio.language', [
            self::rule('audio', 'default', '1', ['track' => 'same']),
            self::rule('text', 'forced', '1'),
        ]));
    }

    public function testOrGroupsApplyToTheCellsTrack(): void
    {
        self::assertSame([[1, 1], [2, 0], [2, 1]], $this->decorated('audio.language', [
            self::rule('audio', 'default', '1', ['track' => 'same', 'connector' => 'or']),
            ['operator' => 'is_not_null'] + self::rule('audio', 'language', '', ['track' => 'same', 'connector' => 'and']),
            self::rule('text', 'forced', '0'),
        ]));
    }

    public function testAnotherColumnReadsASameRuleAsAnyTrackOfTheFile(): void
    {
        $rules = [self::rule('audio', 'language', 'fr', ['track' => 'same'])];

        self::assertSame([[1, 0], [1, 1]], $this->decorated('file.filename', $rules));
    }

    /** File 1 and file 2 share an item, so the item holds two files and file 3's holds one. */
    public function testACalculatedRuleAndAComparisonOfOneReadThePagesOwnRows(): void
    {
        $this->identify();

        self::assertSame([[1, 0], [1, 1], [2, 0], [2, 1]], $this->decorated('audio.language', [['operator' => 'gte'] + self::rule('calc_file', 'item_file_count', '2')]));
        self::assertSame([[3, 0], [3, 1]], $this->decorated('audio.language', [['operator' => 'eq'] + self::rule('calc_title', 'file_count', '1')]));
        self::assertSame([[3, 0], [3, 1]], $this->decorated('audio.language', [
            ['operator' => 'eq', 'values' => [], 'compare_to' => ['source' => 'calc_title', 'field' => 'total_file_size']] + self::rule('file', 'file_size', ''),
        ]));
    }

    public function testAPeopleRuleReadsTheTitlesAndTracksOfThePage(): void
    {
        $this->identify();
        self::assertTrue($this->db->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'Ann', '2026-01-01', '2026-01-01'), (2, 'Bob', '2026-01-01', '2026-01-01')"));
        self::assertTrue($this->db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at) VALUES (1, 1, 'actor', '2026-01-01', '2026-01-01'), (2, 2, 'actor', '2026-01-01', '2026-01-01')"));

        self::assertSame([[1, 0], [1, 1], [2, 0], [2, 1]], $this->decorated('audio.language', [self::rule('people', 'person', 'Ann')]));
        self::assertSame([[3, 0], [3, 1]], $this->decorated('audio.language', [self::rule('title', 'actors', 'Bob')]));
    }

    /** A title rule tests the title row of each file, so it never lists the items of every title. */
    public function testATitleEqualityReadsTheTitlesOfThePage(): void
    {
        $this->identify();
        $rules = [self::rule('title', 'title', 'Two')];

        self::assertSame([[3, 0], [3, 1]], $this->decorated('audio.language', $rules));
        $query = (new StyleWhenQueryBuilder(new FilterConditionBuilder()))->build($rules, null, [1, 2, 3]);
        self::assertNotNull($query);
        self::assertStringNotContainsString('SELECT _smi.id', $query->sql);
    }

    public function testADisabledRuleIsLeftOutAndAGroupWithNoneLeftMatchesNothing(): void
    {
        self::assertSame([], $this->decorated('audio.language', [['enabled' => false] + self::rule('audio', 'default', '1')]));
        self::assertSame([], $this->decorated('audio.language', [self::rule('plex_title', 'title', 'x')]));
    }

    public function testOnlyThePagesFilesAreAsked(): void
    {
        $evaluator = $this->evaluator('file.filename', [self::rule('file', 'file_extension', 'mkv')]);
        $this->matcher()->resolve($evaluator, [2, 3], ['file.filename']);

        self::assertNull($evaluator->evaluate('file.filename', 'a.mkv', 1));
        self::assertNotNull($evaluator->evaluate('file.filename', 'b.mkv', 2));
        self::assertNull($evaluator->evaluate('file.filename', 'c.mp4', 3));
    }

    public function testAStyleOnNoVisibleColumnRunsNoQuery(): void
    {
        $repository = $this->createMock(MediaRowEnrichmentRepository::class);
        $repository->expects($this->never())->method('fetchStyleWhenMatches');

        $this->matcher($repository)->resolve($this->evaluator('audio.language', [self::rule('audio', 'default', '1')]), [1], ['text.language']);
    }

    public function testAFailedQueryLeavesTheStyleUnmatched(): void
    {
        $repository = self::createStub(MediaRowEnrichmentRepository::class);
        $repository->method('fetchStyleWhenMatches')->willReturn(Result::databaseFailure('locked'));
        $evaluator = $this->evaluator('audio.language', [self::rule('audio', 'default', '1')]);

        $this->matcher($repository)->resolve($evaluator, [1], ['audio.language']);

        self::assertNull($evaluator->evaluate('audio.language', 'en', 1));
    }

    /** Titles 1 and 2 with one item each, and the files that carry them. */
    private function identify(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO media_titles (id, title_path, kind, title, created_at, updated_at) VALUES (1, '/one', 'movie', 'One', '2026-01-01', '2026-01-01'), (2, '/two', 'movie', 'Two', '2026-01-01', '2026-01-01')"));
        self::assertTrue($this->db->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'media', '2026-01-01', '2026-01-01'), (2, 2, 'media', '2026-01-01', '2026-01-01')"));
        self::assertTrue($this->db->exec('UPDATE media_files SET media_item_id = CASE id WHEN 3 THEN 2 ELSE 1 END'));
    }

    /**
     * The `[file, part]` pairs a style on one column decorates, over two parts of each file.
     *
     * @param list<array<string, mixed>> $when
     * @return list<array{int, int}>
     */
    private function decorated(string $column, array $when): array
    {
        $evaluator = $this->evaluator($column, $when);
        $this->matcher()->resolve($evaluator, [1, 2, 3], [$column]);
        $out = [];
        foreach ([1, 2, 3] as $file) {
            foreach ([0, 1] as $part) {
                if ($evaluator->evaluate($column, 'value', $file, $part, 2) !== null) {
                    $out[] = [$file, $part];
                }
            }
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $when */
    private function evaluator(string $column, array $when): StyleEvaluator
    {
        [$source, $field] = explode('.', $column, 2);
        $style = ['id' => 's', 'columns' => [['source' => $source, 'field' => $field]], 'operator' => 'is_not_null', 'values' => [], 'when' => $when, 'decoration' => ['icon' => 'fa-star']];
        $preset = new UiPreset(1, 'style', 'P', false, false, ['version' => 2, 'styles' => [$style]], '', '');

        return new StyleEvaluator([$preset], self::visibility());
    }

    private function matcher(?MediaRowEnrichmentRepository $repository = null): StyleWhenMatcher
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listLibraries')->willReturn(Result::successWithArray([], 'none'));

        $lookups = self::createStub(MediaManagerLookupRepository::class);
        $lookups->method('loadTagMapsByType')->willReturn(Result::successWithArray([], 'tags'));
        $lookups->method('loadConnectionTypeMap')->willReturn(Result::successWithArray([], 'connections'));

        return new StyleWhenMatcher(
            new MediaFilterRuleResolver($lookups, $logger, self::createStub(ExtensionGroupService::class), self::visibility()),
            new StyleWhenQueryBuilder(new FilterConditionBuilder()),
            $repository ?? new MediaRowEnrichmentRepository($main, $logger, new SqliteRunnerFactory()),
            $libraries,
            new ResultHandler($logger),
            $logger,
            new SystemMonotonicClock(),
        );
    }

    private static function visibility(): MediaServerGroupVisibility
    {
        return new MediaServerGroupVisibility(StubConnectionRegistry::withTypes('sonarr')->providers());
    }

    /**
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    private static function rule(string $source, string $field, string $value, array $over = []): array
    {
        return $over + ['source' => $source, 'field' => $field, 'operator' => 'eq', 'values' => [$value], 'enabled' => true, 'connector' => 'and'];
    }
}
