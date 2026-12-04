<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V209TrackCountZeros;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/**
 * V209 stores 0 for a kind of track a file has none of, and turns each saved rule on an empty
 * track count into a comparison with 0. A row no reader could read keeps its empty counts, a
 * second run changes nothing, and a failing statement leaves the rules as they were.
 */
final class V209TrackCountZerosTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = OFF'));
        self::assertTrue($this->db->exec('PRAGMA user_version = 208'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsTwoHundredNine(): void
    {
        self::assertSame(209, (new V209TrackCountZeros())->targetVersion());
    }

    public function testAnAnalyzedFileStoresZeroAndAnUnreadableOneStaysEmpty(): void
    {
        $this->general(1, ['video_count' => 1, 'format' => 'Matroska', 'duration' => 60.5]);
        $this->general(2, ['format' => 'JPEG', 'image_count' => 1]);
        $this->general(3, ['duration' => 12.0, 'audio_count' => 2]);
        $this->general(4, ['misc_json' => '{"_ffprobe":"unreadable"}']);
        $this->general(60_001, ['format' => 'AVI', 'misc_json' => '{"_ffprobe":"unreadable"}']);

        self::assertTrue($this->apply()->isSuccess());
        $once = $this->counts();
        self::assertTrue($this->apply()->isSuccess());

        self::assertSame([
            1      => [1, 0, 0, 0, 0, 0],
            2      => [0, 0, 0, 1, 0, 0],
            3      => [0, 2, 0, 0, 0, 0],
            4      => [null, null, null, null, null, null],
            60_001 => [0, 0, 0, 0, 0, 0],
        ], $once);
        self::assertSame($once, $this->counts());
    }

    public function testSavedFilterRulesCompareWithZero(): void
    {
        $this->preset(50, 'filter', ['rules' => [
            ['id' => 'a', 'source' => 'general', 'field' => 'text_count', 'operator' => 'is_null', 'values' => [], 'connector' => 'or', 'enabled' => false],
            ['id' => 'b', 'source' => 'general', 'field' => 'menu_count', 'operator' => 'is_not_null', 'values' => []],
            ['id' => 'c', 'source' => 'general', 'field' => 'title', 'operator' => 'is_null', 'values' => []],
            ['id' => 'd', 'source' => 'general', 'field' => 'audio_count', 'operator' => 'gt', 'values' => [], 'compare_to' => ['source' => 'general', 'field' => 'text_count']],
            ['id' => 'e', 'source' => 'calc_audio', 'field' => 'default_count', 'operator' => 'is_null', 'values' => []],
        ], 'additional_files' => 'title']);

        self::assertTrue($this->apply()->isSuccess());
        $once = $this->document('ui_presets', 'config_json', 50);
        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(['rules' => [
            ['id' => 'a', 'source' => 'general', 'field' => 'text_count', 'operator' => 'eq', 'values' => ['0'], 'connector' => 'or', 'enabled' => false],
            ['id' => 'b', 'source' => 'general', 'field' => 'menu_count', 'operator' => 'gt', 'values' => ['0']],
            ['id' => 'c', 'source' => 'general', 'field' => 'title', 'operator' => 'is_null', 'values' => []],
            ['id' => 'd', 'source' => 'general', 'field' => 'audio_count', 'operator' => 'gt', 'values' => [], 'compare_to' => ['source' => 'general', 'field' => 'text_count']],
            ['id' => 'e', 'source' => 'calc_audio', 'field' => 'default_count', 'operator' => 'is_null', 'values' => []],
        ], 'additional_files' => 'title'], $once);
        self::assertSame($once, $this->document('ui_presets', 'config_json', 50));
    }

    /** A rule for a difference keeps leaving out the files whose calculated count was 0 and is empty. */
    public function testARuleForADifferenceLeavesOutAnEmptyCalculatedCount(): void
    {
        $not = static fn(string $field, array $values): array => ['source' => 'calc_audio', 'field' => $field, 'operator' => 'neq', 'values' => $values];
        $present = static fn(string $source, string $field, string $connector): array => ['source' => $source, 'field' => $field, 'operator' => 'is_not_null', 'values' => [], 'connector' => $connector, 'enabled' => true];
        $compared = ['source' => 'calc_general', 'field' => 'track_count_total', 'operator' => 'neq', 'values' => [], 'compare_to' => ['source' => 'general', 'field' => 'audio_count'], 'connector' => 'or'];
        $this->preset(50, 'filter', ['rules' => [
            $not('default_count', ['0']),
            $not('forced_count', ['0', '2']) + ['connector' => 'or'],
            $compared,
            $not('format_count', ['1']),
            ['source' => 'calc_title', 'field' => 'entry_count', 'operator' => 'neq', 'values' => ['0']],
        ], 'additional_files' => '']);

        self::assertTrue($this->apply()->isSuccess());
        $once = $this->document('ui_presets', 'config_json', 50);
        self::assertTrue($this->apply()->isSuccess());

        self::assertEquals([
            ['operator' => 'gt'] + $not('default_count', ['0']),
            $not('forced_count', ['0', '2']) + ['connector' => 'and'],
            $present('calc_audio', 'forced_count', 'or'),
            ['connector' => 'and'] + $compared,
            $present('calc_general', 'track_count_total', 'or'),
            $not('format_count', ['1']),
            ['source' => 'calc_title', 'field' => 'entry_count', 'operator' => 'neq', 'values' => ['0']],
        ], $once['rules'] ?? null);
        self::assertSame($once, $this->document('ui_presets', 'config_json', 50));
    }

    public function testAStyleForADifferenceLeavesOutAnEmptyCalculatedCount(): void
    {
        $calc = ['source' => 'calc_volume', 'field' => 'missing_entry_count'];
        $this->preset(50, 'style', ['version' => 2, 'styles' => [['id' => 's', 'columns' => [$calc], 'operator' => 'neq', 'values' => ['0'], 'when' => []]]]);

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(['version' => 2, 'styles' => [['id' => 's', 'columns' => [$calc], 'operator' => 'gt', 'values' => ['0'], 'when' => []]]], $this->document('ui_presets', 'config_json', 50));
    }

    /** A style on a count and on another column becomes one style for each, in its place. */
    public function testSavedStylesCompareWithZeroInTheirConditionAndTheirOnlyWhen(): void
    {
        $count = ['source' => 'general', 'field' => 'text_count'];
        $other = ['source' => 'general', 'field' => 'title'];
        $when = ['source' => 'general', 'field' => 'video_count', 'operator' => 'is_not_null', 'values' => []];
        $this->preset(50, 'style', ['version' => 2, 'styles' => [
            ['id' => 'alone', 'columns' => [$count], 'operator' => 'is_null', 'values' => [], 'when' => []],
            ['id' => 'both', 'columns' => [$other, $count], 'operator' => 'is_not_null', 'values' => [], 'when' => [$when]],
            ['id' => 'other', 'columns' => [$other], 'operator' => 'is_null', 'values' => [], 'when' => []],
        ]]);

        self::assertTrue($this->apply()->isSuccess());
        $once = $this->document('ui_presets', 'config_json', 50);
        self::assertTrue($this->apply()->isSuccess());

        $when = ['source' => 'general', 'field' => 'video_count', 'operator' => 'gt', 'values' => ['0']];
        self::assertSame(['version' => 2, 'styles' => [
            ['id' => 'alone', 'columns' => [$count], 'operator' => 'eq', 'values' => ['0'], 'when' => []],
            ['id' => 'both', 'columns' => [$other], 'operator' => 'is_not_null', 'values' => [], 'when' => [$when]],
            ['id' => 'both_counts', 'columns' => [$count], 'operator' => 'gt', 'values' => ['0'], 'when' => [$when]],
            ['id' => 'other', 'columns' => [$other], 'operator' => 'is_null', 'values' => [], 'when' => []],
        ]], $once);
        self::assertSame($once, $this->document('ui_presets', 'config_json', 50));
    }

    /** @return array<string, array{string}> */
    public static function narrowingModes(): array
    {
        return ['any file' => ['any_file'], 'every file' => ['every_file']];
    }

    /** A tag rule that needs a file to match takes the narrower rule, as a filter does. */
    #[DataProvider('narrowingModes')]
    public function testATagRuleComparesWithZero(string $mode): void
    {
        $this->tagRule(7, $mode, [self::empty('text_count')]);

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(
            ['assignment_mode' => 'maintain', 'file_match_mode' => $mode, 'conditions' => [['operator' => 'eq', 'values' => ['0']] + self::empty('text_count')]],
            self::sorted($this->document('tag_definitions', 'config_json', 7), $mode),
        );
    }

    /**
     * A rule for titles no file of which matches keeps asking about the files that were never
     * analyzed, because leaving them out would tag the titles that hold one.
     */
    public function testATagRuleForNoFileKeepsWhatItsEmptyRuleFound(): void
    {
        $movie = ['id' => 'm', 'source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['movie'], 'connector' => 'and'];
        $this->tagRule(7, 'no_file', [$movie, ['connector' => 'or'] + self::empty('text_count'), $movie]);

        self::assertTrue($this->apply()->isSuccess());

        $conditions = $this->document('tag_definitions', 'config_json', 7)['conditions'] ?? null;
        self::assertEquals([
            $movie,
            ['connector' => 'or', 'operator' => 'eq', 'values' => ['0']] + self::empty('text_count'),
            ['id' => 'm_unread'] + $movie,
            ['id' => 'text_count_unread', 'connector' => 'or'] + self::empty('text_count'),
            $movie,
        ], $conditions);
    }

    public function testAnExportKeepsItsViewWithItsTemporaryFilterConverted(): void
    {
        $view = http_build_query(['view' => 'flat', 'temp_filters' => json_encode([self::empty('audio_count')], JSON_THROW_ON_ERROR), 'sort' => 'file.file_size']);
        foreach ([[1, '09d9afa7'], [2, 'other']] as [$id, $task]) {
            self::assertTrue($this->db->exec("INSERT INTO jobs (id, task_key, status, options_json) VALUES ({$id}, '{$task}', 'completed', '" . json_encode(['view' => $view, 'run_time_limit_seconds' => 0], JSON_THROW_ON_ERROR) . "')"));
        }

        self::assertTrue($this->apply()->isSuccess());

        parse_str(Cast::toString($this->document('jobs', 'options_json', 1)['view'] ?? ''), $converted);
        self::assertSame(['view', 'temp_filters', 'sort'], array_keys($converted));
        self::assertEquals([['operator' => 'eq', 'values' => ['0']] + self::empty('audio_count')], Json::decodeArrayOrEmpty(Cast::toString($converted['temp_filters'])));
        self::assertSame($view, $this->document('jobs', 'options_json', 2)['view'] ?? null);
    }

    /** A snapshot of a file's earlier MediaInfo reads the counts its row now stores. */
    public function testASnapshotOfAnAnalyzedFileHoldsItsCounts(): void
    {
        $this->snapshot(1, ['general' => ['format' => 'Matroska', 'video_count' => 1]]);
        $this->snapshot(2, ['general' => ['file_size' => 12]]);

        self::assertTrue($this->apply()->isSuccess());

        self::assertEquals(['general' => ['format' => 'Matroska', 'video_count' => 1, 'audio_count' => 0, 'text_count' => 0, 'menu_count' => 0]], $this->document('media_file_snapshots', 'snapshot_json', 1, 'media_file_id'));
        self::assertEquals(['general' => ['file_size' => 12]], $this->document('media_file_snapshots', 'snapshot_json', 2, 'media_file_id'));
    }

    public function testAFailureLeavesTheRulesAsTheyWere(): void
    {
        $config = ['rules' => [self::empty('text_count')], 'additional_files' => ''];
        $this->preset(50, 'filter', $config);
        self::assertTrue($this->db->exec("CREATE TRIGGER refuse BEFORE UPDATE ON ui_presets BEGIN SELECT RAISE(ABORT, 'refused'); END"));

        $result = @$this->apply();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('refused', $result->getMessage());
        self::assertSame($config, $this->document('ui_presets', 'config_json', 50));
    }

    /** @return array<string, mixed> */
    private static function empty(string $field): array
    {
        return ['id' => $field, 'source' => 'general', 'field' => $field, 'operator' => 'is_null', 'values' => [], 'connector' => 'and'];
    }

    /**
     * A tag rule's document with its condition keys in the order the test writes them.
     *
     * @param array<array-key, mixed> $document
     * @return array<array-key, mixed>
     */
    private static function sorted(array $document, string $mode): array
    {
        $condition = Cast::toStringKeyedArray(Cast::toList($document['conditions'] ?? null)[0] ?? null);

        return ['assignment_mode' => $document['assignment_mode'] ?? null, 'file_match_mode' => $mode, 'conditions' => [['operator' => $condition['operator'] ?? null, 'values' => $condition['values'] ?? null] + self::empty('text_count')]];
    }

    /** @param array<string, float|int|string> $values */
    private function general(int $id, array $values): void
    {
        $values += ['id' => $id, 'media_file_id' => $id, 'source_mtime' => 0, 'source_size' => 1, 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01'];
        $sql = implode(', ', array_map(static fn(float|int|string $value): string => is_string($value) ? "'{$value}'" : (string) $value, $values));
        self::assertTrue($this->db->exec('INSERT INTO mediainfo_general_tracks (' . implode(', ', array_keys($values)) . ") VALUES ({$sql})"));
    }

    /** @return array<int, list<int|null>> */
    private function counts(): array
    {
        $result = $this->db->query('SELECT id, video_count, audio_count, text_count, image_count, menu_count, other_count FROM mediainfo_general_tracks ORDER BY id');
        self::assertNotFalse($result);
        $counts = [];
        while ($row = $result->fetchArray(SQLITE3_NUM)) {
            $counts[Cast::toInt($row[0])] = array_map(static fn(mixed $count): ?int => Cast::toIntOrNull($count), array_slice(array_values($row), 1));
        }

        return $counts;
    }

    /** @param array<array-key, mixed> $config */
    private function preset(int $id, string $kind, array $config): void
    {
        self::assertTrue($this->db->exec("INSERT INTO ui_presets (id, kind, name, config_json) VALUES ({$id}, '{$kind}', 'Preset {$id}', '" . json_encode($config, JSON_THROW_ON_ERROR) . "')"));
    }

    /** @param list<array<string, mixed>> $conditions */
    private function tagRule(int $id, string $mode, array $conditions): void
    {
        $config = json_encode(['assignment_mode' => 'maintain', 'file_match_mode' => $mode, 'conditions' => $conditions], JSON_THROW_ON_ERROR);
        self::assertTrue($this->db->exec("INSERT INTO tag_definitions (id, kind, name, name_normalized, config_json, created_at, updated_at) VALUES ({$id}, 'rule', 'R', 'r', '{$config}', '2026-01-01', '2026-01-01')"));
    }

    /** @param array<string, mixed> $snapshot */
    private function snapshot(int $id, array $snapshot): void
    {
        self::assertTrue($this->db->exec("INSERT INTO media_file_snapshots (media_file_id, captured_at, snapshot_json) VALUES ({$id}, '2026-01-01', '" . json_encode($snapshot, JSON_THROW_ON_ERROR) . "')"));
    }

    /** @return array<array-key, mixed> */
    private function document(string $table, string $column, int $id, string $key = 'id'): array
    {
        return Json::decodeArrayOrEmpty(Cast::toString($this->db->querySingle("SELECT {$column} FROM {$table} WHERE {$key} = {$id}")));
    }

    /** @return Result<null> */
    private function apply(): Result
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        return (new V209TrackCountZeros())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }
}
