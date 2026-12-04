<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V145SameTrackRules;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V145 gives `track: "same"` to every rule that shared one track up to v144: two or more
 * enabled positive rules on any track of one video, audio or text source in one AND run.
 *
 * It runs on a v144 database built from the real schema. A rule set that relied on nothing
 * keeps its bytes, applying the step twice changes nothing, and a failing statement leaves
 * the database as it was.
 */
final class V145SameTrackRulesTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($library, new SchemaDdlOperations($library, $logger)))->create();
        self::assertTrue($this->db->exec('PRAGMA user_version = 144'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsOneHundredFortyFive(): void
    {
        self::assertSame(145, (new V145SameTrackRules())->targetVersion());
    }

    /** "PGS Subs" on the reference library: subtitle format and stream order shared the first track. */
    public function testRulesThatSharedOneTrackBecomeSame(): void
    {
        $this->preset(1, 'PGS Subs', [
            self::rule('text', 'format', 'eq', ['PGS']),
            self::rule('text', 'stream_kind_order', 'eq', ['0']),
        ]);

        $this->apply();
        $this->apply();

        self::assertSame([
            self::rule('text', 'format', 'eq', ['PGS']) + ['track' => 'same'],
            self::rule('text', 'stream_kind_order', 'eq', ['0']) + ['track' => 'same'],
        ], $this->rules(1));
    }

    /**
     * Only the rules that pooled change: a rule on a position, a negated rule, a disabled
     * rule, the video resolution and a lone rule on another source keep their shape.
     */
    public function testOnlyThePooledRulesOfARunChange(): void
    {
        $this->preset(1, 'Mixed', [
            self::rule('audio', 'language_normalized', 'eq', ['EN']),
            self::rule('audio', 'format', 'eq', ['AAC']),
            ['track' => 2] + self::rule('audio', 'channels', 'eq', ['6']),
            self::rule('audio', 'title', 'not_contains', ['Commentary']),
            ['enabled' => false] + self::rule('audio', 'default', 'eq', ['1']),
            self::rule('video', 'resolution', 'eq', ['1080p']),
            self::rule('video', 'format', 'eq', ['HEVC']),
            self::rule('text', 'language_normalized', 'eq', ['EN']),
        ]);

        $this->apply();

        self::assertSame([
            self::rule('audio', 'language_normalized', 'eq', ['EN']) + ['track' => 'same'],
            self::rule('audio', 'format', 'eq', ['AAC']) + ['track' => 'same'],
            ['track' => 2] + self::rule('audio', 'channels', 'eq', ['6']),
            self::rule('audio', 'title', 'not_contains', ['Commentary']),
            ['enabled' => false] + self::rule('audio', 'default', 'eq', ['1']),
            self::rule('video', 'resolution', 'eq', ['1080p']),
            self::rule('video', 'format', 'eq', ['HEVC']),
            self::rule('text', 'language_normalized', 'eq', ['EN']),
        ], $this->rules(1));
    }

    /** An OR connector ends the run, so rules on either side of it never pooled. */
    public function testAnOrConnectorEndsTheRun(): void
    {
        $this->preset(1, 'Either', [
            ['connector' => 'or'] + self::rule('audio', 'language_normalized', 'eq', ['EN']),
            self::rule('audio', 'language_normalized', 'eq', ['JA']),
        ]);
        $this->preset(2, 'Pair or one', [
            self::rule('audio', 'language_normalized', 'eq', ['EN']),
            ['connector' => 'or'] + self::rule('audio', 'format', 'eq', ['AAC']),
            self::rule('audio', 'format', 'eq', ['DTS']),
        ]);

        $this->apply();

        self::assertSame([
            ['connector' => 'or'] + self::rule('audio', 'language_normalized', 'eq', ['EN']),
            self::rule('audio', 'language_normalized', 'eq', ['JA']),
        ], $this->rules(1));
        self::assertSame([
            self::rule('audio', 'language_normalized', 'eq', ['EN']) + ['track' => 'same'],
            ['connector' => 'or'] + self::rule('audio', 'format', 'eq', ['AAC']) + ['track' => 'same'],
            self::rule('audio', 'format', 'eq', ['DTS']),
        ], $this->rules(2));
    }

    /** A rule set that needs no change keeps its stored bytes. */
    public function testARuleSetThatNeedsNoChangeKeepsItsBytes(): void
    {
        $this->preset(1, 'HDR', [self::rule('video', 'hdr_format', 'is_not_null', [])]);
        $before = $this->config(1);

        $this->apply();

        self::assertSame($before, $this->config(1));
    }

    /** An out-of-range position read as any track up to v144, so it pooled and becomes Same. */
    public function testATrackValueThatNamedNoPositionPooled(): void
    {
        $this->preset(1, 'Odd', [
            ['track' => 0] + self::rule('audio', 'language_normalized', 'eq', ['EN']),
            ['track' => 'first'] + self::rule('audio', 'format', 'eq', ['AAC']),
        ]);

        $this->apply();

        self::assertSame([
            ['track' => 'same'] + self::rule('audio', 'language_normalized', 'eq', ['EN']),
            ['track' => 'same'] + self::rule('audio', 'format', 'eq', ['AAC']),
        ], $this->rules(1));
    }

    /** Title tag rule conditions are rewritten too; policies and other preset kinds are not. */
    public function testTitleTagRuleConditionsBecomeSame(): void
    {
        $conditions = [
            self::rule('audio', 'language_normalized', 'eq', ['EN']),
            self::rule('audio', 'format', 'eq', ['AAC']),
        ];
        $this->exec(
            "INSERT INTO tag_definitions (id, kind, name, name_normalized, config_json, created_at, updated_at) VALUES
                (1, 'rule', 'English AAC', 'english aac', '" . Json::encodeValue(['conditions' => $conditions, 'mode' => 'maintain']) . "', '2026-10-24', '2026-10-24'),
                (2, 'policy', 'Guard', 'guard', '" . Json::encodeValue(['conditions' => $conditions]) . "', '2026-10-24', '2026-10-24')",
        );
        $this->exec("INSERT INTO ui_presets (id, kind, name, config_json) VALUES (5, 'style', 'Codecs', '" . Json::encodeValue(['version' => 1, 'styles' => $conditions]) . "')");
        $policy = $this->db->querySingle('SELECT config_json FROM tag_definitions WHERE id = 2');
        $style = $this->config(5);

        $this->apply();

        $rule = Json::decodeArrayOrEmpty(Cast::toString($this->db->querySingle('SELECT config_json FROM tag_definitions WHERE id = 1')));
        self::assertSame([
            $conditions[0] + ['track' => 'same'],
            $conditions[1] + ['track' => 'same'],
        ], $rule['conditions']);
        self::assertSame('maintain', $rule['mode']);
        self::assertSame($policy, $this->db->querySingle('SELECT config_json FROM tag_definitions WHERE id = 2'));
        self::assertSame($style, $this->config(5));
    }

    /** The rewrite the bundle import reuses leaves a rule set that relied on nothing as given. */
    public function testTiePooledRulesReturnsUnpooledRulesAsGiven(): void
    {
        $rules = [
            self::rule('audio', 'language_normalized', 'eq', ['EN']),
            'not a rule',
            self::rule('audio', 'format', 'eq', ['AAC']) + ['track' => 'same'],
        ];

        self::assertSame($rules, V145SameTrackRules::tiePooledRules($rules));
    }

    /** Failed statements leave every row as it was. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->preset(1, 'One', [self::rule('text', 'format', 'eq', ['PGS']), self::rule('text', 'stream_kind_order', 'eq', ['0'])]);
        $this->preset(2, 'Two', [self::rule('audio', 'format', 'eq', ['AAC']), self::rule('audio', 'channels', 'eq', ['2'])]);
        if ($operation === 'trigger') {
            $this->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run145();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'update' => ['prepare', 'UPDATE ui_presets'];
        yield 'trigger' => ['trigger', 'CREATE TRIGGER reject_second BEFORE UPDATE ON ui_presets WHEN OLD.id = 2 BEGIN SELECT RAISE(ABORT, \'migration_failure_probe\'); END'];
    }

    /**
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private static function rule(string $source, string $field, string $operator, array $values): array
    {
        return ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => $values];
    }

    /** @param list<array<string, mixed>> $rules */
    private function preset(int $id, string $name, array $rules): void
    {
        $config = Json::encodeValue(['rules' => $rules, 'additional_files' => '']);
        self::assertNotNull($config);
        $statement = $this->db->prepare("INSERT INTO ui_presets (id, kind, name, config_json) VALUES (:id, 'filter', :name, :config)");
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':name', $name, SQLITE3_TEXT);
        $statement->bindValue(':config', $config, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        $statement->close();
    }

    private function config(int $id): string
    {
        return Cast::toString($this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = ' . $id));
    }

    /** @return mixed */
    private function rules(int $id): mixed
    {
        return Json::decodeArrayOrEmpty($this->config($id))['rules'] ?? null;
    }

    private function apply(): void
    {
        $result = $this->run145();

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run145(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V145SameTrackRules())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
