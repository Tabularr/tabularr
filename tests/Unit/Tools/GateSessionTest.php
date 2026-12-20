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
        \GateFile::write($this->state('quiet-times.json'), ['tests/Unit/OneTest.php' => 200.0, 'tests/Unit/FiveTest.php' => 100.0]);
        $result = $this->gate('check');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertSame(['Guard', 'One', 'Three'], $ran(), 'Both would take longer than a check gives them.');
        self::assertStringContainsString('1 of the 2 that name what changed, those that name it most closely, because that is more than 1, and a landing runs the rest', $result['out']);
    }

    /**
     * TriggerControllerTest takes 7 seconds, so no check ran it with the guards, and it rejected nine
     * landings in six days for the same count.
     */
    public function testASlowClassThatRejectedALandingRunsInEveryCheck(): void
    {
        $this->commit(['tests/Unit/SlowTest.php' => "<?php\n", 'tests/Unit/OtherSlowTest.php' => "<?php\n"], 'tests');
        \GateFile::write($this->state('quiet-times.json'), ['tests/Unit/SlowTest.php' => 7.2, 'tests/Unit/OtherSlowTest.php' => 7.2]);
        $this->git('checkout', '-q', '-b', 'mine');
        $this->commit(['src/Deep/Thing.php' => "<?php\n"], 'change');

        self::assertSame(0, $this->gate('check')['exit']);
        self::assertSame([], glob($this->root . '/runs-*') ?: [], 'Neither rejected anything yet.');

        \GateFile::append($this->state('history.jsonl'), ['result' => 'rejected', 'text' => "1 failure\n\nTests\\Unit\\SlowTest::testIt\nit fails"]);
        $result = $this->gate('check');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringContainsString('1 test files: 0 changed, 1 guards', $result['out']);
        self::assertSame(['runs-SlowTest.php'], array_map(basename(...), glob($this->root . '/runs-*') ?: []));
    }

    /** The test of the one class a change is about comes before those that name the class all of them use. */
    public function testTheTestsThatNameAChangeMostCloselyComeFirst(): void
    {
        $texts = ['tests/Unit/ATest.php' => 'use App\\Config\\Registry;', 'tests/Unit/BTest.php' => 'use App\\Config\\Registry;', 'tests/Unit/CTest.php' => 'use App\\Config\\Registry; use App\\Deep\\Thing;', 'tests/Unit/DTest.php' => "'page.css'; use App\\Config\\RegistryOther;"];
        $paths = ['src/Config/Registry.php', 'src/Deep/Thing.php', 'web/page.css'];
        $each = static fn(string $file): float => $file === 'tests/Unit/ATest.php' ? 9.0 : 1.0;

        self::assertSame(['tests/Unit/CTest.php', 'tests/Unit/DTest.php'], \GateSession::closest($paths, $texts, $each, 2.0));
        self::assertSame(['tests/Unit/CTest.php', 'tests/Unit/DTest.php', 'tests/Unit/BTest.php'], \GateSession::closest($paths, $texts, $each, 5.0), 'One that does not fit leaves the room to the next.');
        self::assertSame([], \GateSession::closest([], [], $each, 5.0));
    }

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

    /**
     * A test that reads a whole folder declares it with the ReadsFolders attribute, so a check runs
     * it with the guards when a file in that folder or below it changes. FormsWithSecretsPostTest
     * reads every view of src/Web/Views, and a check that did not choose it for a changed view passed
     * a form the landing refused. A test that only names the folder, even beside a helper that walks
     * folders, declares nothing and is not chosen this way.
     */
    public function testATestThatDeclaresTheFolderOfAChangedFileRunsWithTheGuards(): void
    {
        $this->commit([
            'tests/Support/Web/Scanner.php' => '<?php new \\RecursiveDirectoryIterator($dir);',
            'tests/Unit/FormsTest.php' => "<?php use Tests\\Support\\ReadsFolders;\n#[ReadsFolders('src/Web/Views')]\nfinal class FormsTest {}",
            'tests/Unit/WiderTest.php' => "<?php\n#[\\Tests\\Support\\ReadsFolders(\n    'web/assets/js',\n    \"src/Web/\",\n)]\nfinal class WiderTest {}",
            'tests/Unit/NamesOnlyTest.php' => "<?php use Tests\\Support\\Web\\Scanner; const VIEWS = __DIR__ . '/../../src/Web/Views';",
            'tests/Unit/OtherFolderTest.php' => "<?php\n#[ReadsFolders('src/Web/ViewsOld')]\nfinal class OtherFolderTest {}",
        ], 'tests');
        $this->git('checkout', '-q', '-b', 'mine');
        $this->commit(['src/Web/Views/partials/dialog.php' => "<?php\n"], 'a view');
        $declared = fn(string $test): array => \GateSession::declaredFolders((string) file_get_contents($this->root . '/repo/tests/Unit/' . $test . '.php'));

        self::assertSame(['src/Web/Views'], $declared('FormsTest'));
        self::assertSame(['web/assets/js', 'src/Web'], $declared('WiderTest'), 'Its full name, many lines, double quotes, and a slash at the end are read.');
        self::assertSame([], $declared('NamesOnlyTest'));
        self::assertTrue(\GateSession::readsAChangedFolder(['src/Web'], ['src/Web/Views/partials/dialog.php']), 'A file below the folder is in it.');
        self::assertFalse(\GateSession::readsAChangedFolder(['src/Web/ViewsOld'], ['src/Web/Views/partials/dialog.php']));
        self::assertFalse(\GateSession::readsAChangedFolder(['src/Web/Views'], ['src/Web/ViewsOld/dialog.php']), 'A folder whose name only starts the same is another folder.');

        $result = $this->gate('check');

        self::assertSame(0, $result['exit'], $result['out']);
        $ran = array_map(static fn(string $path): string => substr(basename($path, 'Test.php'), 5), glob($this->root . '/runs-*') ?: []);
        self::assertContains('Forms', $ran, $result['out']);
        self::assertContains('Wider', $ran, $result['out']);
        self::assertNotContains('NamesOnly', $ran, $result['out']);
        self::assertNotContains('OtherFolder', $ran, $result['out']);
    }

    /**
     * A script under bin/ or web/ that requires a file of src/ by hand runs it with no autoloader,
     * so a change to that file, or to a file it requires by hand in turn, can break the script
     * though no test names the changed file. bin/disk-answer.php requires ShareRootCheck.php under
     * `php -n`, and a branch that made ShareRootCheck call another class passed its check while
     * DiskQuestionsTest, which names only the script, failed the landing.
     */
    public function testATestOfAScriptRunsWhenAFileTheScriptLoadsByHandChanges(): void
    {
        $this->commit([
            'bin/answer.php' => "<?php\nrequire_once __DIR__ . '/../src/Files/Check.php';\n",
            'web/other.php' => "<?php\nrequire __DIR__ . '/../vendor/autoload.php';\n",
            'src/Files/Check.php' => "<?php\nrequire_once __DIR__ . '/Helper.php';\n",
            'src/Files/Helper.php' => "<?php\n",
            'src/Files/Unrelated.php' => "<?php\n",
            'tests/Unit/AnswerTest.php' => "<?php 'bin/answer.php';\n",
            'tests/Unit/OtherTest.php' => "<?php 'web/other.php';\n",
        ], 'tests');
        $this->git('checkout', '-q', '-b', 'mine');
        $this->commit(['src/Files/Helper.php' => "<?php // changed\n"], 'a hand-loaded file');

        self::assertSame(['bin/answer.php'], \GateSession::handLoaders($this->root . '/repo', ['src/Files/Helper.php']), 'A file required by a file the script requires counts.');
        self::assertSame([], \GateSession::handLoaders($this->root . '/repo', ['src/Files/Unrelated.php']));
        self::assertSame(['bin/answer.php'], \GateSession::handLoaders($this->root . '/repo', ['bin/answer.php']), 'The script itself counts.');

        $result = $this->gate('check');

        self::assertSame(0, $result['exit'], $result['out']);
        $ran = array_map(static fn(string $path): string => substr(basename($path, 'Test.php'), 5), glob($this->root . '/runs-*') ?: []);
        self::assertContains('Answer', $ran, $result['out']);
        self::assertNotContains('Other', $ran, $result['out']);
    }

    /**
     * A test that reads a constant of some names from every class of a folder declares it with the
     * ReadsConstants attribute, so a check runs it when a changed PHP file there declares one of
     * those names, though the class does not name the test. WindowsDataDeletionTest reads every
     * `FILE_NAME` under src, and a branch that added one passed its check and the landing refused it.
     */
    public function testATestThatReadsAConstantRunsWhenAChangedClassDeclaresIt(): void
    {
        $this->commit([
            'tests/Unit/DeletionTest.php' => "<?php use Tests\\Support\\ReadsConstants;\n#[ReadsConstants('src', 'FILE_NAME', 'KEY_FILE')]\nfinal class DeletionTest {}",
            'tests/Unit/ElsewhereTest.php' => "<?php\n#[ReadsConstants('feedback/src', 'FILE_NAME')]\nfinal class ElsewhereTest {}",
            'src/Plain.php' => "<?php\nfinal class Plain {}\n",
        ], 'tests');
        $this->git('checkout', '-q', '-b', 'mine');
        $ran = fn(): array => array_map(static fn(string $path): string => substr(basename($path, 'Test.php'), 5), glob($this->root . '/runs-*') ?: []);

        self::assertSame(['folder' => 'src', 'names' => ['FILE_NAME', 'KEY_FILE']], \GateSession::declaredConstants("#[\\Tests\\Support\\ReadsConstants(\n    'src/',\n    'FILE_NAME',\n    \"KEY_FILE\",\n)]"));
        self::assertNull(\GateSession::declaredConstants("#[ReadsFolders('src')]"));
        self::assertTrue(\GateSession::readsAChangedConstant(['folder' => 'src', 'names' => ['FILE_NAME']], ['src/Deep/Identity.php' => "    public const string FILE_NAME = 'tool-identity.json';"]));
        self::assertTrue(\GateSession::readsAChangedConstant(['folder' => 'src', 'names' => ['KEY_FILE']], ['src/A.php' => 'private const KEY_FILE = "a.key";']), 'An untyped and private constant is declared too.');
        self::assertFalse(\GateSession::readsAChangedConstant(['folder' => 'src', 'names' => ['FILE_NAME']], ['src/A.php' => "const string LOG_FILE_NAME = 'a';\n\$x = self::FILE_NAME;"]), 'Another name, or a use of the constant, declares nothing.');
        self::assertFalse(\GateSession::readsAChangedConstant(['folder' => 'src', 'names' => ['FILE_NAME']], ['feedback/src/A.php' => "const string FILE_NAME = 'a';"]), 'A file outside the folder.');

        $this->commit(['src/Plain.php' => "<?php\nfinal class Plain {}\n// changed\n"], 'no constant');
        $result = $this->gate('check');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertNotContains('Deletion', $ran(), $result['out']);

        $this->commit(['src/Deep/Identity.php' => "<?php\nfinal class Identity\n{\n    public const string FILE_NAME = 'tool-identity.json';\n}\n"], 'a file in the data root');
        $result = $this->gate('check');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertContains('Deletion', $ran(), $result['out']);
        self::assertNotContains('Elsewhere', $ran(), $result['out']);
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
