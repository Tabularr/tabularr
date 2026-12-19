<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\RowCast;
use App\MediaInfo\MediaInfoDerivation;
use App\MediaTable\Fields\FieldComparisonRuleValidator;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Exercises field predicates against real SQLite values and missing rows.
 * Boundary fixtures distinguish inclusive percentage tests from strict difference.
 */
final class FieldComparisonTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_size INTEGER, filename TEXT, deleted_at TEXT)');
        $this->db->exec('CREATE TABLE mediainfo_general_tracks (media_file_id INTEGER, file_size INTEGER, title TEXT, audio_count INTEGER, encoded_date TEXT)');
        $this->db->exec('CREATE TABLE mediainfo_music_tags (media_file_id INTEGER, album TEXT, musicbrainz_release_group_id TEXT)');
        $this->db->exec('CREATE TABLE media_file_releases (media_file_id INTEGER, quality_name TEXT, resolution INTEGER)');
        $this->db->exec('CREATE TABLE mediamanager_files (media_file_id INTEGER, quality_name TEXT, quality_resolution INTEGER, remote_added_at TEXT)');
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title TEXT, kind TEXT, musicbrainz_release_group_id TEXT)');
        $this->db->exec('CREATE TABLE media_title_tags (media_title_id INTEGER, tag_id INTEGER)');
        $this->db->exec('CREATE TABLE mediaserver_titles (
            id INTEGER PRIMARY KEY, media_title_id INTEGER, service TEXT, connection_id INTEGER,
            remote_library_id TEXT, library_type TEXT, title TEXT, matched_another_work INTEGER NOT NULL DEFAULT 0
        )');
        $this->db->exec("INSERT INTO media_files (id, file_size, filename) VALUES
            (1, 50, 'Café'), (2, 150, 'café'), (3, 0, ''), (4, 50, 'Test'), (5, 50, 'Test'), (6, NULL, 'Test')");
        $this->db->exec("INSERT INTO mediainfo_general_tracks VALUES
            (1, 100, 'Café', 1, '2020-01-01 00:00:00 UTC'), (2, 100, 'Café', 1, '2020-01-01 00:00:00.500 UTC'),
            (3, 100, '', 0, NULL), (4, 0, 'Test', 2, '2019-06-01 12:00:00'), (5, NULL, 'Test', 0, NULL),
            (6, 100, 'Test', 0, NULL)");
        // Every file's derived values are current, so no music field waits for MediaInfoDerivation.
        $this->db->exec('ALTER TABLE mediainfo_general_tracks ADD COLUMN derivation_version INTEGER NOT NULL DEFAULT ' . MediaInfoDerivation::VERSION);
        $this->db->exec("INSERT INTO mediainfo_music_tags VALUES
            (1, 'Café', 'rg-1'), (2, 'Other', 'rg-2'), (3, NULL, 'rg-3')");
        $this->db->exec("INSERT INTO media_file_releases VALUES
            (1, 'WEBDL-1080p', 1080), (2, 'HDTV-720p', 720), (4, NULL, 2160)");
        $this->db->exec("INSERT INTO mediamanager_files VALUES
            (1, 'WEBDL-1080p', 1080, '2020-01-02 00:00:00'), (2, 'WEBDL-720p', 720, '2019-12-31 00:00:00'),
            (4, 'Bluray-2160p', 1080, NULL)");
        $this->db->exec("INSERT INTO media_titles VALUES
            (1, 'Café', 'series', 'rg-1'), (2, 'café', 'series', 'rg-1'), (3, '', 'series', 'rg-3'),
            (4, 'Test', 'series', NULL), (5, 'Test', 'series', NULL), (6, 'Test', 'series', NULL)");
        $this->db->exec('INSERT INTO media_title_tags VALUES (1, 10), (1, 11), (2, 10)');
        $this->db->exec("INSERT INTO mediaserver_titles (id, media_title_id, service, connection_id, remote_library_id, library_type, title) VALUES
            (1, 1, 'plex', 2, '1', 'show', 'Wrong'),
            (2, 1, 'plex', 1, '1', 'show', 'Café'),
            (3, 2, 'plex', 1, '1', 'show', 'Wrong')");
        $this->db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, enabled INTEGER NOT NULL DEFAULT 1, deleted_at TEXT)');
        $this->db->exec('INSERT INTO connections (id) VALUES (1), (2)');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * @param array<string, mixed> $rule
     * @return list<int>
     */
    private function matchingIds(array $rule): array
    {
        $conditions = (new FilterConditionBuilder())->buildFilterConditions([$rule], new SqlPlaceholderAllocator());
        self::assertCount(1, $conditions);

        return $this->idsOf($conditions[0]);
    }

    /** @return list<int> */
    private function idsOf(SqlFragment $fragment): array
    {
        $statement = $this->db->prepare('SELECT mf.id FROM media_files mf'
            . ' LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id'
            . ' LEFT JOIN media_titles mt ON mt.id = mf.id'
            . ' LEFT JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id'
            . ' LEFT JOIN media_file_releases mfr ON mfr.media_file_id = mf.id'
            . ' LEFT JOIN mediamanager_files mmf ON mmf.media_file_id = mf.id'
            . ' WHERE ' . $fragment->sql . ' ORDER BY mf.id');
        self::assertNotFalse($statement);
        foreach ($fragment->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result);
        $ids = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $ids[] = RowCast::int($row['id']);
        }
        return $ids;
    }

    /** @return array<string, mixed> */
    private static function sizeRule(string $operator, ?string $percent = null): array
    {
        $rule = [
            'source' => 'file', 'field' => 'file_size', 'operator' => $operator,
            'values' => [], 'compare_to' => ['source' => 'general', 'field' => 'file_size'],
        ];
        if ($percent !== null) {
            $rule['percent'] = $percent;
        }
        return $rule;
    }

    public function testPercentageBoundariesAndMissingValues(): void
    {
        self::assertSame([1, 3], $this->matchingIds(self::sizeRule('percent_below_gte', '50')));
        self::assertSame([2], $this->matchingIds(self::sizeRule('percent_above_gte', '50')));
        self::assertSame([3], $this->matchingIds(self::sizeRule('percent_difference_gt', '50')));
        self::assertSame([3], $this->matchingIds(self::sizeRule('percent_below_gte', '100')));
    }

    /**
     * A percent comparison tests that the left value is not negative, and with an index on that
     * column, as File Size has for its sort, SQLite read that test as a range to seek, so a count
     * of the filter Below Title Average Size walked every file in size order and looked each one
     * up, 7 s on a large library where reading the files in their own order took under 1 s. The
     * test still matches the same files, kept off the index.
     */
    public function testAPercentComparisonDoesNotSeekTheLeftColumnsIndex(): void
    {
        $this->db->exec('CREATE INDEX idx_media_files_sort_size ON media_files(file_size, id DESC) WHERE deleted_at IS NULL');
        $this->db->exec('CREATE INDEX idx_mediainfo_general_tracks_media_file_id ON mediainfo_general_tracks(media_file_id)');
        $this->db->exec('ANALYZE');
        $this->db->exec('DELETE FROM sqlite_stat1');
        $this->db->exec("INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES ('media_files', NULL, '691925'), ('media_files', 'idx_media_files_sort_size', '691415 1 1'), ('mediainfo_general_tracks', 'idx_mediainfo_general_tracks_media_file_id', '669729 1')");
        $this->db->exec('ANALYZE sqlite_master');
        foreach (['percent_below_gte', 'percent_above_gte', 'percent_difference_gt'] as $operator) {
            $conditions = (new FilterConditionBuilder())->buildFilterConditions([self::sizeRule($operator, '50')], new SqlPlaceholderAllocator());
            $statement = $this->db->prepare('EXPLAIN QUERY PLAN SELECT COUNT(*) FROM media_files mf'
                . ' LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id WHERE mf.deleted_at IS NULL AND ' . $conditions[0]->sql);
            self::assertNotFalse($statement);
            foreach ($conditions[0]->bindings as $name => [$value, $type]) {
                $statement->bindValue($name, $value, $type);
            }
            $result = $statement->execute();
            self::assertNotFalse($result);
            $plan = [];
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $plan[] = RowCast::string($row['detail']);
            }
            self::assertSame([], array_values(array_filter($plan, static fn(string $line): bool => str_contains($line, 'idx_media_files_sort_size'))), $operator . ': ' . implode(' | ', $plan));
        }
        self::assertSame([1, 3], $this->matchingIds(self::sizeRule('percent_below_gte', '50')));
    }

    public function testOrdinaryComparisonAllowsZeroAndOnlyNotEqualKeepsMissing(): void
    {
        self::assertSame([1, 3], $this->matchingIds(self::sizeRule('lt')));
        self::assertSame([1, 2, 3, 4, 5, 6], $this->matchingIds(self::sizeRule('neq')));
    }

    public function testTextEqualityIsCaseSensitiveAndAcceptsEmptyAndUnicode(): void
    {
        $rule = [
            'source' => 'general', 'field' => 'title', 'operator' => 'eq', 'values' => [],
            'compare_to' => ['source' => 'title', 'field' => 'title'],
        ];
        self::assertSame([1, 3, 4, 5, 6], $this->matchingIds($rule));
    }

    public function testMalformedOrIncompatibleRulesMatchNothing(): void
    {
        $rule = self::sizeRule('eq');
        $rule['compare_to'] = null;
        self::assertSame([], $this->matchingIds($rule));
        self::assertNotNull(FieldComparisonRuleValidator::error($rule));

        $rule = self::sizeRule('eq');
        $rule['values'] = ['100'];
        self::assertSame([], $this->matchingIds($rule));

        $rule = self::sizeRule('percent_below_gte', '101');
        self::assertSame([], $this->matchingIds($rule));
    }

    public function testComparisonOperandObjectOrderDoesNotAffectValidation(): void
    {
        $rule = self::sizeRule('lt');
        $rule['compare_to'] = ['field' => 'file_size', 'source' => 'general'];

        self::assertNull(FieldComparisonRuleValidator::error($rule));
        self::assertSame([1, 3], $this->matchingIds($rule));
    }

    public function testDerivedTagCountUsesItsEstablishedScalarExpression(): void
    {
        $rule = [
            'source' => 'title', 'field' => 'tag_count', 'operator' => 'gt', 'values' => [],
            'compare_to' => ['source' => 'general', 'field' => 'audio_count'],
        ];

        self::assertNull(FieldComparisonRuleValidator::error($rule));
        self::assertSame([1], $this->matchingIds($rule));
    }

    public function testMediaServerOperandUsesTheDeterministicWinningTitleRow(): void
    {
        $rule = [
            'source' => 'plex_title', 'field' => 'title', 'operator' => 'eq', 'values' => [],
            'compare_to' => ['source' => 'title', 'field' => 'title'],
        ];

        self::assertSame([1], $this->matchingIds($rule));

        // With the lower connection off, the row of the next connection in use wins, and its title differs.
        $this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 1');

        self::assertSame([], $this->matchingIds($rule));
    }

    /**
     * @param array<string, string> $right
     * @return array<string, mixed>
     */
    private static function fieldRule(string $source, string $field, string $operator, array $right): array
    {
        return ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => [], 'compare_to' => $right];
    }

    public function testDifferentlyNamedColumnsWithOneMeaningShareADomain(): void
    {
        foreach ([
            [['file', 'file_extension'], ['general', 'file_extension']],
            [['title', 'certification'], ['plex_title', 'content_rating']],
            [['mediamanager_title', 'certification'], ['emby_title', 'content_rating']],
            [['mediamanager_title', 'artist_title'], ['jellyfin_title', 'artist_title']],
            [['music', 'album_performer'], ['title', 'artist']],
            [['music', 'album'], ['title', 'title']],
            [['music', 'original_year'], ['title', 'release_year']],
            [['music', 'track_position_total'], ['calc_volume', 'file_count']],
            [['music', 'musicbrainz_release_group_id'], ['mediamanager_title', 'musicbrainz_release_group_id']],
            [['music', 'musicbrainz_album_artist_id'], ['title', 'musicbrainz_artist_id']],
            [['release', 'quality_name'], ['mediamanager_file', 'quality_name']],
            [['release', 'resolution'], ['mediamanager_file', 'quality_resolution']],
            [['release', 'release_group'], ['mediamanager_file', 'release_group']],
            [['release', 'edition'], ['mediamanager_file', 'edition']],
            [['plex_title', 'originally_available_at'], ['title', 'release_date']],
            [['mediamanager_file', 'remote_added_at'], ['file', 'file_mtime']],
            [['calc_general', 'track_count_total'], ['general', 'audio_count']],
            [['calc_audio', 'max_channels'], ['calc_audio', 'min_channels']],
            [['calc_title', 'completion_percent'], ['calc_volume', 'completion_percent']],
        ] as [[$leftSource, $leftField], [$rightSource, $rightField]]) {
            $rule = self::fieldRule($leftSource, $leftField, 'eq', ['source' => $rightSource, 'field' => $rightField]);
            self::assertNull(FieldComparisonRuleValidator::error($rule), "{$leftSource}.{$leftField} = {$rightSource}.{$rightField}");
        }
    }

    public function testColumnsWithDifferentMeaningsStayApart(): void
    {
        foreach ([
            [['music', 'musicbrainz_artist_id'], ['music', 'musicbrainz_release_group_id']],
            [['release', 'resolution'], ['general', 'audio_count']],
            [['plex_title', 'rating_audience'], ['title', 'rating_rt_audience']],
            [['mediamanager_title', 'title_sort'], ['plex_title', 'title_sort']],
            [['calc_title', 'completion_percent'], ['calc_title', 'file_size_deviation_pct']],
            [['general', 'format'], ['general', 'format_profile']],
        ] as [[$leftSource, $leftField], [$rightSource, $rightField]]) {
            $rule = self::fieldRule($leftSource, $leftField, 'eq', ['source' => $rightSource, 'field' => $rightField]);
            self::assertNotNull(FieldComparisonRuleValidator::error($rule), "{$leftSource}.{$leftField} = {$rightSource}.{$rightField}");
        }
    }

    /**
     * `is_not_null` on a compared service's field is asked inside the comparison, so the page
     * reads the title's row rather than every title the service holds. Another group keeps its
     * own rule, and so does a date.
     */
    public function testIsNotEmptyOnAComparedServiceFieldJoinsTheComparison(): void
    {
        $compare = ['operator' => 'neq'] + self::fieldRule('title', 'title', 'neq', ['source' => 'plex_title', 'field' => 'title']);
        $present = ['source' => 'plex_title', 'field' => 'title', 'operator' => 'is_not_null', 'values' => []];
        $builder = new FilterConditionBuilder();

        self::assertSame([2, 3, 4, 5, 6], $this->matchingIds($compare));
        $folded = $builder->buildFilterConditions([$compare, $present], new SqlPlaceholderAllocator());
        self::assertCount(1, $folded);
        self::assertStringNotContainsString('mf.media_item_id IN', $folded[0]->sql);
        self::assertSame([], $builder->collectFilterSetSources([$compare, $present]));
        self::assertSame([2], $this->idsOf($folded[0]));
        self::assertSame([2], $this->idsOf($builder->buildFilterConditions([$present, $compare], new SqlPlaceholderAllocator())[0]));

        $apart = $builder->buildFilterConditions([['connector' => 'or'] + $compare, $present], new SqlPlaceholderAllocator());
        self::assertStringContainsString('mf.media_item_id IN', $apart[0]->sql);
        $date = self::fieldRule('plex_title', 'originally_available_at', 'neq', ['source' => 'jellyfin_title', 'field' => 'originally_available_at']);
        self::assertCount(2, $builder->buildFilterConditions([$date, ['field' => 'originally_available_at'] + $present], new SqlPlaceholderAllocator()));
    }

    public function testFileGrainSatellitesCompareThroughTheirJoinedRows(): void
    {
        self::assertSame([2, 3, 4, 5, 6], $this->matchingIds(self::fieldRule(
            'release',
            'quality_name',
            'neq',
            ['source' => 'mediamanager_file', 'field' => 'quality_name'],
        )));
        self::assertSame([4], $this->matchingIds(self::fieldRule(
            'release',
            'resolution',
            'gt',
            ['source' => 'mediamanager_file', 'field' => 'quality_resolution'],
        )));
        self::assertSame([2, 4, 5, 6], $this->matchingIds(self::fieldRule(
            'music',
            'musicbrainz_release_group_id',
            'neq',
            ['source' => 'title', 'field' => 'musicbrainz_release_group_id'],
        )));
        self::assertSame([1], $this->matchingIds(self::fieldRule(
            'music',
            'album',
            'eq',
            ['source' => 'general', 'field' => 'title'],
        )));
    }

    public function testMediaInfoDatesWithAUtcSuffixConvertToEpochs(): void
    {
        self::assertSame([1], $this->matchingIds(self::fieldRule(
            'general',
            'encoded_date',
            'lt',
            ['source' => 'mediamanager_file', 'field' => 'remote_added_at'],
        )));
        self::assertSame([2], $this->matchingIds(self::fieldRule(
            'general',
            'encoded_date',
            'gt',
            ['source' => 'mediamanager_file', 'field' => 'remote_added_at'],
        )));
    }

    public function testBuilderOffersFieldModeOnlyWhenAnotherVisibleFieldSharesTheDomain(): void
    {
        $domains = [];
        foreach (MediaTableMetadata::filterBuilderCatalog() as $group) {
            $fields = is_array($group['fields']) ? $group['fields'] : [];
            foreach ($fields as $field) {
                if (!is_array($field)) {
                    continue;
                }
                $comparison = is_array($field['comparison'] ?? null) ? $field['comparison'] : [];
                $key = RowCast::string($group['group']) . '.' . RowCast::string($field['field']);
                $domains[$key] = isset($comparison['domain']) ? RowCast::string($comparison['domain']) : null;
            }
        }

        self::assertSame('extension', $domains['file.file_extension']);
        self::assertSame('certification', $domains['plex_title.content_rating']);
        self::assertSame('artist-name', $domains['title.artist']);
        self::assertNull($domains['file.file_path']);
        self::assertNull($domains['general.format_profile']);
        self::assertNull($domains['mediamanager_title.title_sort']);
    }

    public function testJsonCollectionsAndDerivedPeopleAreNotComparisonOperands(): void
    {
        foreach ([
            ['general', 'extra'],
            ['general', 'misc'],
            ['plex_title', 'labels'],
            ['plex_title', 'collections'],
            ['title', 'actors'],
            ['title', 'person'],
        ] as [$source, $field]) {
            self::assertNull(\App\MediaTable\Fields\FieldComparisonCatalog::field($source, $field), $source . '.' . $field);
        }
    }

    public function testRightOnlyCalculatedOperandAddsItsRollupDependency(): void
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'desc';
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->mode = 'paged';
        $state->filterRules = [[
            'source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => [],
            'compare_to' => ['source' => 'calc_volume', 'field' => 'avg_file_size'],
        ]];
        $query = (new MediaTableQueryBuilder())->buildCountQuery($state);
        self::assertStringContainsString('avg_file_size', $query->sql);
        self::assertStringContainsString('cvf', $query->sql);
    }

    public function testPagedQueryEvaluatesARightOnlyRollupInsideItsIdSubquery(): void
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'desc';
        $state->page = 1;
        $state->perPage = 100;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->mode = 'paged';
        $state->filterRules = [[
            'source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => [],
            'compare_to' => ['source' => 'calc_volume', 'field' => 'avg_file_size'],
        ]];

        $query = (new MediaTableQueryBuilder())->buildDataQuery($state, ['file.filename']);
        self::assertSame(1, substr_count($query->sql, ') cvf ON'));
        self::assertSame(1, substr_count($query->sql, 'cvf.avg_file_size IS NOT NULL'));
    }
}
