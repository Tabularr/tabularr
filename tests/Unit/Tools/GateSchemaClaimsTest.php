<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Tests\Support\Gate\LandsInARepository;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/**
 * Mirrors: tools/gate/queue.php GateQueue::schemaClaims()
 *
 * A branch that raises a schema version another branch in the line raises too would conflict at its
 * turn, after the wait, so a check and a landing say so when the branch is submitted. The warning
 * blocks nothing, because the branch ahead may still be rejected.
 */
final class GateSchemaClaimsTest extends TestCase
{
    use LandsInARepository;

    private const string MAIN = 'src/Core/Database/Migration/SchemaMigrator.php';
    private const string RUNTIME = 'src/Core/Database/Migration/RuntimeSchemaMigrator.php';

    public function testABranchThatTakesTheNumberABranchAheadTakesIsWarned(): void
    {
        $this->commit([self::MAIN => self::migrator(289), self::RUNTIME => self::migrator(93)], 'schema');
        $this->branch('ahead', [self::MAIN => self::migrator(290, 'V290Ahead'), 'src/Core/Database/Migration/Steps/V290Ahead.php' => "<?php\n", 'docs/DATABASE.md' => "V290 adds ahead.\n"]);
        $this->branch('mine', [self::MAIN => self::migrator(290, 'V290Mine'), 'src/Core/Database/Migration/Steps/V290Mine.php' => "<?php\n", 'docs/DATABASE.md' => "V290 adds mine.\n"]);
        $this->branch('runtime', [self::RUNTIME => self::migrator(94, 'R94Runtime')]);
        $ahead = [['branch' => 'ahead', 'tip' => $this->tip('ahead')]];

        $lines = \GateQueue::schemaClaims($this->root . '/repo', 'mine', $this->tip('mine'), $this->head(), $ahead);

        self::assertCount(2, $lines, implode("\n", $lines));
        self::assertStringContainsString('V290 is also taken by ahead', $lines[0]);
        self::assertStringContainsString('`php tools/gate.php renumber`', $lines[0], 'The warning names the command that gives the branch its numbers.');
        self::assertStringContainsString('conflict with ahead in docs/DATABASE.md.', $lines[1]);
        self::assertStringNotContainsString(self::MAIN, $lines[1], 'The landing writes the migrator of a clash, so it is no conflict to name.');

        self::assertSame([], \GateQueue::schemaClaims($this->root . '/repo', 'runtime', $this->tip('runtime'), $this->head(), $ahead), 'Another number clashes with nothing.');
        self::assertSame([], \GateQueue::schemaClaims($this->root . '/repo', 'ahead', $this->tip('ahead'), $this->head(), $ahead), 'Its own place is no clash.');
        self::assertSame([], \GateQueue::schemaClaims($this->root . '/repo', 'mine', $this->tip('mine'), $this->head(), []), 'An empty line has nothing ahead.');
    }

    public function testACheckSaysWhichPlaceInTheLineTakesItsNumber(): void
    {
        $this->commit([self::MAIN => self::migrator(289)], 'schema');
        $this->branch('ahead', [self::MAIN => self::migrator(290, 'V290Ahead')]);
        $this->branch('mine', [self::MAIN => self::migrator(290, 'V290Mine')]);
        $ticket = \GateQueue::join($this->state('queue'), ['branch' => 'ahead', 'tip' => $this->tip('ahead')]);

        try {
            $result = $this->gateIn('mine', 'check');
        } finally {
            $ticket->leave();
        }

        self::assertStringContainsString('gate: V290 is also taken by ahead', $result['out']);
    }

    private static function migrator(int $version, string $step = ''): string
    {
        return "<?php\nfinal class Migrator\n{\n    public const int SCHEMA_VERSION = {$version};\n    // {$step}\n}\n";
    }

    private function tip(string $branch): string
    {
        return trim($this->git('rev-parse', $branch));
    }
}
