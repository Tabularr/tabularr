<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Notify;

use App\Core\Utils\PathNormalizer;
use App\MediaServer\Notify\RemovalLedger;
use App\MediaServer\Notify\RemovalLedgerContents;
use App\MediaServer\Notify\RemovalLedgers;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Process\LockOfAnEndedProcess;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A ledger outlives the process that wrote it, and belongs to it for as long as it runs. */
final class RemovalLedgersTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $directory;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('removal-ledgers') . '/owed';
        $this->logger = new SpyLogger();
    }

    private function ledgers(): RemovalLedgers
    {
        return new RemovalLedgers($this->directory, $this->logger);
    }

    private function started(): RemovalLedger
    {
        $ledger = $this->ledgers()->start();
        self::assertNotNull($ledger);

        return $ledger;
    }

    private function assertNoneLeft(): void
    {
        self::assertSame([], $this->ledgers()->abandoned());
    }

    /** @return list<string> */
    private function files(): array
    {
        return glob($this->directory . '/*') ?: [];
    }

    private function settle(): void
    {
        foreach ($this->files() as $file) {
            self::assertTrue(touch($file, time() - 60));
        }
    }

    public function testAFileIsOwedUntilItIsToldOrPutBack(): void
    {
        $ledger = $this->started();
        $ledger->removed('/media/A/one.mkv');
        $ledger->removed("/media/B/a name with\nevery % thing \xE9.mkv");
        $ledger->removed('/media/C/three.mkv');
        $ledger->told(['/media/A/one.mkv']);
        $ledger->putBack('/media/C/three.mkv');

        self::assertSame(["/media/B/a name with\nevery % thing \xE9.mkv"], $ledger->contents()->untold);
        self::assertSame(['/media/A/one.mkv'], $ledger->contents()->told);
        $ledger->removed('/media/A/one.mkv');
        self::assertContains('/media/A/one.mkv', $ledger->contents()->untold, 'a file removed again after a restore');
        $ledger->finish();
    }

    public function testARequestHeldIsOwedOnceUntilItLeft(): void
    {
        $ledger = $this->started();
        $ledger->held('plex', 'section 7');
        $ledger->held('plex', 'section 7');
        $ledger->held('other', 'section 7');
        self::assertSame([['connectionId' => 'plex', 'key' => 'section 7'], ['connectionId' => 'other', 'key' => 'section 7']], $ledger->contents()->held);

        $ledger->sent('plex', 'section 7');
        self::assertSame([['connectionId' => 'other', 'key' => 'section 7']], $ledger->contents()->held);
        $ledger->finish();
    }

    /**
     * A move is owed once from the title folders it leaves and goes to, until the run asks about
     * either folder, and a move into a folder it asked about before is owed again.
     */
    public function testAMoveIsOwedUntilEitherOfItsTitleFoldersIsTold(): void
    {
        $ledger = $this->started();
        $ledger->moving('/outside/One', '/media/One', true, true);
        $ledger->moving('/media/Two', "/media/Two a name with\nevery % thing \xE9", false, false);
        $ledger->moving('/media/Three', '/media/Four', false, true);
        $ledger->movesTold(['/media/One']);
        $ledger->movesTold(['/media/Four']);

        self::assertSame([['from' => '/media/Two', 'to' => "/media/Two a name with\nevery % thing \xE9", 'arrived' => false, 'asksMediaManagers' => false, 'wholeFolder' => false]], $ledger->contents()->untoldMoves);
        $ledger->moving('/outside/One', '/media/One', false, true);
        self::assertContains(['from' => '/outside/One', 'to' => '/media/One', 'arrived' => false, 'asksMediaManagers' => true, 'wholeFolder' => false], $ledger->contents()->untoldMoves, 'a title moved into again after the run asked about it');
        self::assertSame([], $ledger->contents()->untold, 'a move removes nothing');
        $ledger->finish();
    }

    /** A title folder renamed whole is written down as such, and stays so when a file moves between the same two folders. */
    public function testATitleFolderRenamedWholeIsWrittenDownAsSuch(): void
    {
        $ledger = $this->started();
        $ledger->moving('/media/One', '/media/One (2020)', true, true, wholeFolder: true);
        $ledger->moving('/media/One', '/media/One (2020)', false, true);
        $ledger->moving('/media/Two', '/media/Three', false, true);

        self::assertSame([
            ['from' => '/media/One', 'to' => '/media/One (2020)', 'arrived' => true, 'asksMediaManagers' => true, 'wholeFolder' => true],
            ['from' => '/media/Two', 'to' => '/media/Three', 'arrived' => false, 'asksMediaManagers' => true, 'wholeFolder' => false],
        ], $ledger->contents()->untoldMoves);
        $ledger->finish();
    }

    /**
     * A move whose title folders the run told Sonarr and Radarr of is still owed to the media
     * servers, but no longer to Sonarr and Radarr, and a move made afterwards is owed to both.
     */
    public function testAMoveTheRunToldSonarrAndRadarrOfIsOwedToTheMediaServersAlone(): void
    {
        $ledger = $this->started();
        $ledger->moving('/media/One', '/foreign/One', false, true);
        $ledger->moving('/media/Two', '/foreign/Two', false, true);
        $ledger->mediaManagersTold(['/foreign/One']);

        self::assertSame([
            ['from' => '/media/One', 'to' => '/foreign/One', 'arrived' => false, 'asksMediaManagers' => false, 'wholeFolder' => false],
            ['from' => '/media/Two', 'to' => '/foreign/Two', 'arrived' => false, 'asksMediaManagers' => true, 'wholeFolder' => false],
        ], $ledger->contents()->untoldMoves);
        $ledger->moving('/media/One', '/foreign/One', false, true);
        self::assertTrue($ledger->contents()->untoldMoves[0]['asksMediaManagers'], 'a file of the title moved after the run told them');
        $ledger->finish();
    }

    /**
     * The moves a batch wrote down ahead are on the disk with their files, and a run killed before any
     * file of a move left owes nothing for that title, while a move one of whose files left is owed. A
     * file that got another name at its new folder counts as gone, because it left its old path.
     */
    public function testAMoveABatchWroteDownAheadIsOwedOnlyOnceAFileOfItLeft(): void
    {
        $root = PathNormalizer::normalize($this->createTemporaryDirectory('planned-moves'));
        foreach (['One/a.mkv', 'One/b.mkv', 'Two/c.mkv', 'Three/d.mkv'] as $file) {
            @mkdir(dirname("$root/media/$file"), 0777, true);
            file_put_contents("$root/media/$file", $file);
        }
        $ledger = $this->started();
        $ledger->planned([
            ['from' => "$root/media/One", 'to' => "$root/foreign/One", 'arrived' => true, 'asksMediaManagers' => true, 'files' => [["$root/media/One/a.mkv", "$root/foreign/One/a.mkv"], ["$root/media/One/b.mkv", "$root/foreign/One/b.mkv"]]],
            ['from' => "$root/media/Two", 'to' => "$root/foreign/Two", 'arrived' => true, 'asksMediaManagers' => true, 'files' => [["$root/media/Two/c.mkv", "$root/foreign/Two/c.mkv"]]],
            ['from' => "$root/media/Three", 'to' => "$root/foreign/Three", 'arrived' => true, 'asksMediaManagers' => true, 'files' => [["$root/media/Three/d.mkv", "$root/foreign/Three/d.mkv"]]],
        ]);
        @mkdir("$root/foreign/One", 0777, true);
        self::assertTrue(rename("$root/media/One/b.mkv", "$root/foreign/One/b.mkv"));
        @mkdir("$root/foreign/Three", 0777, true);
        self::assertTrue(rename("$root/media/Three/d.mkv", "$root/foreign/Three/d (1).mkv"));
        $ledger->release();
        $this->settle();

        [$found] = $this->ledgers()->abandoned();
        $all = $found->contents();
        self::assertCount(3, $all->untoldMoves, 'each move the batch planned is on the disk');
        self::assertSame([["$root/media/One/a.mkv", "$root/foreign/One/a.mkv"], ["$root/media/One/b.mkv", "$root/foreign/One/b.mkv"]], $all->plannedFiles["$root/media/One\0$root/foreign/One"]);
        $made = $all->withMovesMade(\Tests\Support\Files\ProbeGuardFactory::probesEverything());
        self::assertNotNull($made, 'Every file answered.');
        self::assertSame(["$root/foreign/One", "$root/foreign/Three"], array_column($made->untoldMoves, 'to'), 'Two lost nothing, so it is owed nothing');
        $found->finish();
    }

    /** A move written down as its file moved is owed whether or not a batch planned it, because its file was leaving. */
    public function testAMoveWrittenAsItsFileMovedIsOwedWhateverABatchPlanned(): void
    {
        $ledger = $this->started();
        $ledger->planned([['from' => '/nowhere/One', 'to' => '/elsewhere/One', 'arrived' => true, 'asksMediaManagers' => true, 'files' => [['/nowhere/One/a.mkv', '/elsewhere/One/a.mkv']]]]);
        $ledger->moving('/nowhere/One', '/elsewhere/One', true, true);

        self::assertSame([], $ledger->contents()->plannedFiles);
        $made = $ledger->contents()->withMovesMade(\Tests\Support\Files\ProbeGuardFactory::probesEverything());
        self::assertNotNull($made);
        self::assertCount(1, $made->untoldMoves);
        $ledger->finish();
    }

    /** A title folder whose file records the run kept is one Finish Stopped Renames asks Sonarr and Radarr to rescan. */
    public function testATitleFolderWhoseFileRecordsTheRunKeptIsRescannedElsewhere(): void
    {
        $ledger = $this->started();
        $ledger->recordsKept('/media/One');
        $ledger->recordsKept('/media/One');

        self::assertSame(['/media/One' => true], $ledger->contents()->rescannedElsewhere);
        $ledger->finish();
    }

    /** A folder asked about for one batch is asked about again for the next one's files. */
    public function testARequestThatLeftCountsForTheFilesItWasSentFor(): void
    {
        $ledger = $this->started();
        $ledger->removed('/media/A/one.mkv');
        $ledger->sent('plex', "7\0/media/A");
        self::assertSame([RemovalLedgerContents::requestKey('plex', "7\0/media/A") => true], $ledger->contents()->sent);

        $ledger->told(['/media/A/one.mkv']);
        self::assertSame([], $ledger->contents()->sent);
        $ledger->finish();
    }

    public function testAFinishedLedgerIsGone(): void
    {
        $this->started()->finish();

        self::assertSame([], $this->files());
        self::assertSame([], $this->ledgers()->abandoned());
    }

    public function testALineTheProcessWasStoppedInSaysNothing(): void
    {
        $ledger = $this->started();
        $ledger->removed('/media/A/one.mkv');
        $ledger->release();
        file_put_contents($this->files()[0], 'R %2Fmedia%2FA%2Ft', FILE_APPEND);
        $this->settle();

        self::assertSame(['/media/A/one.mkv'], $this->ledgers()->abandoned()[0]->contents()->untold);
    }

    /** A full disk takes part of a line, and the next line stands on its own. */
    public function testALineTheDiskTookHalfOfIsTakenBack(): void
    {
        $path = $this->createTemporaryDirectory('half-line') . '/run.ledger';
        touch($path);
        stream_wrapper_register('half', \Tests\Support\Files\HalfWritingStream::class);
        try {
            $handle = fopen('half://' . $path, 'r+');
            self::assertIsResource($handle);
            $ledger = new RemovalLedger($handle, $path);
            $ledger->removed('/media/A/one.mkv');
            \Tests\Support\Files\HalfWritingStream::$isFull = true;
            $ledger->removed('/media/A/two.mkv');
            \Tests\Support\Files\HalfWritingStream::$isFull = false;
            $ledger->removed('/media/A/three.mkv');

            self::assertSame(['/media/A/one.mkv', '/media/A/three.mkv'], $ledger->contents()->untold);
        } finally {
            \Tests\Support\Files\HalfWritingStream::$isFull = false;
            stream_wrapper_unregister('half');
        }
    }

    /** A bracket in the data root's path is a name and no pattern. */
    public function testALedgerIsFoundUnderAFolderWithABracket(): void
    {
        $this->directory .= '/[one] {two}';
        $this->started()->release();
        foreach (scandir($this->directory) ?: [] as $name) {
            if (str_ends_with($name, '.ledger')) {
                touch($this->directory . '/' . $name, time() - 60);
            }
        }

        $left = $this->ledgers()->abandoned();
        self::assertCount(1, $left);
        self::assertFileExists($left[0]->path());
        $left[0]->finish();
    }

    /** A run makes its file a moment before it locks it. */
    public function testAFileJustMadeIsNotLeftBehind(): void
    {
        $this->started()->release();
        self::assertSame([], $this->ledgers()->abandoned());

        $this->settle();
        self::assertCount(1, $this->ledgers()->abandoned());
    }

    /** The operating system gives up the lock of a process that is killed. */
    public function testALedgerIsFoundOnceItsProcessIsKilled(): void
    {
        $process = new Process([
            PHP_BINARY, '-r',
            'require $argv[1]; $logger = new Tests\Support\Logging\SpyLogger(); $ledger = (new App\MediaServer\Notify\RemovalLedgers($argv[2], $logger))->start();'
            . '$ledger->removed("/media/A/one.mkv"); $ledger->held("plex", "section 7"); $ledger->removed("/media/B/two.mkv"); echo "ready\n"; sleep(60);',
            dirname(__DIR__, 4) . '/vendor/autoload.php', $this->directory,
        ]);
        $process->start();
        try {
            $deadline = microtime(true) + 30;
            while (!str_contains($process->getOutput(), 'ready') && microtime(true) < $deadline) {
                self::assertTrue($process->isRunning(), $process->getErrorOutput());
                usleep(20_000);
            }
            self::assertStringContainsString('ready', $process->getOutput());
            $this->settle();
            $this->assertNoneLeft();
        } finally {
            $process->stop(0, 9);
        }
        LockOfAnEndedProcess::awaitFreed($this->files()[0]);

        $left = $this->ledgers()->abandoned();
        self::assertCount(1, $left);
        self::assertSame(['/media/A/one.mkv', '/media/B/two.mkv'], $left[0]->contents()->untold);
        self::assertSame([['connectionId' => 'plex', 'key' => 'section 7']], $left[0]->contents()->held);
        $left[0]->finish();
        self::assertSame([], $this->files());
    }

    public function testARunGoesOnWithoutALedger(): void
    {
        file_put_contents($this->directory, 'a file where the folder goes');

        self::assertNull($this->ledgers()->start());
        self::assertSame([], $this->ledgers()->abandoned());
        self::assertCount(1, $this->logger->messagesAt(\App\Core\Models\LogLevel::Warning));
    }
}
