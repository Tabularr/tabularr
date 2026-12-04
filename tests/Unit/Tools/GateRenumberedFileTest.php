<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/**
 * Mirrors: tools/gate/renumber.php GateRenumberedFile
 *
 * The places a branch writes the number of a step it adds, which a landing rewrites when the trunk
 * already holds the number, and the bare numbers it refuses to guess about. The branch here adds
 * V292Mine on a merge base at 291, and the trunk took 292, so the step becomes V293Mine.
 */
final class GateRenumberedFileTest extends TestCase
{
    private const array RENAMED = ['V292Mine' => 'V293Mine'];
    private const array SHIFTS = ['V' => ['base' => 291, 'trunk' => 292, 'tip' => 292, 'shift' => 1, 'classes' => ['V292Mine']]];
    private const array EXISTING = ['V291Prior' => true, 'V292Ahead' => true];

    public function testTheStepsOwnTestGetsTheNewNumberAndTheNumberBeforeIt(): void
    {
        $file = new \GateRenumberedFile('tests/Unit/Core/Database/Migration/Steps/V292MineTest.php', self::RENAMED, self::SHIFTS, self::EXISTING);

        $text = $file->rewrite(implode("\n", [
            'use App\Core\Database\Migration\Steps\V291Prior;',
            'use App\Core\Database\Migration\Steps\V292Mine;',
            ' * Mirrors: src/Core/Database/Migration/Steps/V292Mine.php',
            ' * V292 gives a database of V291 the mine table, as v291 to v292 says.',
            'final class V292MineTest extends TestCase',
            '    public function testTheStepGivesADatabaseOfV291TheMineTable(): void',
            '        self::assertSame(292, $step->targetVersion());',
            '        self::assertSame([292, true], [$step->targetVersion(), true]);',
            "        \$this->db->exec('PRAGMA user_version = 291');",
            '        $this->asOfVersion291();',
            '        (new V291Prior())->apply($db);',
            '        $width = 94;',
        ]), null);

        self::assertSame(implode("\n", [
            'use App\Core\Database\Migration\Steps\V291Prior;',
            'use App\Core\Database\Migration\Steps\V293Mine;',
            ' * Mirrors: src/Core/Database/Migration/Steps/V293Mine.php',
            ' * V293 gives a database of V292 the mine table, as v292 to v293 says.',
            'final class V293MineTest extends TestCase',
            '    public function testTheStepGivesADatabaseOfV292TheMineTable(): void',
            '        self::assertSame(293, $step->targetVersion());',
            '        self::assertSame([293, true], [$step->targetVersion(), true]);',
            "        \$this->db->exec('PRAGMA user_version = 292');",
            '        $this->asOfVersion292();',
            '        (new V291Prior())->apply($db);',
            '        $width = 94;',
        ]), $text);
        self::assertSame([], $file->unknown);
    }

    public function testTheStepReturnsItsNewNumber(): void
    {
        $file = new \GateRenumberedFile('src/Core/Database/Migration/Steps/V292Mine.php', self::RENAMED, self::SHIFTS, self::EXISTING);

        self::assertSame(
            "/** v291 to v292: adds the mine table. */\nfinal class V293Mine implements MigrationStep\n        return 293;\n",
            $file->rewrite("/** v291 to v292: adds the mine table. */\nfinal class V292Mine implements MigrationStep\n        return 292;\n", [2 => true, 3 => true]),
            'Only the lines the branch added change, so a line it did not write keeps its numbers.',
        );
    }

    public function testProseElsewhereKeepsTheVersionBeforeAndAnyUnrelatedNumber(): void
    {
        $file = new \GateRenumberedFile('docs/DATABASE.md', self::RENAMED, self::SHIFTS, self::EXISTING);

        $text = $file->rewrite("V292 adds the mine table after V291, and V292Ahead stays.\nThe database goes to schema version 292.\nThe dialog is 292 pixels wide.\n", null);

        self::assertSame("V293 adds the mine table after V291, and V292Ahead stays.\nThe database goes to schema version 293.\nThe dialog is 292 pixels wide.\n", $text);
        self::assertSame([], $file->unknown);
    }

    public function testTheRenumberedLinesJoinTheMergeMessagesTrailers(): void
    {
        $lines = \GateRenumber::lines(['V292Mine' => 'V293Mine', 'R94Mine' => 'R95Mine']);

        self::assertSame(
            "Merge branch 'mine' — Internal: it\n\nDocs-reviewed: docs/A.md\nRenumbered: V292Mine to V293Mine\nRenumbered: R94Mine to R95Mine",
            \GateLanding::withTrailers("Merge branch 'mine' — Internal: it\n\nDocs-reviewed: docs/A.md", $lines),
        );
        self::assertSame("Merge branch 'mine'\n\nRenumbered: V292Mine to V293Mine\nRenumbered: R94Mine to R95Mine", \GateLanding::withTrailers("Merge branch 'mine'", $lines));
        self::assertSame("Merge branch 'mine'", \GateLanding::withTrailers("Merge branch 'mine'", []));
    }

    public function testABareNumberInASchemaPlaceIsOneItDoesNotKnow(): void
    {
        $file = new \GateRenumberedFile('tests/Unit/Core/Database/Migration/Steps/V292MineTest.php', self::RENAMED, self::SHIFTS, self::EXISTING);

        $text = $file->rewrite("        \$rows = 292;\n", null);

        self::assertSame("        \$rows = 292;\n", $text);
        self::assertSame(['tests/Unit/Core/Database/Migration/Steps/V292MineTest.php:1: $rows = 292;'], $file->unknown);
    }
}
