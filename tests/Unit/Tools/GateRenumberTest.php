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
        $this->branch('mine', [
            self::MAIN => self::migrator(292, 'V290Old', 'V291Prior', 'V292Mine'),
            self::STEPS . 'V292Mine.php' => self::step('V292Mine', 292),
            'docs/DATABASE.md' => "# Database\n\nV291 adds the prior table.\n\nV292 adds the mine table.\n",
        ]);
        $this->tookAhead();
        $this->commit(['docs/DATABASE.md' => "# Database\n\nV291 adds the prior table.\n\nV292 adds the ahead table.\n"], 'ahead too');
        $before = $this->head();

        $landing = $this->land('mine', '--no-verify');

        self::assertSame(1, $landing['exit'], $landing['out']);
        self::assertStringContainsString("in\n  docs/DATABASE.md\nwhich renumbering its steps does not settle. `php tools/gate.php renumber` in the branch's worktree", $landing['out']);
        self::assertSame($before, $this->head());

        $result = $this->gateIn('mine', 'renumber');

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString("These files conflict for you to settle:\n  docs/DATABASE.md\n", $result['out']);
        $worktree = $this->root . '/mine';
        self::assertSame("UU docs/DATABASE.md\nM  " . self::MAIN, implode("\n", array_values(array_filter(
            explode("\n", $this->gitIn($worktree, 'status', '--porcelain')),
            static fn(string $line): bool => str_contains($line, 'SchemaMigrator') || str_contains($line, 'DATABASE'),
        ))), 'The migrator is settled and staged, and only the other file waits.');
        self::assertSame(self::migrator(293, 'V290Old', 'V291Prior', 'V292Ahead', 'V293Mine'), (string) file_get_contents($worktree . '/' . self::MAIN));
        self::assertFileExists($worktree . '/' . self::STEPS . 'V293Mine.php');
        self::assertSame($this->head(), trim($this->gitIn($worktree, 'rev-parse', 'MERGE_HEAD')));
        self::assertStringContainsString('Renumbered: V292Mine to V293Mine', (string) file_get_contents(trim($this->gitIn($worktree, 'rev-parse', '--git-path', 'MERGE_MSG'))));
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
