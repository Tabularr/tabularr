<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Tests\Support\Gate\LandsInARepository;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/** The check of a session, which is small and takes turns with other checks. */
final class GateSessionTest extends TestCase
{
    use LandsInARepository;

    /** A check's output goes to a folder of its tree under the system temp, never into the tree. */
    public function testACheckWritesItsOutputUnderTheSystemTemp(): void
    {
        $folder = \GateSession::workFolder('S:/Worktrees/feature', 'S:/Windows/Temp/');

        self::assertStringStartsWith('S:/Windows/Temp/tabularr-gate-check/feature-', $folder);
        self::assertSame($folder, \GateSession::workFolder('s:/worktrees/FEATURE/', 'S:/Windows/Temp'));
        self::assertNotSame($folder, \GateSession::workFolder('D:/other/feature', 'S:/Windows/Temp'));
    }

    public function testAFailureOfTheWorktreesOwnIsNamed(): void
    {
        file_put_contents($this->root . '/repo/tests/Unit/TwoTest.php', "<?php // FAILS\n");

        $result = $this->gate('check', 'tests/Unit/TwoTest.php');

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString('Tests\Unit\TwoTest::testIt', $result['out']);
        self::assertSame([], \GateQueue::live($this->state('checks')));
        self::assertSame(0.01, \GateFile::read($this->state('quiet-times.json'))['tests/Unit/TwoTest.php']);
    }

    public function testACheckRunsTheGuardsTheChangedTestsAndThoseThatNameWhatChanged(): void
    {
        $this->commit([
            'tests/Unit/GuardTest.php' => "<?php glob('*');\n",
            'tests/Unit/OneTest.php' => "<?php use App\\Deep\\Thing;\n",
            'tests/Unit/TwoTest.php' => "<?php use App\\Other\\Thing;\n",
            'tests/Unit/FourTest.php' => "<?php use App\\Deep\\ThingElse;\n",
            'tests/Unit/FiveTest.php' => "<?php 'page.css';\n",
        ], 'tests');
        $this->git('checkout', '-q', '-b', 'mine');
        $this->commit(['src/Deep/Thing.php' => "<?php\n", 'web/page.css' => '', 'tests/Unit/ThreeTest.php' => "<?php\n"], 'change');
        $ran = fn(): array => array_map(static fn(string $path): string => substr(basename($path, 'Test.php'), 5), glob($this->root . '/runs-*') ?: []);

        $result = $this->gate('check');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertSame(['Five', 'Guard', 'One', 'Three'], $ran());
        self::assertStringContainsString('4 test files: 1 changed, 1 guards, 2 that name what changed', $result['out']);
        self::assertStringContainsString('. 4 processes, ', $result['out']);

        array_map(unlink(...), glob($this->root . '/runs-*') ?: []);
        \GateFile::write($this->state('limits.json'), ['named' => 1]);
        $result = $this->gate('check');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertSame(['Guard', 'Three'], $ran());
        self::assertStringContainsString('and not the 2 that name what changed, because that is more than 1, and a landing runs them', $result['out']);
    }

    /**
     * A test that reads a whole folder names the folder, not each file in it, so a check runs it
     * with the guards when a file in that folder changes and the test walks folders, itself or
     * through a helper of tests/Support. FormsWithSecretsPostTest reads every view of
     * src/Web/Views through SecretFormScanner, and a check that did not choose it for a changed
     * view passed a form the landing refused. A test that names the folder and walks nothing, and
     * one that names a folder at the top of the tree, are not chosen this way.
     */
    /**
     * A test that lists every table of a database checks a rule against the whole schema, such as
     * the names of tables or the confirm of a new database, so a change to the schema runs it with
     * the guards even when more tests than the limit name what changed.
     */
    public function testATestThatListsEveryTableRunsWithTheGuardsWhenTheSchemaChanges(): void
    {
        $lists = "<?php \$db->query(\"SELECT name FROM runtime.sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'\");";
        $oneTable = "<?php \$db->querySingle(\"SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'jobs'\");";
        $schema = ['src/Core/Database/Migration/Steps/V300Something.php'];

        self::assertTrue(\GateSession::listsEveryTable($schema, $lists));
        self::assertTrue(\GateSession::listsEveryTable(['src/Core/Database/Schema/CurrentSchema.php'], $lists));
        self::assertFalse(\GateSession::listsEveryTable($schema, $oneTable), 'A query of one table checks no rule over the schema.');
        self::assertFalse(\GateSession::listsEveryTable(['src/Web/Query/FolderGroupQueryBuilder.php'], $lists), 'No schema changed.');

        $this->commit([
            'tests/Unit/NamingTest.php' => $lists,
            'tests/Unit/OneTableTest.php' => $oneTable,
        ], 'tests');
        $this->git('checkout', '-q', '-b', 'mine');
        $this->commit(['src/Core/Database/Migration/Steps/V300Something.php' => "<?php\n"], 'a step');

        $result = $this->gate('check');

        self::assertSame(0, $result['exit'], $result['out']);
        $ran = array_map(static fn(string $path): string => substr(basename($path, 'Test.php'), 5), glob($this->root . '/runs-*') ?: []);
        self::assertContains('Naming', $ran, $result['out']);
        self::assertNotContains('OneTable', $ran, $result['out']);
    }

    public function testATestThatReadsTheFolderOfAChangedFileRunsWithTheGuards(): void
    {
        $this->commit([
            'tests/Support/Web/Scanner.php' => '<?php new \\RecursiveDirectoryIterator($dir);',
            'tests/Support/Web/Reader.php' => '<?php \\Tests\\Support\\Web\\Scanner::scan("views");',
            'tests/Support/Quiet.php' => '<?php final class Quiet {}',
            'tests/Unit/FormsTest.php' => "<?php use Tests\\Support\\Web\\Scanner; const VIEWS = __DIR__ . '/../../src/Web/Views';",
            'tests/Unit/ThroughTwoTest.php' => "<?php use Tests\\Support\\Web\\Reader as Views; Views::read(__DIR__ . '/../../src/Web/Views/partials/');",
            'tests/Unit/OwnWalkTest.php' => "<?php glob(dirname(__DIR__, 2) . '/src/Web/Views' . '/*.php');",
            'tests/Unit/RendersTest.php' => "<?php use Tests\\Support\\Quiet; const VIEWS = __DIR__ . '/../../src/Web/Views';",
            'tests/Unit/OtherFolderTest.php' => "<?php use Tests\\Support\\Web\\Scanner; const VIEWS = __DIR__ . '/../../src/Web/ViewsOld';",
            'tests/Unit/TopTest.php' => "<?php use Tests\\Support\\Web\\Scanner; const ROOT = __DIR__ . '/../../src';",
        ], 'tests');
        $this->git('checkout', '-q', '-b', 'mine');
        $this->commit(['src/Web/Views/partials/dialog.php' => "<?php\n"], 'a view');
        $tests = new \GateTests($this->root . '/repo', $this->root . '/work', dirname($this->state('history.jsonl')));
        $folders = \GateSession::folders(['src/Web/Views/partials/dialog.php']);
        $reads = fn(string $test): bool => \GateSession::readsAChangedFolder($folders, (string) file_get_contents($this->root . '/repo/tests/Unit/' . $test . '.php'))
            && $tests->walksFolders('tests/Unit/' . $test . '.php', (string) file_get_contents($this->root . '/repo/tests/Unit/' . $test . '.php'));

        self::assertSame(
            ['FormsTest' => true, 'ThroughTwoTest' => true, 'OwnWalkTest' => true, 'RendersTest' => false, 'OtherFolderTest' => false, 'TopTest' => false],
            array_combine(
                ['FormsTest', 'ThroughTwoTest', 'OwnWalkTest', 'RendersTest', 'OtherFolderTest', 'TopTest'],
                array_map($reads, ['FormsTest', 'ThroughTwoTest', 'OwnWalkTest', 'RendersTest', 'OtherFolderTest', 'TopTest']),
            ),
        );

        $result = $this->gate('check');

        self::assertSame(0, $result['exit'], $result['out']);
        $ran = array_map(static fn(string $path): string => substr(basename($path, 'Test.php'), 5), glob($this->root . '/runs-*') ?: []);
        self::assertContains('Forms', $ran, $result['out']);
        self::assertContains('ThroughTwo', $ran, $result['out']);
        self::assertNotContains('Renders', $ran, $result['out']);
        self::assertNotContains('OtherFolder', $ran, $result['out']);
    }

    public function testACheckAsksTheToolsAboutTheChangedFiles(): void
    {
        $this->git('checkout', '-q', '-b', 'mine');
        $this->commit(['src/New.php' => "<?php // UGLY\n"], 'change');

        $result = $this->gate('check', '--keep-going');

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString("code style: 1 problem\nsrc/New.php: `composer cs:fix` rewrites it.", $result['out']);
        self::assertStringContainsString('PHPStan, code style', $result['out']);
        self::assertStringNotContainsString('ESLint', $result['out']);

        $this->commit(['src/New.php' => "<?php\n", 'src/A.php' => "<?php // WRONG\n"], 'change');
        $result = $this->gate('check');

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString('src/A.php: It is wrong. [x]', $result['out']);
    }

    public function testAtMostTwoChecksRunAtOnceWhateverTheyWaited(): void
    {
        \GateFile::write($this->state('limits.json'), ['wait' => 1]);
        $first = \GateQueue::join($this->state('checks'), ['branch' => 'first']);
        $first->note('started_at', time());
        $first->note('doing', '4 processes');
        $second = \GateQueue::join($this->state('checks'), ['branch' => 'second']);
        $third = $this->startCommand('third', $this->command('check', 'tests/Unit/TwoTest.php'));
        $this->waitForTickets('checks', 3);
        $until = microtime(true) + 300;
        while (!str_contains($this->said('third'), 'longer than')) {
            self::assertLessThan($until, microtime(true), $this->said('third'));
            usleep(20_000);
        }

        $status = $this->gate('status')['out'];
        self::assertStringContainsString('Checks   1 at work, 2 waiting', $status);
        self::assertMatchesRegularExpression('/  first, process \d+, at work for .+: 4 processes/', $status);
        self::assertMatchesRegularExpression('/  develop, process \d+, waiting for \S+/', $status);
        self::assertMatchesRegularExpression('/this check has waited .+, longer than .+, and 2 are still before it\./', $this->said('third'));
        self::assertFileDoesNotExist($this->root . '/runs-TwoTest.php');

        $second->leave();
        self::assertSame(0, proc_close($third), $this->said('third'));
        self::assertStringContainsString('2 checks are before this one, and 2 run at once.', $this->said('third'));
        self::assertFileExists($this->root . '/runs-TwoTest.php');
        $first->leave();
        self::assertSame([], \GateQueue::live($this->state('checks')));
    }

    public function testACheckRunsBesideOneOther(): void
    {
        $first = \GateQueue::join($this->state('checks'), ['branch' => 'first']);

        $result = $this->gate('check', 'tests/Unit/TwoTest.php');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringNotContainsString('before this one', $result['out']);
        $first->leave();
    }

    public function testACheckRunsBesideALanding(): void
    {
        $turn = fopen($this->state('queue') . '/turn.lock', 'ce');
        self::assertIsResource($turn);
        flock($turn, LOCK_EX);

        $result = $this->gate('check', 'tests/Unit/TwoTest.php');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertFileExists($this->root . '/runs-TwoTest.php');
        flock($turn, LOCK_UN);
    }

    public function testAFailureRunsAgainAloneOnlyWhenThereIsRoom(): void
    {
        $asked = 0;
        $check = new \GateCheck($this->root . '/repo', $this->root . '/work', $this->state('checks'), 4, room: static function () use (&$asked): int {
            return ++$asked < 3 ? 0 : 4;
        });
        $outcome = new \GateOutcome();
        $work = $this->root . '/again';
        $outcome->failures[] = new \GateFailure('it', 'it fails', static fn(\GateCheck $on): \GateUnit => new \GateUnit('it', [PHP_BINARY, '-n', '-r', ''], $work));

        $check->confirm($outcome);

        self::assertGreaterThanOrEqual(3, $asked);
        self::assertFileExists($work . '/output.txt');
    }

    private function said(string $name): string
    {
        return file_get_contents($this->root . '/' . $name . '.out') . "\n" . file_get_contents($this->root . '/' . $name . '.err');
    }
}
