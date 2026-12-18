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
 * Rules on any track and rules tied by Same, run against the real schema and asserted by the
 * file ids that come back. Any checks every track for each rule by itself. Same ties every
 * Same rule on one source in one AND run to one track, and a lone Same rule acts as Any.
 *
 * | file | audio tracks, in order | subtitle tracks | video tracks |
 * |------|------------------------|-----------------|------------------------|
 * | 1 | en AAC, ja FLAC | en PGS | 1080p HEVC, 360p AVC |
 * | 2 | en FLAC, ja AAC | ja ASS | 2160p HEVC |
 * | 3 | en AAC | none | 1080p AVC |
 * | 4 | ja AAC | en ASS | none |
 * | 5 | fr Opus | none | none |
 * | 6 | none | none | none |
 */
final class TrackSameFilterExecutionTest extends TestCase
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

        $now = '2026-10-24 00:00:00';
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
            "INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, stream_kind_order, language_normalized, format) VALUES
                (1, 1, 0, 'en', 'AAC'), (1, 2, 1, 'ja', 'FLAC'),
                (2, 1, 0, 'en', 'FLAC'), (2, 2, 1, 'ja', 'AAC'),
                (3, 1, 0, 'en', 'AAC'),
                (4, 1, 0, 'ja', 'AAC'),
                (5, 1, 0, 'fr', 'Opus')",
        );
        $this->exec(
            "INSERT INTO mediainfo_text_tracks (media_file_id, stream_order, stream_kind_order, language_normalized, format) VALUES
                (1, 3, 0, 'en', 'PGS'),
                (2, 3, 0, 'ja', 'ASS'),
                (4, 2, 0, 'en', 'ASS')",
        );
        $this->exec(
            "INSERT INTO mediainfo_video_tracks (media_file_id, stream_order, stream_kind_order, width, height, format) VALUES
                (1, 0, 0, 1920, 1080, 'HEVC'), (1, 4, 1, 640, 360, 'AVC'),
                (2, 0, 0, 3840, 2160, 'HEVC'),
                (3, 0, 0, 1920, 1080, 'AVC')",
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** Each rule on any track checks every track by itself, so both languages are found. */
    public function testRulesOnAnyTrackCheckEveryTrackOnTheirOwn(): void
    {
        self::assertSame([1, 2], $this->idsFor([
            self::audio('language_normalized', 'eq', ['en']),
            self::audio('language_normalized', 'eq', ['ja']),
        ]));
    }

    /** Language Same is English AND Format Same is AAC finds an English AAC track. */
    public function testSameRulesMustHoldOnOneTrack(): void
    {
        self::assertSame([1, 3], $this->idsFor([
            self::audio('language_normalized', 'eq', ['en'], 'same'),
            self::audio('format', 'eq', ['AAC'], 'same'),
        ]));

        // On any track the same two rules also find file 2, whose English track is FLAC.
        self::assertSame([1, 2, 3], $this->idsFor([
            self::audio('language_normalized', 'eq', ['en']),
            self::audio('format', 'eq', ['AAC']),
        ]));
    }

    /** Audio and subtitles never tie, so each lone Same rule acts as a rule on any track. */
    public function testSameRulesOnDifferentSourcesStayApart(): void
    {
        self::assertSame([1], $this->idsFor([
            self::audio('language_normalized', 'eq', ['en'], 'same'),
            self::text('language_normalized', 'eq', ['en'], 'same'),
        ]));
        self::assertSame([1], $this->idsFor([
            self::audio('language_normalized', 'eq', ['en']),
            self::text('language_normalized', 'eq', ['en']),
        ]));
    }

    public function testALoneSameRuleActsAsAnyTrack(): void
    {
        self::assertSame([1, 2, 3], $this->idsFor([self::audio('language_normalized', 'eq', ['en'], 'same')]));
        self::assertSame([1, 2, 3], $this->idsFor([self::audio('language_normalized', 'eq', ['en'])]));
    }

    /** A negated Same rule in a group is a test on the group's one track. */
    public function testANegatedSameRuleNarrowsTheSharedTrack(): void
    {
        self::assertSame([2], $this->idsFor([
            self::audio('language_normalized', 'eq', ['en'], 'same'),
            self::audio('format', 'neq', ['AAC'], 'same'),
        ]));
    }

    /**
     * Alternatives on one kind of track look the file's tracks up once, in one EXISTS whose track
     * meets any of them, and find the files that each alternative finds on its own.
     */
    public function testAlternativesOnOneKindOfTrackAreTestedInOneLookUp(): void
    {
        $rules = [
            self::audio('format', 'eq', ['FLAC']) + ['connector' => 'or'],
            self::audio('language_normalized', 'eq', ['fr']) + ['connector' => 'or'],
            self::audio('format', 'contains', ['pus']),
        ];
        self::assertSame([1, 2, 5], $this->idsFor($rules));
        $sql = $this->builder->buildAllIdsQuery($this->stateFor($rules))->sql;
        self::assertSame(1, substr_count($sql, 'FROM mediainfo_audio_tracks'), $sql);
    }

    /**
     * Every mix of alternatives finds the files that its alternatives find one at a time: rules on
     * one or several kinds of track, negated rules, numbered and last tracks, Same groups, and
     * groups of more than one rule, which stay as they are.
     */
    public function testEveryMixOfAlternativesFindsWhatItsAlternativesFindAlone(): void
    {
        $alternatives = [
            [self::audio('format', 'eq', ['FLAC'])],
            [self::audio('language_normalized', 'eq', ['fr'])],
            [self::audio('format', 'neq', ['AAC'])],
            [self::audio('language_normalized', 'eq', ['ja'], 1)],
            [self::audio('format', 'eq', ['AAC'], 'last')],
            [self::audio('language_normalized', 'eq', ['en'], 'same'), self::audio('format', 'eq', ['FLAC'], 'same')],
            [self::audio('language_normalized', 'eq', ['ja']), self::text('language_normalized', 'eq', ['en'])],
            [self::text('format', 'eq', ['ASS'])],
            [self::text('language_normalized', 'eq', ['ja'])],
            [self::video('format', 'eq', ['AVC'])],
            [self::video('height', 'gte', ['2000'])],
        ];
        $alone = array_map(fn(array $group): array => $this->idsFor($group), $alternatives);
        $count = count($alternatives);
        for ($mask = 1; $mask < 1 << $count; $mask += 7) {
            $rules = [];
            $expected = [];
            foreach ($alternatives as $at => $group) {
                if (($mask >> $at & 1) === 1) {
                    $group[array_key_last($group)]['connector'] = 'or';
                    array_push($rules, ...$group);
                    $expected = array_merge($expected, $alone[$at]);
                }
            }
            $expected = array_values(array_unique($expected));
            sort($expected);
            self::assertSame($expected, $this->idsFor($rules), 'Alternatives ' . decbin($mask) . '.');
        }
    }

    /** A negated rule on any track keeps its meaning: no track matches. */
    public function testANegatedRuleOnAnyTrackMeansNoTrackMatches(): void
    {
        self::assertSame([3, 5, 6], $this->idsFor([self::audio('language_normalized', 'neq', ['ja'])]));
    }

    /** A lone negated Same rule compiles exactly as a negated rule on any track. */
    public function testALoneNegatedSameRuleMeansNoTrackMatches(): void
    {
        $any = [self::audio('language_normalized', 'neq', ['ja'])];
        $same = [self::audio('language_normalized', 'neq', ['ja'], 'same')];

        self::assertSame([3, 5, 6], $this->idsFor($same));
        self::assertSame($this->sqlFor($any), $this->sqlFor($same));
    }

    /**
     * Two or more Same rules that are all negated need one track that matches none of them,
     * so a file without audio tracks is not found, unlike with one negated Same rule.
     */
    public function testAGroupOfNegatedSameRulesNeedsOneTrackMatchingNone(): void
    {
        self::assertSame([1, 5], $this->idsFor([
            self::audio('language_normalized', 'neq', ['en'], 'same'),
            self::audio('format', 'neq', ['AAC'], 'same'),
        ]));
    }

    /** An OR connector ends the group, so each AND run ties its own Same rules. */
    public function testAnOrConnectorStartsANewSameGroup(): void
    {
        self::assertSame([1, 2, 3, 4], $this->idsFor([
            self::audio('language_normalized', 'eq', ['en'], 'same'),
            ['connector' => 'or'] + self::audio('format', 'eq', ['AAC'], 'same'),
            self::audio('language_normalized', 'eq', ['ja'], 'same'),
            self::audio('format', 'eq', ['AAC'], 'same'),
        ]));

        // A group that crossed the OR would have tied English to AAC and found 1 and 3.
        self::assertSame([1, 2, 3, 4], $this->idsFor([
            ['connector' => 'or'] + self::audio('language_normalized', 'eq', ['en'], 'same'),
            self::audio('format', 'eq', ['AAC'], 'same'),
        ]));
    }

    /** Positive rules on one position still share that track, and Same leaves them alone. */
    public function testPositionsKeepTheirMeaning(): void
    {
        self::assertSame([1, 3], $this->idsFor([
            self::audio('language_normalized', 'eq', ['en'], 1),
            self::audio('format', 'eq', ['AAC'], 1),
        ]));
        self::assertSame([1, 2, 4], $this->idsFor([self::audio('language_normalized', 'eq', ['ja'], 'last')]));
        self::assertSame([2], $this->idsFor([
            self::audio('language_normalized', 'eq', ['en'], 1),
            self::audio('format', 'neq', ['AAC'], 1),
        ]));
    }

    /** The resolution joins a video Same group, so it must hold on the same track as the format. */
    public function testTheResolutionJoinsAVideoSameGroup(): void
    {
        self::assertSame([3], $this->idsFor([
            self::video('resolution', 'eq', ['1080p'], 'same'),
            self::video('format', 'eq', ['AVC'], 'same'),
        ]));
        self::assertSame([1, 3], $this->idsFor([
            self::video('resolution', 'eq', ['1080p']),
            self::video('format', 'eq', ['AVC']),
        ]));
        self::assertSame([2], $this->idsFor([
            self::video('resolution', 'neq', ['1080p'], 'same'),
            self::video('format', 'eq', ['HEVC'], 'same'),
        ]));
    }

    /**
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private static function audio(string $field, string $operator, array $values, int|string|null $track = null): array
    {
        return self::rule('audio', $field, $operator, $values, $track);
    }

    /**
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private static function text(string $field, string $operator, array $values, int|string|null $track = null): array
    {
        return self::rule('text', $field, $operator, $values, $track);
    }

    /**
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private static function video(string $field, string $operator, array $values, int|string|null $track = null): array
    {
        return self::rule('video', $field, $operator, $values, $track);
    }

    /**
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private static function rule(string $source, string $field, string $operator, array $values, int|string|null $track): array
    {
        $rule = ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => $values];
        if ($track !== null) {
            $rule['track'] = $track;
        }

        return $rule;
    }

    /** @param array<int, array<string, mixed>> $filterRules */
    private function stateFor(array $filterRules): MediaQueryState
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

        return $state;
    }

    /** @param array<int, array<string, mixed>> $filterRules */
    private function sqlFor(array $filterRules): string
    {
        return $this->builder->buildAllIdsQuery($this->stateFor($filterRules))->sql;
    }

    /**
     * @param array<int, array<string, mixed>> $filterRules
     * @return list<int>
     */
    private function idsFor(array $filterRules): array
    {
        $query = $this->builder->buildAllIdsQuery($this->stateFor($filterRules));
        $result = $this->runner->fetchAll($query->sql, $query->bindings, 'same track filter', 'Test');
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
