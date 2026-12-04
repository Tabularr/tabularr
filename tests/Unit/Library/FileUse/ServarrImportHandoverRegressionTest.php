<?php

declare(strict_types=1);

namespace Tests\Unit\Library\FileUse;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseState;
use App\Library\FileUse\Probes\DotSiblingProbe;
use App\Library\FileUse\Probes\MtimeRecencyProbe;
use App\Library\FileUse\WriterHandoverRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileUse\CompletenessInspectors;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The production defect, over the real probe stack: real {@see FileUseInspector},
 * real {@see MtimeRecencyProbe}, real {@see DotSiblingProbe}, real
 * {@see WriterHandoverRegistry}, real files on disk. The app produced none of
 * these files, so self-write custody cannot answer. The handover has to.
 *
 * The observed sequence (2026-08-15, `ExternalApiController::servarrWebhook`, now `TriggerHookController`):
 *
 * ```
 * 13:34:05  Sonarr finishes importing the episode                 ← mtime = T
 * 13:36:02  webhook fires; job queued and launched                ← queued_at = T + 117s
 * 13:36:02  Skipping. Modified 117s ago, so it may still be
 *           open for writing (mtime)                              ← its own target file
 * 13:36:02  Results: (1 Total Files) (0 Checked) (1 Skipped)      ← reported as SUCCESS
 * ```
 *
 * The writer was Sonarr and it had announced it was finished. Announcing it is
 * the entire reason the run exists. Intermittent, too: the import-to-launch lag
 * sits right at the 120s window's edge (102s and 117s in one afternoon), so most
 * runs squeaked through and a minority skipped, silently, as `Completed`.
 *
 * The counterweights below are what stop the fix from degenerating into
 * "disable the check for files an arr mentioned".
 */
final class ServarrImportHandoverRegressionTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';

    private WriterHandoverRegistry $handover;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('handover');
        $this->handover = new WriterHandoverRegistry();
    }

    /**
     * Step one of the log above: the file Sonarr imported 117 seconds ago, on the
     * run its own import webhook launched. Before the handover this was a skip.
     */
    public function testTheFileTheImportWebhookLaunchedThisRunForIsNotReportedInUse(): void
    {
        $path = $this->importedFile('MAO (2026) - S01E20.mkv', importedSecondsAgo: 117);
        $this->launchedByWebhook('sonarr', [$path], queuedSecondsAgo: 0);

        $verdict = $this->inspector()->inspect($path);

        self::assertSame(
            FileUseState::Free,
            $verdict->state,
            'the import that fired this run had already finished writing the file; '
            . 'verdict was: ' . $verdict->describe(),
        );
    }

    /**
     * The counterweight. An identical-looking hot file in the same directory that
     * no webhook named, another import still copying in, must still read InUse.
     */
    public function testAHotFileTheWebhookDidNotNameIsStillReportedInUse(): void
    {
        $handedOver = $this->importedFile('MAO (2026) - S01E20.mkv', importedSecondsAgo: 117);
        $stillCopying = $this->importedFile('MAO (2026) - S01E21.mkv', importedSecondsAgo: 3);
        $this->launchedByWebhook('sonarr', [$handedOver], queuedSecondsAgo: 0);

        $verdict = $this->inspector()->inspect($stillCopying);

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertStringContainsString('open for writing', $verdict->reason);
    }

    /**
     * The handover vouches for the bytes the arr left, not for the path forever.
     * A job can wait minutes in the queue behind other work; a write that lands
     * after the launch was recorded is exactly the unaccounted-for writer this
     * probe exists to catch.
     */
    public function testAWriteThatLandedAfterTheWebhookIsStillReportedInUse(): void
    {
        $path = $this->importedFile('Cryptid (2022).mkv', importedSecondsAgo: 0);
        $this->launchedByWebhook('radarr', [$path], queuedSecondsAgo: 600);

        $verdict = $this->inspector()->inspect($path);

        self::assertSame(FileUseState::InUse, $verdict->state);
        // And it says WHY it is still in use. "Nobody vouched for this" and
        // "someone vouched for it, then something wrote it again" are opposite
        // diagnoses, and the generic reason would send a reader after a wiring bug.
        self::assertStringContainsString('after the launch that vouched for it', $verdict->reason);
    }

    /**
     * A handover vetoes only the mtime probe's recency inference. It is not a
     * blanket "this file is free". An encoder temp file beside a freshly imported
     * episode still wins, because something IS writing there.
     */
    public function testAHandoverDoesNotMuteTheOtherProbes(): void
    {
        $path = $this->importedFile('MAO (2026) - S01E20.mkv', importedSecondsAgo: 117);
        $this->launchedByWebhook('sonarr', [$path], queuedSecondsAgo: 0);

        touch(dirname($path) . DIRECTORY_SEPARATOR . '.' . basename($path));

        $verdict = $this->inspector()->inspect($path);

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertStringContainsString('encoder', $verdict->describe());
    }

    // Harness

    /**
     * The real cost-ordered probe stack, minus the Tdarr probe (no HTTP in a unit
     * test). The repository answers "we never produced this" for every path, which
     * is the truth for a Servarr import. So nothing here rides on self-write
     * custody.
     */
    private function inspector(): FileUseInspector
    {
        $repository = self::createStub(MediaFileRepository::class);
        $repository->method('findProducedFingerprintByPath')
            ->willReturn(Result::successWithArray([], 'not ours', LogLevel::Debug)->withCategory('test'));

        return new FileUseInspector([
            new MtimeRecencyProbe(
                $repository,
                self::createStub(ResultHandler::class),
                $this->handover,
                self::createStub(LoggerInterface::class),
                CompletenessInspectors::silent(),
                $this->fileUseConfig(),
            ),
            new DotSiblingProbe($this->fileUseConfig()),
        ]);
    }

    private function fileUseConfig(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);
        $config->method('settingString')->willReturn('.');

        return $config;
    }

    /** Write a real file and stamp the mtime the arr's import would have left. */
    private function importedFile(string $filename, int $importedSecondsAgo): string
    {
        $path = $this->tempDir . '/' . $filename;
        file_put_contents($path, 'IMPORTED');
        touch($path, time() - $importedSecondsAgo);
        clearstatcache(true, $path);

        return $path;
    }

    /**
     * The `jobs` row a Servarr webhook leaves behind, as the task worker reads it
     * back: the handover the adapter stamped, the paths the payload named, and the
     * moment the launch was recorded.
     *
     * `$arr` is carried only to keep each case reading like the production event it
     * reproduces. The declaration itself no longer depends on the trigger label.
     *
     * @param list<string> $targetPaths
     */
    private function launchedByWebhook(string $arr, array $targetPaths, int $queuedSecondsAgo): void
    {
        self::assertContains($arr, ['sonarr', 'radarr'], 'the webhook adapter this case reproduces');

        $this->handover->initializeFromJob(
            true,
            $targetPaths,
            DbClock::fromTimestamp(time() - $queuedSecondsAgo),
        );
    }
}
