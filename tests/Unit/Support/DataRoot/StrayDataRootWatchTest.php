<?php

declare(strict_types=1);

namespace Tests\Unit\Support\DataRoot;

use PHPUnit\Framework\TestCase;
use Tests\Support\DataRoot\StrayDataRootWatch;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The stray-data-root guard's own decision, isolated from the `exit()`-calling
 * subscriber that carries it into the build.
 *
 * Two ways this guard could go useless: staying mute when a run scaffolds the root, and
 * firing on a developer's real `<checkout>/data`. Both are pinned below, as is the
 * reason it deletes what it finds. A root left standing looks pre-existing to the next
 * run, which would make the guard silent after one failure.
 */
final class StrayDataRootWatchTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('strayguard');
    }

    private function guardedPath(): string
    {
        return $this->tempDir . '/data';
    }

    private function scaffold(): void
    {
        mkdir($this->guardedPath() . '/runtime/sessions', 0777, true);
        file_put_contents($this->guardedPath() . '/runtime/sessions/sess_abc', 'x');
    }

    public function testARunThatTouchesNothingIsClean(): void
    {
        $watch = new StrayDataRootWatch($this->guardedPath());
        $watch->observe('Some\\Test::testA');

        self::assertNull($watch->verdict());
    }

    public function testCreatingTheRootIsAttributedToTheTestThatDidIt(): void
    {
        $watch = new StrayDataRootWatch($this->guardedPath());

        $watch->observe('Some\\Test::testInnocent');
        $this->scaffold();
        $watch->observe('Some\\Test::testGuilty');

        $report = $watch->verdict();
        self::assertNotNull($report);
        $message = $report->message();
        self::assertStringContainsString('Some\\Test::testGuilty', $message);
        self::assertStringNotContainsString('testInnocent', $message);
        self::assertStringContainsString('runtime', $message, 'the read-out should name what landed there');
    }

    /**
     * The whole point of the guard is a checkout that must stay clean. But a real dev
     * install keeps its data root exactly here (docs/DATA_DIRECTORY.md). Firing on that
     * would fail every developer's build for doing nothing wrong, and a guard everyone
     * has learned to ignore protects nothing.
     */
    public function testAPreExistingDataRootIsNeitherReportedNorDeleted(): void
    {
        $this->scaffold();

        $watch = new StrayDataRootWatch($this->guardedPath());
        $watch->observe('Some\\Test::testA');

        self::assertNull($watch->verdict());
        self::assertFileExists(
            $this->guardedPath() . '/runtime/sessions/sess_abc',
            'a data root the guard did not create must survive the run untouched',
        );
    }

    /**
     *  Without the delete, the first offender hides every later one. And the next run
     * finds the root already there, decides it is a legitimate dev root, and says
     * nothing. One failure and the guard is permanently blind.
     */
    public function testEveryOffenderIsNamedBecauseTheRootIsRemovedInBetween(): void
    {
        $watch = new StrayDataRootWatch($this->guardedPath());

        $this->scaffold();
        $watch->observe('Some\\Test::testFirst');
        self::assertDirectoryDoesNotExist($this->guardedPath(), 'the stray root should be cleared for the next observation');

        $this->scaffold();
        $watch->observe('Other\\Test::testSecond');

        $message = $watch->verdict()?->message() ?? '';
        self::assertStringContainsString('Some\\Test::testFirst', $message);
        self::assertStringContainsString('Other\\Test::testSecond', $message);
    }

    /** A root that appears after the last test still fails the run. It is just unattributed. */
    public function testACreationAfterTheLastTestIsStillCaught(): void
    {
        $watch = new StrayDataRootWatch($this->guardedPath());
        $watch->observe('Some\\Test::testA');

        $this->scaffold();

        $report = $watch->verdict();
        self::assertNotNull($report);
        self::assertStringContainsString('no test', $report->message());
    }

    public function testTheStrayRootIsGoneOnceTheVerdictIsIn(): void
    {
        $watch = new StrayDataRootWatch($this->guardedPath());
        $this->scaffold();
        $watch->observe('Some\\Test::testA');

        self::assertNotNull($watch->verdict());
        self::assertDirectoryDoesNotExist($this->guardedPath());
    }

    /**
     *  The ten-processes-one-checkout case, and the reason the start-of-run snapshot is
     * a seed rather than a latch.
     *
     * Infection runs thirty mutant processes against one working tree, so a process can
     * start while ANOTHER one's stray root is standing. The first draft read that as "this
     * checkout has a dev data root" and returned early from `observe()` and `verdict()`
     * for the rest of its life. Including for roots it went on to create itself. That is
     * what made the finding load-dependent and its attribution a lottery: the same target
     * scored 41, 37 and 0 void kills on three identical runs (trap 24).
     *
     * The root it did not create is still neither reported nor deleted. That half is
     * {@see testAPreExistingDataRootIsNeitherReportedNorDeleted()}. What changes is that
     * the watch re-arms the moment the directory goes away.
     */
    public function testARootFoundAtStartupSilencesTheWatchOnlyWhileItStands(): void
    {
        // A sibling process's stray root is already standing as this run begins.
        $this->scaffold();
        $watch = new StrayDataRootWatch($this->guardedPath());

        $watch->observe('Some\\Test::testA');
        self::assertNull($watch->verdict(), 'a root this run did not create is not its finding');
        self::assertFileExists(
            $this->guardedPath() . '/runtime/sessions/sess_abc',
            'and is not this run\'s to delete either',
        );

        // The sibling reports it and clears it away.
        $this->deleteTree($this->guardedPath());
        $watch->observe('Some\\Test::testB');

        // Now THIS run scaffolds one. It must be caught.
        $this->scaffold();
        $watch->observe('Some\\Test::testGuilty');

        $report = $watch->verdict();
        self::assertNotNull($report, 'the watch must re-arm once the root it found is gone');
        self::assertStringContainsString('Some\\Test::testGuilty', $report->message());
        self::assertStringNotContainsString('testA', $report->message());
        self::assertDirectoryDoesNotExist(
            $this->guardedPath(),
            'a root this run DID create is still removed',
        );
    }

    private function deleteTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff((array) scandir($dir), ['.', '..']) as $item) {
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->deleteTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
