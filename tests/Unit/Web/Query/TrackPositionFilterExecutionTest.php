<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\MediaInfo\MediaInfoDerivation;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Filter rules pinned to a track position, run against the real schema and asserted by the
 * file ids that come back.
 *
 * | file | audio tracks, in order | video tracks |
 * |------|-----------------------------------|----------------------|
 * | 1 | ja (default), en | 1080p, then 360p |
 * | 2 | en, ja | 2160p |
 * | 3 | ja | none |
 * | 4 | ja, no language | none |
 * | 5 | ja, en, ko | none |
 * | 6 | none | none |
 */
final class TrackPositionFilterExecutionTest extends TestCase
{
    private SqliteConnection $db;
    private SqliteStatementRunner $runner;
    private MediaTableQueryBuilder $builder;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->runner = new SqliteStatementRunner($this->db, $logger);
        $this->builder = new MediaTableQueryBuilder();

        $now = '2026-08-01 00:00:00';
        $this->exec("INSERT INTO libraries (id, name, created_at, updated_at) VALUES (1, 'Anime', '{$now}', '{$now}')");
        $files = [];
        foreach (range(1, 6) as $id) {
            $files[] = "({$id}, NULL, 1, '/Anime/{$id}.mkv', '{$id}.mkv', 'mkv', 100, 1700000000, '{$now}', NULL)";
        }
        $this->exec(
            'INSERT INTO media_files
                (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
             VALUES ' . implode(', ', $files),
        );
        // MediaInfo has read every file, so a file without a track of a kind has none.
        $this->exec('INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, derivation_version) SELECT id, 1, 1, ' . MediaInfoDerivation::VERSION . ' FROM media_files');
        $this->exec(
            "INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, stream_kind_order, language_normalized, \"default\") VALUES
                (1, 1, 0, 'ja', 1), (1, 2, 1, 'en', 0),
                (2, 1, 0, 'en', 1), (2, 2, 1, 'ja', 0),
                (3, 1, 0, 'ja', 1),
                (4, 1, 0, 'ja', 1), (4, 2, 1, NULL, 0),
                (5, 1, 0, 'ja', 1), (5, 2, 1, 'en', 0), (5, 3, 2, 'ko', 0)",
        );
        $this->exec(
            'INSERT INTO mediainfo_video_tracks (media_file_id, stream_order, stream_kind_order, width, height) VALUES
                (1, 0, 0, 1920, 1080), (1, 3, 1, 640, 360),
                (2, 0, 0, 3840, 2160)',
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * The request this feature exists for. Pinned to tracks 1 and 2 the two languages find
     * the files whose first audio is Japanese and whose second is English. On any track each
     * rule checks every track by itself, so they find every file with both languages.
     */
    public function testRulesOnTwoPositionsMatchDifferentTracksOfOneFile(): void
    {
        self::assertSame([1, 5], $this->idsFor([
            self::rule('language_normalized', 'eq', ['ja'], 1),
            self::rule('language_normalized', 'eq', ['en'], 2),
        ]));

        self::assertSame([1, 2, 5], $this->idsFor([
            self::rule('language_normalized', 'eq', ['ja']),
            self::rule('language_normalized', 'eq', ['en']),
        ]));
    }

    /** Rules on the same position still share one track row, as Same rules do. */
    public function testRulesOnOnePositionMustHoldOnThatOneTrack(): void
    {
        self::assertSame([1, 3, 4, 5], $this->idsFor([
            self::rule('language_normalized', 'eq', ['ja'], 1),
            self::rule('default', 'eq', ['1'], 1),
        ]));

        self::assertSame([], $this->idsFor([
            self::rule('language_normalized', 'eq', ['ja'], 2),
            self::rule('default', 'eq', ['1'], 2),
        ]));
    }

    public function testTheLastPositionIsTheHighestTrackOfEachFile(): void
    {
        self::assertSame([1], $this->idsFor([self::rule('language_normalized', 'eq', ['en'], 'last')]));
        self::assertSame([3], $this->idsFor([
            self::rule('language_normalized', 'eq', ['ja'], 1),
            self::rule('language_normalized', 'eq', ['ja'], 'last'),
        ]));
    }

    /**
     * A negated rule on a position needs that track to exist and to differ. A track with no
     * language differs, and a file without a second track is not returned.
     */
    public function testANegatedRuleOnAPositionNeedsThatTrack(): void
    {
        self::assertSame([2, 4], $this->idsFor([self::rule('language_normalized', 'neq', ['en'], 2)]));

        // On any track the same rule still means no track is English.
        self::assertSame([3, 4, 6], $this->idsFor([self::rule('language_normalized', 'neq', ['en'])]));
    }

    public function testAnEmptyTestOnAPositionAsksAboutThatTrack(): void
    {
        self::assertSame([4], $this->idsFor([self::rule('language_normalized', 'is_null', [], 2)]));
        self::assertSame([1, 2, 5], $this->idsFor([self::rule('language_normalized', 'is_not_null', [], 2)]));
    }

    public function testTheResolutionFieldHonorsAPosition(): void
    {
        self::assertSame([1], $this->idsFor([self::videoRule('eq', ['360p'], null)]));
        self::assertSame([], $this->idsFor([self::videoRule('eq', ['360p'], 1)]));
        self::assertSame([1], $this->idsFor([self::videoRule('eq', ['360p'], 2)]));
        self::assertSame([2], $this->idsFor([self::videoRule('eq', ['4K'], 'last')]));
        self::assertSame([1], $this->idsFor([self::videoRule('neq', ['4K'], 1)]));
        self::assertSame([1], $this->idsFor([self::videoRule('is_not_null', [], 2)]));
    }

    /** A position on a source without tracks is ignored, so the rule filters as before. */
    public function testAPositionOnASourceWithoutTracksIsIgnored(): void
    {
        $rule = ['source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['3.mkv'], 'track' => 2];

        self::assertSame([3], $this->idsFor([$rule]));
    }

    /**
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private static function rule(string $field, string $operator, array $values, int|string|null $track = null): array
    {
        $rule = ['source' => 'audio', 'field' => $field, 'operator' => $operator, 'values' => $values];
        if ($track !== null) {
            $rule['track'] = $track;
        }

        return $rule;
    }

    /**
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private static function videoRule(string $operator, array $values, int|string|null $track): array
    {
        $rule = ['source' => 'video', 'field' => 'resolution', 'operator' => $operator, 'values' => $values];
        if ($track !== null) {
            $rule['track'] = $track;
        }

        return $rule;
    }

    /**
     * @param array<int, array<string, mixed>> $filterRules
     * @return list<int>
     */
    private function idsFor(array $filterRules): array
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = $filterRules;

        $query = $this->builder->buildAllIdsQuery($state);
        $result = $this->runner->fetchAll($query->sql, $query->bindings, 'track position filter', 'Test');
        self::assertTrue(
            $result->isSuccess(),
            'The compiled filter must execute: ' . $result->getMessage() . "\n" . $query->sql,
        );

        $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $result->getValue());
        sort($ids);

        return $ids;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), 'Fixture statement failed: ' . $this->db->lastErrorMsg());
    }
}
