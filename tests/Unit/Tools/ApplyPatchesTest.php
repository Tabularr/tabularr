<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use Composer\InstalledVersions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies patch upgrades through Composer against disposable locked packages. */
final class ApplyPatchesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string PATCH_PATH = 'tools/patches/infection-windows-filter-limit.patch';

    /**
     * How long one Composer run may take before it counts as hung. The test measures no time,
     * and one install with its nested reinstall can take over a minute under parallel gates.
     */
    private const int COMPOSER_TIMEOUT_SECONDS = 300;

    public function testComposerInstallUpgradesThePreviousInfectionPatch(): void
    {
        [$tree] = $this->previouslyPatchedTree();
        $composerLock = (string) file_get_contents($tree . '/composer.lock');
        $current = (string) file_get_contents(self::repoPath(self::PATCH_PATH));
        $this->writePatches($tree, [$current]);

        $install = $this->composer($tree, ['install', '--no-interaction']);
        self::assertSame(0, $install->getExitCode(), $install->getOutput() . $install->getErrorOutput());
        self::assertStringContainsString('Nothing to install', $install->getErrorOutput());
        self::assertStringContainsString('reinstalling infection/infection', $install->getErrorOutput());
        self::assertSame($composerLock, file_get_contents($tree . '/composer.lock'));
        $this->assertCurrentPatchApplied($tree);

        $again = $this->composer($tree, ['install', '--no-interaction']);
        self::assertSame(0, $again->getExitCode(), $again->getErrorOutput());
        self::assertStringNotContainsString('reinstalling', $again->getErrorOutput());
        $this->assertCurrentPatchApplied($tree);
    }

    public function testRecoveryReappliesEarlierPatchesForTheSamePackage(): void
    {
        $marker = "--- a/marker.txt\n+++ b/marker.txt\n@@ -1 +1 @@\n-pristine\n+patched\n";
        [$tree] = $this->previouslyPatchedTree([$marker]);
        $this->writePatches($tree, [$marker, (string) file_get_contents(self::repoPath(self::PATCH_PATH))]);

        $install = $this->composer($tree, ['install', '--no-interaction']);
        self::assertSame(0, $install->getExitCode(), $install->getErrorOutput());
        self::assertSame('patched', trim((string) file_get_contents($tree . '/vendor/infection/infection/marker.txt')));
        $this->assertCurrentPatchApplied($tree);
    }

    public function testAPatchThatDoesNotApplyAfterReinstallFailsLoudly(): void
    {
        [$tree] = $this->previouslyPatchedTree();
        $current = str_replace(
            '-    private const int WINDOWS_FILTER_LIMIT = 10_000;',
            '-    private const int WINDOWS_FILTER_LIMIT = 11_000;',
            (string) file_get_contents(self::repoPath(self::PATCH_PATH)),
        );
        $this->writePatches($tree, [$current]);

        $install = $this->composer($tree, ['install', '--no-interaction']);
        self::assertNotSame(0, $install->getExitCode());
        self::assertStringContainsString('after reinstall', $install->getErrorOutput());
        self::assertSame(1, substr_count($install->getErrorOutput(), 'reinstalling infection/infection'));
    }

    public function testAReinstallFailureStopsTheInstall(): void
    {
        [$tree, $source] = $this->previouslyPatchedTree();
        $this->writePatches($tree, [(string) file_get_contents(self::repoPath(self::PATCH_PATH))]);
        rename($source, $source . '-unavailable');

        $install = $this->composer($tree, ['install', '--no-interaction']);
        self::assertNotSame(0, $install->getExitCode());
        self::assertStringContainsString('could not reinstall infection/infection', $install->getErrorOutput());
        self::assertStringContainsString('is not found', $install->getErrorOutput());
    }

    /**
     * Copies the patched Infection files and reverses the current patch to form a local package.
     *
     * @param list<string> $earlierPatches
     * @return array{string, string}
     */
    private function previouslyPatchedTree(array $earlierPatches = []): array
    {
        $tree = $this->createTemporaryDirectory('patch-upgrade');
        $source = $tree . '/source';
        mkdir($tree . '/tools/patches', 0o777, true);
        copy(self::repoPath('tools/patches/apply-patches.php'), $tree . '/tools/patches/apply-patches.php');
        $current = (string) file_get_contents(self::repoPath(self::PATCH_PATH));
        $patchPath = $tree . '/current.patch';
        file_put_contents($patchPath, $current);
        preg_match_all('#^--- a/(.+)$#m', $current, $matches);
        self::assertCount(3, $matches[1]);

        foreach ($matches[1] as $relative) {
            if (!is_dir(dirname($source . '/' . $relative))) {
                mkdir(dirname($source . '/' . $relative), 0o777, true);
            }
            copy(self::repoPath('vendor/infection/infection/' . $relative), $source . '/' . $relative);
        }
        $reverse = new Process(['git', 'apply', '--reverse', '-p1', $patchPath], $source);
        $reverse->run();
        self::assertSame(0, $reverse->getExitCode(), $reverse->getErrorOutput());
        $version = InstalledVersions::getPrettyVersion('infection/infection');
        self::assertIsString($version);
        file_put_contents($source . '/composer.json', json_encode([
            'name' => 'infection/infection', 'version' => $version,
        ], JSON_THROW_ON_ERROR));
        file_put_contents($source . '/marker.txt', "pristine\n");
        // A root version spares every Composer process, the helper's reinstall included, the
        // eight Git, Mercurial, Fossil and Subversion commands that would guess one.
        file_put_contents($tree . '/composer.json', json_encode([
            'name' => 'fixture/patch-upgrade',
            'version' => '1.0.0',
            'require' => ['infection/infection' => $version],
            'repositories' => [
                ['type' => 'path', 'url' => './source', 'options' => ['symlink' => false]],
                ['packagist.org' => false],
            ],
            'scripts' => ['post-install-cmd' => '@php tools/patches/apply-patches.php'],
        ], JSON_THROW_ON_ERROR));
        $previous = json_decode(
            (string) file_get_contents(self::repoPath('tests/Unit/Tools/fixtures/patches/infection-previous.patch.json')),
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsString($previous);
        $this->writePatches($tree, [...$earlierPatches, $previous]);
        $lock = $this->composer($tree, ['update', '--no-scripts', '--no-interaction', '--no-audit']);
        self::assertSame(0, $lock->getExitCode(), $lock->getErrorOutput());
        $oldInstall = $this->composer($tree, ['install', '--no-interaction']);
        self::assertSame(0, $oldInstall->getExitCode(), $oldInstall->getErrorOutput());
        $oldFilter = (string) file_get_contents($tree . '/vendor/infection/infection/src/TestFramework/PhpUnit/CommandLine/FilterBuilder.php');
        self::assertStringContainsString('WINDOWS_FILTER_LIMIT = 7_000;', $oldFilter);
        self::assertStringNotContainsString('fitWindowsCommandLine', $oldFilter);

        return [$tree, $source];
    }

    /**
     * Writes each patch with its checksum into the helper's shared lock format.
     *
     * @param list<string> $patches
     */
    private function writePatches(string $tree, array $patches): void
    {
        $entries = [];
        foreach ($patches as $index => $patch) {
            $relative = 'tools/patches/patch-' . $index . '.patch';
            file_put_contents($tree . '/' . $relative, $patch);
            $entries[] = [
                'package' => 'infection/infection', 'description' => 'Fixture patch ' . $index,
                'url' => $relative, 'sha256' => hash('sha256', $patch), 'depth' => 1,
            ];
        }
        file_put_contents($tree . '/patches.lock.json', json_encode([
            'patches' => ['infection/infection' => $entries],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Runs the installed Composer with project overrides removed from the child environment.
     *
     * @param list<string> $arguments
     */
    private function composer(string $tree, array $arguments): Process
    {
        $executable = (new ExecutableFinder())->find(PHP_OS_FAMILY === 'Windows' ? 'composer.bat' : 'composer');
        self::assertNotNull($executable, 'Composer must be installed to verify composer install.');
        $process = new Process([$executable, ...$arguments], $tree, [
            'COMPOSER' => false, 'COMPOSER_VENDOR_DIR' => false, 'COMPOSER_SKIP_SCRIPTS' => false,
        ], timeout: self::COMPOSER_TIMEOUT_SECONDS);
        $process->run();

        return $process;
    }

    /** The current patch's reverse applies only after all current hunks reach the vendor copy. */
    private function assertCurrentPatchApplied(string $tree): void
    {
        $check = new Process([
            'git', 'apply', '--check', '--reverse', '-p1', self::repoPath(self::PATCH_PATH),
        ], $tree . '/vendor/infection/infection');
        $check->run();
        self::assertSame(0, $check->getExitCode(), $check->getErrorOutput());
    }

    private static function repoPath(string $relative): string
    {
        return dirname(__DIR__, 3) . '/' . $relative;
    }
}
