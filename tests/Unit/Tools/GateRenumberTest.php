<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Tests\Support\Gate\LandsInARepository;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/**
 * Mirrors: tools/gate/renumber.php GateRenumber
 *
 * Two branches written at the same time each take the next schema step number, and the chain of
 * steps allows no gap and no number twice. The one that lands second has its new steps renumbered
 * to the next free numbers inside its merge, which its landing tests and names, and a session gets
 * the same renumbering with `php tools/gate.php renumber`. A number the gate does not know how to
 * rewrite rejects the branch with the place it found.
 */
final class GateRenumberTest extends TestCase
{
    use LandsInARepository;

    private const string MAIN = 'src/Core/Database/Migration/SchemaMigrator.php';
    private const string RUNTIME = 'src/Core/Database/Migration/RuntimeSchemaMigrator.php';
    private const string STEPS = 'src/Core/Database/Migration/Steps/';
    private const string RUNTIME_STEPS = 'src/Core/Database/Migration/RuntimeSteps/';
    private const string CURRENT_SCHEMA = 'src/Core/Database/Schema/CurrentSchema.php';
    private const string RUNTIME_SCHEMA = 'src/Core/Database/Schema/RuntimeSchema.php';
    private const string ID_FLOOR = 'src/Core/Database/IdSequenceFloor.php';

    /** The output of the last refused landing {@see self::joinRefused()} ran. */
    private string $refused = '';

    public function testALandingRenumbersTheStepWhoseNumberTheTrunkTookAndTestsWhatItLands(): void
    {
        $this->baseOfMain();
        $this->branch('mine', [
            self::MAIN => self::migrator(292, 'V290Old', 'V291Prior', 'V292Mine'),
            self::STEPS . 'V292Mine.php' => self::step('V292Mine', 292),
            'tests/Unit/V292MineTest.php' => self::stepTest('V292Mine', 292),
            'docs/DATABASE.md' => "# Database\n\nV291 adds the prior table.\n\nV292 adds the mine table.\n",
            'CHANGELOG.md' => "# Changelog\n\n- The mine table arrives with schema version 292.\n",
        ]);
        $this->tookAhead();
        $mine = $this->tip('mine');

        $result = $this->land('mine');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringContainsString('its landing renumbers them at its turn', $result['out'], 'Its submission says so before it waits.');
        self::assertStringContainsString("It renumbered the steps whose numbers develop already held:\n  Renumbered: V292Mine to V293Mine", $result['out']);
        self::assertSame("Merge branch mine\n\nRenumbered: V292Mine to V293Mine", trim($this->git('log', '-1', '--format=%B', 'develop')));
        $renumbering = trim($this->git('rev-parse', 'develop^2'));
        self::assertSame($mine, trim($this->git('rev-parse', $renumbering . '^')), 'The renumbering is a commit on the tip the branch submitted.');
        self::assertStringContainsString('V292Mine is now V293Mine.', $this->git('log', '-1', '--format=%B', $renumbering));

        self::assertSame(self::migrator(293, 'V290Old', 'V291Prior', 'V292Ahead', 'V293Mine'), $this->show(self::MAIN));
        self::assertSame(self::step('V293Mine', 293), $this->show(self::STEPS . 'V293Mine.php'));
        self::assertSame(self::step('V292Ahead', 292), $this->show(self::STEPS . 'V292Ahead.php'), 'The trunk\'s own step keeps its number.');
        self::assertSame(self::stepTest('V293Mine', 293), $this->show('tests/Unit/V293MineTest.php'));
        self::assertSame("# Database\n\nV291 adds the prior table.\n\nV293 adds the mine table.\n", $this->show('docs/DATABASE.md'));
        self::assertStringContainsString('The mine table arrives with schema version 293.', $this->show('CHANGELOG.md'));
        self::assertSame('', trim($this->git('ls-tree', '--name-only', 'develop', self::STEPS . 'V292Mine.php', 'tests/Unit/V292MineTest.php')), 'The old names are gone.');
        // The stand-in PHPUnit marks each test file it runs, beside the gate's worktree.
        self::assertFileExists($this->root . '/runs-V293MineTest.php', 'The landing tested the renumbered merge.');
    }

    public function testANumberInAPlaceTheGateDoesNotKnowRejectsTheBranchWithThePlace(): void
    {
        $this->baseOfMain();
        $this->branch('mine', [
            self::MAIN => self::migrator(292, 'V290Old', 'V291Prior', 'V292Mine'),
            self::STEPS . 'V292Mine.php' => self::step('V292Mine', 292),
            'tests/Unit/V292MineTest.php' => self::stepTest('V292Mine', 292) . "// \$rows = 292;\n",
        ]);
        $this->tookAhead();
        $before = $this->head();

        $result = $this->land('mine', '--no-verify');

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString('its schema steps cannot be renumbered', $result['out']);
        self::assertStringContainsString('tests/Unit/V292MineTest.php:13: // $rows = 292;', $result['out']);
        self::assertSame($before, $this->head(), 'develop stays where it was.');
    }

    public function testRenumberMergesTheTrunkIntoTheBranchAndGivesItsStepsTheNextNumbers(): void
    {
        $this->commit([
            self::RUNTIME => self::runtimeMigrator(94, 'R93A', 'R94B'),
            self::RUNTIME_STEPS . 'R93A.php' => self::step('R93A', 93),
            self::RUNTIME_STEPS . 'R94B.php' => self::step('R94B', 94),
        ], 'runtime');
        $this->branch('mine', [
            self::RUNTIME => self::runtimeMigrator(96, 'R93A', 'R94B', 'R95First', 'R96Second'),
            self::RUNTIME_STEPS . 'R95First.php' => self::step('R95First', 95),
            self::RUNTIME_STEPS . 'R96Second.php' => self::step('R96Second', 96),
        ]);
        $this->commit([
            self::RUNTIME => self::runtimeMigrator(96, 'R93A', 'R94B', 'R95Took', 'R96Also'),
            self::RUNTIME_STEPS . 'R95Took.php' => self::step('R95Took', 95),
            self::RUNTIME_STEPS . 'R96Also.php' => self::step('R96Also', 96),
        ], 'took');
        $mine = $this->tip('mine');

        $result = $this->gateIn('mine', 'renumber');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringContainsString("Renumbered: R95First to R97First\n  Renumbered: R96Second to R98Second", $result['out']);
        $worktree = $this->root . '/mine';
        self::assertSame(self::runtimeMigrator(98, 'R93A', 'R94B', 'R95Took', 'R96Also', 'R97First', 'R98Second'), (string) file_get_contents($worktree . '/' . self::RUNTIME));
        self::assertSame(self::step('R98Second', 98), (string) file_get_contents($worktree . '/' . self::RUNTIME_STEPS . 'R98Second.php'));
        self::assertFileDoesNotExist($worktree . '/' . self::RUNTIME_STEPS . 'R95First.php');
        self::assertSame($this->head(), trim($this->gitIn($worktree, 'rev-parse', 'HEAD^2')), 'The branch holds develop now.');
        self::assertSame($mine, trim($this->gitIn($worktree, 'rev-parse', 'HEAD^1^')), 'Its first parent is the renumbering on the old tip.');
        self::assertSame('', trim($this->gitIn($worktree, 'status', '--porcelain')));

        $again = $this->gateIn('mine', 'renumber');

        self::assertSame(0, $again['exit'], $again['out']);
        self::assertStringContainsString('nothing to renumber', $again['out']);
    }

    public function testAnotherConflictRejectsTheLandingAndRenumberLeavesOnlyThatOneToSettle(): void
    {
        $this->baseOfMain();
        $this->commit(['docs/OTHER.md' => "# Other\n\nThe prior table.\n"], 'other');
        $this->branch('mine', [
            self::MAIN => self::migrator(292, 'V290Old', 'V291Prior', 'V292Mine'),
            self::STEPS . 'V292Mine.php' => self::step('V292Mine', 292),
            'docs/OTHER.md' => "# Other\n\nThe prior table.\n\nThe mine table.\n",
        ]);
        $this->tookAhead();
        $this->commit(['docs/OTHER.md' => "# Other\n\nThe prior table.\n\nThe ahead table.\n"], 'ahead too');
        $before = $this->head();

        $landing = $this->land('mine', '--no-verify');

        self::assertSame(1, $landing['exit'], $landing['out']);
        self::assertStringContainsString("in\n  docs/OTHER.md, because the gate joins additions only in CurrentSchema, RuntimeSchema, IdSequenceFloor, and docs/DATABASE.md\nwhich renumbering its steps does not settle. `php tools/gate.php renumber` in the branch's worktree", $landing['out']);
        self::assertSame($before, $this->head());

        $result = $this->gateIn('mine', 'renumber');

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString("These files conflict for you to settle:\n  docs/OTHER.md, because the gate joins additions only in", $result['out']);
        $worktree = $this->root . '/mine';
        self::assertSame("UU docs/OTHER.md\nM  " . self::MAIN, implode("\n", array_values(array_filter(
            explode("\n", $this->gitIn($worktree, 'status', '--porcelain')),
            static fn(string $line): bool => str_contains($line, 'SchemaMigrator') || str_contains($line, 'OTHER'),
        ))), 'The migrator is settled and staged, and only the other file waits.');
        self::assertSame(self::migrator(293, 'V290Old', 'V291Prior', 'V292Ahead', 'V293Mine'), (string) file_get_contents($worktree . '/' . self::MAIN));
        self::assertFileExists($worktree . '/' . self::STEPS . 'V293Mine.php');
        self::assertSame($this->head(), trim($this->gitIn($worktree, 'rev-parse', 'MERGE_HEAD')));
        self::assertStringContainsString('Renumbered: V292Mine to V293Mine', (string) file_get_contents(trim($this->gitIn($worktree, 'rev-parse', '--git-path', 'MERGE_MSG'))));
    }

    /**
     * The shapes of the clash between the posters branch and develop, where each added a table right
     * after the newest one: a loop that ends in the same `$main->exec($sql); }` as the one before it,
     * a method or a constant whose docblock opens with the same `/**` as the next one, a line of the
     * id floor, and a paragraph. Joined as git cuts the conflict, both RuntimeSchema places break.
     */
    public function testALandingJoinsWhatBothSidesAddToTheSchemaFilesTrunkFirst(): void
    {
        $this->baseOfSchema();
        $this->branch('mine', [
            self::MAIN => self::migrator(292, 'V290Old', 'V291Prior', 'V292Mine'),
            self::STEPS . 'V292Mine.php' => self::step('V292Mine', 292),
            ...self::schemaFiles(['MINE_INDEX' => 'V292Mine'], ['mine']),
            'docs/DATABASE.md' => "# Database\n\nV291 adds the prior table.\n\nV292 adds the mine table.\n",
            'CHANGELOG.md' => "# Changelog\n\n- The mine index.\n",
            'tests/Unit/V292MineTest.php' => self::stepTest('V292Mine', 292),
        ]);
        $this->tookAhead();
        $this->commit([
            ...self::schemaFiles(['AHEAD_INDEX' => 'V292Ahead'], ['ahead']),
            'docs/DATABASE.md' => "# Database\n\nV291 adds the prior table.\n\nV292 adds the ahead table.\n",
        ], 'ahead schema');

        $result = $this->land('mine');

        self::assertSame(0, $result['exit'], $result['out']);
        $joined = "Joined: docs/DATABASE.md\nJoined: " . self::ID_FLOOR . "\nJoined: " . self::CURRENT_SCHEMA . "\nJoined: " . self::RUNTIME_SCHEMA;
        self::assertSame("Merge branch mine\n\nRenumbered: V292Mine to V293Mine\n" . $joined, trim($this->git('log', '-1', '--format=%B', 'develop')));
        self::assertStringContainsString(
            "It renumbered the steps whose numbers develop already held, and joined the schema files both sides added to:\n  Renumbered: V292Mine to V293Mine\n  "
            . str_replace("\n", "\n  ", $joined),
            $result['out'],
        );
        foreach (self::schemaFiles(['AHEAD_INDEX' => 'V292Ahead', 'MINE_INDEX' => 'V293Mine'], ['ahead', 'mine']) as $path => $text) {
            self::assertSame($text, $this->show($path), $path . ' holds develop\'s addition and then the branch\'s, whole.');
        }
        self::assertSame("# Database\n\nV291 adds the prior table.\n\nV292 adds the ahead table.\n\nV293 adds the mine table.\n", $this->show('docs/DATABASE.md'));
        self::assertFileExists($this->root . '/runs-V293MineTest.php', 'The landing tested the joined merge.');
    }

    public function testRenumberJoinsTheSchemaFilesSoNothingIsLeftToSettle(): void
    {
        $this->baseOfSchema();
        $this->branch('mine', [
            self::MAIN => self::migrator(292, 'V290Old', 'V291Prior', 'V292Mine'),
            self::STEPS . 'V292Mine.php' => self::step('V292Mine', 292),
            ...self::schemaFiles(['MINE_INDEX' => 'V292Mine'], ['mine']),
        ]);
        $this->tookAhead();
        $this->commit(self::schemaFiles(['AHEAD_INDEX' => 'V292Ahead'], ['ahead']), 'ahead schema');

        $result = $this->gateIn('mine', 'renumber');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringContainsString("Renumbered: V292Mine to V293Mine\n  Joined: " . self::ID_FLOOR . "\n  Joined: " . self::CURRENT_SCHEMA . "\n  Joined: " . self::RUNTIME_SCHEMA . "\n", $result['out']);
        $worktree = $this->root . '/mine';
        foreach (self::schemaFiles(['AHEAD_INDEX' => 'V292Ahead', 'MINE_INDEX' => 'V293Mine'], ['ahead', 'mine']) as $path => $text) {
            self::assertSame($text, (string) file_get_contents($worktree . '/' . $path), $path);
        }
        self::assertSame('', trim($this->gitIn($worktree, 'status', '--porcelain')), 'The merge is committed, with nothing to settle.');
        self::assertStringContainsString('Joined: ' . self::RUNTIME_SCHEMA, $this->gitIn($worktree, 'log', '-1', '--format=%B'));
    }

    public function testAJoinRefusesALineOfTheMergeBaseThatOneSideChanges(): void
    {
        $this->joinRefused(
            self::idFloor(['cache_prior' => "['title_id', 'other_id']"]),
            self::idFloor(['cache_prior' => "['title_id']", 'cache_mine' => "['title_id']"]),
            self::ID_FLOOR . ', because at line 9 of the merge base one side changes or deletes a line the other adds beside',
        );
    }

    public function testAJoinRefusesALineOfTheMergeBaseThatOneSideDeletes(): void
    {
        $this->joinRefused(
            self::idFloor([]),
            self::idFloor(['cache_prior' => "['title_id']", 'cache_mine' => "['title_id']"]),
            self::ID_FLOOR . ', because at line 9 of the merge base one side changes or deletes a line the other adds beside',
        );
    }

    public function testAJoinRefusesAnAdditionBothSidesMakeTheSame(): void
    {
        $shared = ['cache_statistics' => "['library_id']", 'cache_shared' => "['library_id']"];

        $this->joinRefused(
            self::idFloor(['cache_prior' => "['title_id']", 'cache_ahead' => "['title_id']"], $shared),
            self::idFloor(['cache_prior' => "['title_id']", 'cache_mine' => "['title_id']"], $shared),
            self::ID_FLOOR . ', because both sides add the same lines after line 12 of the merge base',
        );
    }

    public function testAJoinThatIsNotValidPhpIsRefusedBeforeAnyTestRuns(): void
    {
        $this->joinRefused(
            self::currentSchema(['NEWEST_INDEX' => 'V292Ahead']),
            self::currentSchema(['NEWEST_INDEX' => 'V292Mine']),
            self::CURRENT_SCHEMA . ', because the joined file is not valid PHP: ',
            self::CURRENT_SCHEMA,
        );
        self::assertStringContainsString('Cannot redefine class constant', $this->refused);
        self::assertFileDoesNotExist($this->root . '/runs-V293MineTest.php', 'No test ran on the bad join.');
    }

    public function testAConflictInAFileTheGateDoesNotJoinIsRefusedWithTheReason(): void
    {
        $this->baseOfSchema();
        $this->commit(['src/Core/Database/Schema/OtherSchema.php' => self::idFloor(['cache_prior' => "['title_id']"])], 'other');
        $this->branch('mine', [
            self::MAIN => self::migrator(292, 'V290Old', 'V291Prior', 'V292Mine'),
            self::STEPS . 'V292Mine.php' => self::step('V292Mine', 292),
            'src/Core/Database/Schema/OtherSchema.php' => self::idFloor(['cache_prior' => "['title_id']", 'cache_mine' => "['title_id']"]),
        ]);
        $this->tookAhead();
        $this->commit(['src/Core/Database/Schema/OtherSchema.php' => self::idFloor(['cache_prior' => "['title_id']", 'cache_ahead' => "['title_id']"])], 'ahead other');
        $before = $this->head();

        $result = $this->land('mine', '--no-verify');

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString(
            "in\n  src/Core/Database/Schema/OtherSchema.php, because the gate joins additions only in CurrentSchema, RuntimeSchema, IdSequenceFloor, and docs/DATABASE.md\nwhich renumbering",
            $result['out'],
        );
        self::assertSame($before, $this->head());
    }

    public function testACheckNamesTheRenumberCommandWhenTheTrunkHoldsTheBranchsNumber(): void
    {
        $this->baseOfMain();
        $this->branch('mine', [
            self::MAIN => self::migrator(292, 'V290Old', 'V291Prior', 'V292Mine'),
            self::STEPS . 'V292Mine.php' => self::step('V292Mine', 292),
        ]);
        $this->tookAhead();

        $result = $this->gateIn('mine', 'check');

        self::assertStringContainsString('gate: develop already holds V292, which the branch takes too.', $result['out']);
        self::assertStringContainsString('`php tools/gate.php renumber` merges develop and gives the branch those numbers now.', $result['out']);
    }

    /** The trunk at V291, which both branches start from. */
    private function baseOfMain(): void
    {
        $this->commit([
            self::MAIN => self::migrator(291, 'V290Old', 'V291Prior'),
            self::STEPS . 'V290Old.php' => self::step('V290Old', 290),
            self::STEPS . 'V291Prior.php' => self::step('V291Prior', 291),
            'docs/DATABASE.md' => "# Database\n\nV291 adds the prior table.\n",
        ], 'schema');
    }

    /** The trunk at V291 with the schema files the gate joins. */
    private function baseOfSchema(): void
    {
        $this->baseOfMain();
        $this->commit(self::schemaFiles([], []), 'schema files');
    }

    /**
     * Lands a branch whose addition to a schema file meets the trunk's in a way the gate does not
     * join, and asserts the refusal names the file and why, with the trunk where it was.
     */
    private function joinRefused(string $ahead, string $mine, string $says, string $path = self::ID_FLOOR): void
    {
        $this->baseOfSchema();
        $this->branch('mine', [
            self::MAIN => self::migrator(292, 'V290Old', 'V291Prior', 'V292Mine'),
            self::STEPS . 'V292Mine.php' => self::step('V292Mine', 292),
            'tests/Unit/V292MineTest.php' => self::stepTest('V292Mine', 292),
            $path => $mine,
        ]);
        $this->tookAhead();
        $this->commit([$path => $ahead], 'ahead schema');
        $before = $this->head();

        $result = $this->land('mine', '--no-verify');

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString("in\n  " . $says, $result['out']);
        self::assertSame($before, $this->head(), 'develop stays where it was.');
        $this->refused = $result['out'];
    }

    /**
     * CurrentSchema, RuntimeSchema, and IdSequenceFloor with an index for each constant, named with
     * its step, and a table for each name, each where the posters branch and develop added theirs.
     *
     * @param array<string,string> $indexes constant name to step class
     * @param list<string> $tables
     * @return array<string,string>
     */
    private static function schemaFiles(array $indexes, array $tables): array
    {
        $floor = ['cache_prior' => "['title_id']"];
        foreach ($tables as $table) {
            $floor['cache_' . $table] = "['title_id']";
        }

        return [
            self::CURRENT_SCHEMA => self::currentSchema($indexes),
            self::RUNTIME_SCHEMA => self::runtimeSchema($tables),
            self::ID_FLOOR => self::idFloor($floor),
        ];
    }

    /** @param array<string,string> $indexes constant name to step class */
    private static function currentSchema(array $indexes): string
    {
        $constants = '';
        $creates = '';
        foreach ($indexes as $constant => $step) {
            $name = strtolower($constant);
            $constants .= "    /**\n     * The {$name} index. See {$step}.\n     */\n    public const string {$constant} = 'CREATE INDEX idx_{$name} ON {$name}(id)';\n\n";
            $creates .= "        // The {$name} index. See {$step}.\n        \$this->db->exec(self::{$constant});\n";
        }

        return "<?php\n\nnamespace App\\Core\\Database\\Schema;\n\nfinal class CurrentSchema\n{\n"
            . "    /**\n     * The prior index.\n     */\n    public const string PRIOR_INDEX = 'CREATE INDEX idx_prior ON prior(id)';\n\n"
            . $constants
            . "    /**\n     * The key a title's credit is unique on.\n     */\n    public const string CREDIT_KEY = 'credit';\n\n"
            . "    public function __construct(private \\PDO \$db)\n    {\n    }\n\n"
            . "    public function create(): void\n    {\n        // The prior index.\n        \$this->db->exec(self::PRIOR_INDEX);\n"
            . $creates
            . "    }\n}\n";
    }

    /** @param list<string> $tables */
    private static function runtimeSchema(array $tables): string
    {
        $loops = '';
        $methods = '';
        foreach ($tables as $table) {
            $loops .= "        foreach (self::{$table}Statements() as \$sql) {\n            /* sql-identifier: {$table}Statements() returns only literal DDL */\n            \$main->exec(\$sql);\n        }\n\n";
            $methods .= "    /**\n     * The {$table} table, which the {$table} view reads.\n     *\n     * @return list<string>\n     */\n"
                . "    public static function {$table}Statements(): array\n    {\n        return ['CREATE TABLE {$table} (id INTEGER)'];\n    }\n\n";
        }

        return "<?php\n\nnamespace App\\Core\\Database\\Schema;\n\nfinal class RuntimeSchema\n{\n"
            . "    public static function apply(\\PDO \$main): void\n    {\n"
            . "        foreach (self::priorStatements() as \$sql) {\n            \$main->exec(\$sql);\n        }\n\n"
            . $loops
            . "        // After every table it watches, because a trigger needs its table.\n        foreach (self::watchStatements() as \$sql) {\n            \$main->exec(\$sql);\n        }\n    }\n\n"
            . "    /** @return list<string> */\n    public static function priorStatements(): array\n    {\n        return ['CREATE TABLE prior (id INTEGER)'];\n    }\n\n"
            . $methods
            . "    /**\n     * The triggers that count each table's changes.\n     *\n     * @return list<string>\n     */\n"
            . "    public static function watchStatements(): array\n    {\n        return [];\n    }\n}\n";
    }

    /**
     * IdSequenceFloor with these lines in its titles group and its libraries group, the line of the
     * prior table at line 9 and the line of the statistics at line 12 when each group holds one.
     *
     * @param array<string,string> $titles
     * @param array<string,string> $libraries
     */
    private static function idFloor(array $titles, array $libraries = ['cache_statistics' => "['library_id']"]): string
    {
        return "<?php\n\nnamespace App\\Core\\Database;\n\nfinal class IdSequenceFloor\n{\n    private const array COLUMNS = [\n"
            . "        'titles' => [\n" . self::floorLines($titles) . "        ],\n"
            . "        'libraries' => [\n" . self::floorLines($libraries) . "        ],\n    ];\n}\n";
    }

    /** @param array<string,string> $lines table to columns */
    private static function floorLines(array $lines): string
    {
        $text = '';
        foreach ($lines as $table => $columns) {
            $text .= "            '{$table}' => {$columns},\n";
        }

        return $text;
    }

    /** Another branch takes V292 on the trunk while this one waits. */
    private function tookAhead(): void
    {
        $this->commit([
            self::MAIN => self::migrator(292, 'V290Old', 'V291Prior', 'V292Ahead'),
            self::STEPS . 'V292Ahead.php' => self::step('V292Ahead', 292),
            'docs/AHEAD.md' => "# Ahead\n\nV292 adds the ahead table.\n",
        ], 'ahead');
    }

    private static function migrator(int $version, string ...$steps): string
    {
        $list = implode('', array_map(static fn(string $step): string => "            new Steps\\{$step}(),\n", $steps));

        return "<?php\n\nnamespace App\\Core\\Database\\Migration;\n\nfinal class SchemaMigrator\n{\n    public const int SCHEMA_VERSION = {$version};\n\n"
            . "    public static function migrationSteps(): array\n    {\n        return [\n{$list}        ];\n    }\n}\n";
    }

    private static function runtimeMigrator(int $version, string ...$steps): string
    {
        $uses = implode('', array_map(static fn(string $step): string => "use App\\Core\\Database\\Migration\\RuntimeSteps\\{$step};\n", $steps));
        $list = implode('', array_map(static fn(string $step): string => "            new {$step}(),\n", $steps));

        return "<?php\n\nnamespace App\\Core\\Database\\Migration;\n\n{$uses}\nfinal class RuntimeSchemaMigrator\n{\n    public const int SCHEMA_VERSION = {$version};\n\n"
            . "    public static function migrationSteps(): array\n    {\n        return [\n{$list}        ];\n    }\n}\n";
    }

    private static function step(string $class, int $number): string
    {
        $from = $number - 1;
        $letter = strtolower($class[0]);

        return "<?php\n\n/**\n * {$letter}{$from} to {$letter}{$number}: adds a table.\n */\nfinal class {$class}\n{\n    public function targetVersion(): int\n    {\n        return {$number};\n    }\n}\n";
    }

    private static function stepTest(string $class, int $number): string
    {
        $from = $number - 1;

        return "<?php\n\n/**\n * Mirrors: src/Core/Database/Migration/Steps/{$class}.php\n *\n * V{$number} gives a database of V{$from} the table.\n */\nfinal class {$class}Test\n{\n"
            . "    // self::assertSame({$number}, (new {$class}())->targetVersion());\n    // \$this->db->exec('PRAGMA user_version = {$from}');\n}\n";
    }

    private function show(string $path): string
    {
        return $this->git('show', 'develop:' . $path);
    }

    private function tip(string $branch): string
    {
        return trim($this->git('rev-parse', $branch));
    }
}
