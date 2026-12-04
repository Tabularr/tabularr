<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/**
 * Mirrors: tools/gate/session.php GateSession
 *
 * The tests a check chooses for a changed file on this repository's own tree, where a test reads a
 * folder whole only when it declares the folder with tests/Support/ReadsFolders.php. Before the
 * attribute, a test that named a folder of a changed file in quotes and walked any folder ran with
 * the guards, so RunAppSupervisorTest, which makes a temporary `src/Core` folder, ran for every
 * change under src/Core/Database. Every test is measured slow here, so only the changed file and
 * the rules about folders and tables choose, and the tests that name what changed are left out.
 */
final class GateDeclaredFoldersTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ROOT = __DIR__ . '/../../..';

    public function testAChangeUnderCoreDatabaseDoesNotRunTheSupervisorTestThatDeclaresNoFolder(): void
    {
        $chosen = $this->chosen('src/Core/Database/SqliteBusyRetry.php');

        self::assertNotContains('tests/Unit/Deployment/RunAppSupervisorTest.php', $chosen, 'It only makes a temporary src/Core folder.');
    }

    public function testAChangedViewRunsTheTestsThatReadEveryView(): void
    {
        $chosen = $this->chosen('src/Web/Views/partials/_change-list.php');

        self::assertContains('tests/Unit/Web/Views/FormsWithSecretsPostTest.php', $chosen);
        self::assertContains('tests/Unit/Web/Views/UiNamesAreMarkedTest.php', $chosen);
        self::assertContains('tests/Unit/Web/Views/ViewsCarryTheCspNonceTest.php', $chosen);
        self::assertNotContains('tests/Unit/Deployment/RunAppSupervisorTest.php', $chosen);
    }

    public function testAChangedClassThatKeepsAFileInTheDataRootRunsTheDeletionTest(): void
    {
        self::assertContains('tests/Unit/Deployment/WindowsDataDeletionTest.php', $this->chosen('src/Config/Deployment/PortChangeNotice.php'), 'PortChangeNotice declares a FILE_NAME.');
        self::assertNotContains('tests/Unit/Deployment/WindowsDataDeletionTest.php', $this->chosen('src/Core/Database/SqliteBusyRetry.php'), 'SqliteBusyRetry declares none.');
    }

    public function testEveryDeclaredFolderIsAFolderOfTheRepository(): void
    {
        $declared = 0;
        foreach (['tests/Unit', 'tests/Integration'] as $suite) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $suite, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $path = $file instanceof \SplFileInfo ? str_replace('\\', '/', $file->getPathname()) : '';
                if (!str_ends_with($path, 'Test.php')) {
                    continue;
                }
                $text = (string) file_get_contents($path);
                $constants = \GateSession::declaredConstants($text);
                foreach ([...\GateSession::declaredFolders($text), ...($constants === null ? [] : [$constants['folder']])] as $folder) {
                    $declared++;
                    self::assertDirectoryExists(self::ROOT . '/' . $folder, $path . ' declares a folder the repository does not have.');
                }
            }
        }
        self::assertGreaterThan(30, $declared, 'The tests that read every view declare it.');
    }

    /**
     * The test files a check chooses when only $changed changed.
     *
     * @return list<string>
     */
    private function chosen(string $changed): array
    {
        self::assertFileExists(self::ROOT . '/' . $changed);
        $tree = (string) realpath(self::ROOT);
        $state = $this->createTemporaryDirectory('gate-folders');
        $slow = [];
        $tests = new \GateTests($tree, $state, $state);
        foreach ($tests->files() as $file) {
            $slow[$file] = 99.0;
        }
        \GateFile::write($state . '/quiet-times.json', $slow);
        $chosen = new \ReflectionMethod(\GateSession::class, 'chosen');
        /** @var array{list<string>, string} $result */
        $result = $chosen->invoke(null, new \GateTests($tree, $state, $state), $tree, [$changed => ''], 0);

        return $result[0];
    }
}
