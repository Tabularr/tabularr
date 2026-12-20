<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Tests\Support\Gate\LandsInARepository;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/** What a landing says when no passing check of the branch read the commit it is given. */
final class GateCheckedTest extends TestCase
{
    use LandsInARepository;

    public function testALandingOfACommitNoCheckReadSaysSoOnceAndLands(): void
    {
        $this->branch('a', ['src/B.php' => "<?php\n"]);

        $result = $this->land('a', '--no-verify');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertSame(1, substr_count($result['out'], 'gate: no check that passed has read ' . $this->tip('a') . " of a, and no check of the branch is on record as passed.\n"), $result['out']);
        self::assertNotSame(1, \GateGit::run($this->root . '/repo', ['merge-base', '--is-ancestor', 'a', 'develop'])['exit'], 'It landed.');
    }

    public function testALandingOfACommitACheckReadSaysNothingOfIt(): void
    {
        $this->branch('a', ['src/B.php' => "<?php\n"]);
        $checked = $this->gateIn('a', 'check');
        self::assertSame(0, $checked['exit'], $checked['out']);

        $result = $this->land('a', '--no-verify');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringNotContainsString('no check that passed', $result['out']);
    }

    /** The check read the edits before they were a commit, and the commit holds exactly those files. */
    public function testACheckOfEditsReadTheCommitThatHoldsThem(): void
    {
        $this->branch('a', ['src/B.php' => "<?php\n"]);
        $this->write('a', 'src/C.php', "<?php // new\n");
        self::assertSame(0, $this->gateIn('a', 'check')['exit']);
        self::assertSame('gate: no check that passed has read ' . $this->tip('a') . ' of a. The last one of the branch that passed read ' . $this->tip('a') . ' with edits that were not committed.', $this->unread('a'));

        $this->commitAll('a');
        $read = $this->tip('a');
        self::assertNull($this->unread('a'));

        $this->write('a', 'src/B.php', "<?php // later\n");
        $this->commitAll('a');
        self::assertSame('gate: no check that passed has read ' . $this->tip('a') . ' of a. The last one of the branch that passed read ' . $read . '.', $this->unread('a'));

        $this->write('a', 'src/B.php', "<?php\n");
        $this->commitAll('a');
        self::assertNull($this->unread('a'), 'This commit holds the files that check read.');
    }

    public function testACheckThatFailedOrWasGivenItsTestsReadNoCommit(): void
    {
        $this->branch('a', ['tests/Unit/TwoTest.php' => "<?php // FAILS\n"]);
        $none = 'gate: no check that passed has read ' . $this->tip('a') . ' of a, and no check of the branch is on record as passed.';

        self::assertSame(1, $this->gateIn('a', 'check')['exit']);
        self::assertSame($none, $this->unread('a'));
        self::assertSame(1, $this->gateIn('a', 'check', '--keep-going')['exit']);
        self::assertSame($none, $this->unread('a'));
        self::assertSame(0, $this->gateIn('a', 'check', 'tests/Unit/OneTest.php')['exit']);
        self::assertSame($none, $this->unread('a'));
    }

    public function testACheckThatWasStoppedEarlyOrWhoseFilesChangedReadNoCommit(): void
    {
        $this->branch('a', ['tests/Unit/TwoTest.php' => "<?php // SLEEPS\n"]);
        $none = 'gate: no check that passed has read ' . $this->tip('a') . ' of a, and no check of the branch is on record as passed.';
        $stopped = $this->startCommand('stopped', $this->command('--repo=' . $this->root . '/a', 'check'));
        $this->waitFor($this->root . '/asleep');
        proc_terminate($stopped);
        touch($this->root . '/wake');
        proc_close($stopped);
        self::assertSame($none, $this->unread('a'));

        unlink($this->root . '/wake');
        unlink($this->root . '/asleep');
        $edited = $this->startCommand('edited', $this->command('--repo=' . $this->root . '/a', 'check'));
        $this->waitFor($this->root . '/asleep');
        $this->write('a', 'src/B.php', "<?php // while it ran\n");
        touch($this->root . '/wake');
        self::assertSame(0, proc_close($edited), (string) file_get_contents($this->root . '/edited.out'));
        self::assertSame($none, $this->unread('a'));
    }

    private function unread(string $branch): ?string
    {
        return \GateChecked::unread(\GateRepository::of($this->root . '/repo'), $branch, trim($this->git('rev-parse', $branch)));
    }

    private function tip(string $branch): string
    {
        return substr(trim($this->git('rev-parse', $branch)), 0, 9);
    }

    private function write(string $branch, string $path, string $text): void
    {
        file_put_contents($this->root . '/' . $branch . '/' . $path, $text);
    }

    private function commitAll(string $branch): void
    {
        $this->gitIn($this->root . '/' . $branch, 'add', '-A');
        $this->gitIn($this->root . '/' . $branch, 'commit', '-q', '-m', 'more');
    }
}
