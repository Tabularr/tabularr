<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TransferOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTempFileRegistry;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What a move to another disk leaves when its process ends partway, and what the next run on the
 * same file and the sweep of abandoned temp files make of it.
 *
 * A stop during the copy leaves a partial copy in the destination's `.tmp/` folder, which is
 * nobody's file. A stop between the rename aside and the delete of a finished move leaves the
 * whole source under a `.move-finishing` name, which is a person's file until its copy is known
 * to be whole, so no test here may end with that file gone and no whole copy elsewhere.
 */
final class FileTransferLeftoversTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** Above Linux's default `pid_max`, and not a valid Windows process id either. */
    private const int DEAD_PID = 4194304;

    private string $root;
    private string $source;
    private string $copy;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('move-leftovers') . '/move-leftovers';
        mkdir($this->root . '/source', 0777, true);
        mkdir($this->root . '/destination', 0777, true);
        $this->source = $this->root . '/source/a.mkv';
        $this->copy = $this->root . '/destination/a.mkv';
    }

    public function testTheNextMoveOfAFileRemovesThePartialCopyAStoppedRunLeft(): void
    {
        $this->put($this->source, 'the bytes');
        $partial = $this->partialCopy('a.mkv.1a2b3c4d');
        $ledger = new FakeTempFileRegistry([$partial => self::DEAD_PID]);

        $moved = FileTransferFactory::scriptedSource($ledger)->move($this->source, $this->copy, TransferOptions::labeled('test'));

        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        self::assertFileDoesNotExist($partial);
        self::assertContains($partial, $ledger->forgotten);
        self::assertSame(['a.mkv'], $this->namesIn('destination'));
        self::assertSame('the bytes', file_get_contents($this->copy));
    }

    /** Two runs that write into one folder share its `.tmp/`, and the first to end removes it while it is empty. */
    public function testAStagingFolderAnotherRunRemovedBeforeItsUseIsMadeAgain(): void
    {
        $this->put($this->source, 'the bytes');

        $written = FileTransferFactory::scriptedSource(new FakeTempFileRegistry(losesFolder: true))->writeFile($this->copy, 'new text', TransferOptions::labeled('test'));
        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame('new text', file_get_contents($this->copy));

        unlink($this->copy);
        $moved = FileTransferFactory::scriptedSource(new FakeTempFileRegistry(losesFolder: true))->move($this->source, $this->copy, TransferOptions::labeled('test'));
        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        self::assertSame('the bytes', file_get_contents($this->copy));
        self::assertSame(['a.mkv'], $this->namesIn('destination'));
    }

    /** A folder that went with its share or at a person's hand is not made again as an empty one of the same name. */
    public function testAStagingFolderIsNotMadeAgainWhereTheFolderAboveItIsGone(): void
    {
        $this->put($this->source, 'the bytes');

        $written = FileTransferFactory::scriptedSource(new FakeTempFileRegistry(losesFolder: true, losesFolderAbove: true))->writeFile($this->copy, 'new text', TransferOptions::labeled('test'));
        self::assertTrue($written->isFailure());
        self::assertDirectoryDoesNotExist($this->root . '/destination');

        mkdir($this->root . '/destination');
        $moved = FileTransferFactory::scriptedSource(new FakeTempFileRegistry(losesFolder: true, losesFolderAbove: true))->move($this->source, $this->copy, TransferOptions::labeled('test'));
        self::assertTrue($moved->isFailure());
        self::assertDirectoryDoesNotExist($this->root . '/destination');
        self::assertSame('the bytes', file_get_contents($this->source));
    }

    /** A copy another run is still writing is that run's work, however long it takes. */
    public function testAPartialCopyOfARunThatIsStillAliveStays(): void
    {
        $this->put($this->source, 'the bytes');
        $partial = $this->partialCopy('a.mkv.1a2b3c4d');
        $ledger = new FakeTempFileRegistry([$partial => (int) getmypid()]);

        $moved = FileTransferFactory::scriptedSource($ledger)->move($this->source, $this->copy, TransferOptions::labeled('test'));

        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        self::assertFileExists($partial);
    }

    /**
     * The ledger also names a task's output for the same file, which can be one a person has yet
     * to accept, so only a staging copy in this move's own `.tmp/` folder is taken.
     */
    public function testOnlyAStagingCopyBesideTheDestinationIsRemoved(): void
    {
        $this->put($this->source, 'the bytes');
        mkdir($this->root . '/source/.tmp');
        mkdir($this->root . '/elsewhere/.tmp', 0777, true);
        $output = $this->root . '/source/.tmp/a.1a2b3c4d.mkv';
        $otherFolder = $this->root . '/elsewhere/.tmp/a.mkv.1a2b3c4d';
        $outputBeside = $this->partialCopy('a.1a2b3c4d.mkv');
        $this->put($output, 'an output');
        $this->put($otherFolder, 'a staging copy of another move');
        $ledger = new FakeTempFileRegistry([$output => self::DEAD_PID, $otherFolder => self::DEAD_PID, $outputBeside => self::DEAD_PID]);

        $moved = FileTransferFactory::scriptedSource($ledger)->move($this->source, $this->copy, TransferOptions::labeled('test'));

        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        self::assertFileExists($output);
        self::assertFileExists($otherFolder);
        self::assertFileExists($outputBeside);
    }

    /**
     * A move that will not be made again, as the move of a file to the trash that a Reject puts
     * back, has no next copy to remove what a stopped run left, so the caller asks for it.
     */
    public function testThePartialCopyOfAMoveThatIsNotMadeAgainIsRemovedOnRequest(): void
    {
        $this->put($this->source, 'the bytes');
        $partial = $this->partialCopy('a.mkv.1a2b3c4d');
        $ledger = new FakeTempFileRegistry([$partial => self::DEAD_PID]);

        $removed = FileTransferFactory::scriptedSource($ledger)->removeAbandonedCopies($this->source, $this->copy);

        self::assertSame(1, $removed);
        self::assertFileDoesNotExist($partial);
        self::assertContains($partial, $ledger->forgotten);
        self::assertDirectoryDoesNotExist($this->root . '/destination/.tmp', 'the folder goes once it holds nothing');
        self::assertSame('the bytes', file_get_contents($this->source));
    }

    /** A process number can belong to another process by now, so a live one keeps the copy. */
    public function testARequestLeavesThePartialCopyOfAProcessThatIsAlive(): void
    {
        $this->put($this->source, 'the bytes');
        $partial = $this->partialCopy('a.mkv.1a2b3c4d');
        $ledger = new FakeTempFileRegistry([$partial => (int) getmypid()]);

        self::assertSame(0, FileTransferFactory::scriptedSource($ledger)->removeAbandonedCopies($this->source, $this->copy));
        self::assertFileExists($partial);
    }

    /**
     * A caller that knows the process ended, by more than its number, names it, and its copy goes
     * although a process has that number now, while the copy of another live process stays.
     */
    public function testARequestThatNamesTheEndedProcessRemovesItsCopyAlone(): void
    {
        $this->put($this->source, 'the bytes');
        $partial = $this->partialCopy('a.mkv.1a2b3c4d');
        $mine = (int) getmypid();
        $transfer = FileTransferFactory::scriptedSource(new FakeTempFileRegistry([$partial => $mine]));

        self::assertSame(0, $transfer->removeAbandonedCopies($this->source, $this->copy, self::DEAD_PID));
        self::assertFileExists($partial);

        self::assertSame(1, $transfer->removeAbandonedCopies($this->source, $this->copy, $mine));
        self::assertFileDoesNotExist($partial);
    }

    /** What the ledger names beside another destination, or under no staging name, is not this move's. */
    public function testARequestRemovesOnlyStagingCopiesBesideItsDestination(): void
    {
        $this->put($this->source, 'the bytes');
        mkdir($this->root . '/elsewhere/.tmp', 0777, true);
        $otherFolder = $this->root . '/elsewhere/.tmp/a.mkv.1a2b3c4d';
        $outputBeside = $this->partialCopy('a.1a2b3c4d.mkv');
        $this->put($otherFolder, 'a staging copy of another move');
        $ledger = new FakeTempFileRegistry([$otherFolder => self::DEAD_PID, $outputBeside => self::DEAD_PID]);

        self::assertSame(0, FileTransferFactory::scriptedSource($ledger)->removeAbandonedCopies($this->source, $this->copy));
        self::assertFileExists($otherFolder);
        self::assertFileExists($outputBeside);
    }

    /**
     * A process that ends after its copy took the real name and before the staging name went
     * leaves that name as a second name of the copy. The finish of the move removes it.
     */
    public function testFinishingAStoppedMoveRemovesTheStagingNameItsCopyStillHas(): void
    {
        $this->put($this->source, 'the bytes');
        $this->put($this->copy, 'the bytes');
        $staging = $this->root . '/destination/.tmp/a.mkv.1a2b3c4d';
        mkdir(dirname($staging));
        if (!@link($this->copy, $staging)) {
            copy($this->copy, $staging);
        }
        $ledger = new FakeTempFileRegistry([$staging => self::DEAD_PID]);

        $finished = FileTransferFactory::scriptedSource($ledger)->finishStoppedMove($this->source, $this->copy, TransferOptions::labeled('test'));

        self::assertTrue($finished->isSuccess(), $finished->getMessage());
        self::assertSame([], $this->namesIn('source'));
        self::assertSame(['a.mkv'], $this->namesIn('destination'));
        self::assertSame('the bytes', file_get_contents($this->copy));
        self::assertContains($staging, $ledger->forgotten);
    }

    /** The state the next two tests start from, made by the engine itself. */
    public function testAProcessThatEndsBeforeTheDeleteLeavesTheSourceUnderAFinishingNameAndInTheLedger(): void
    {
        $ledger = new FakeTempFileRegistry();
        $aside = $this->stopBeforeTheDelete($ledger);

        self::assertFileDoesNotExist($this->source);
        self::assertSame('the bytes', file_get_contents($aside));
        self::assertSame('the bytes', file_get_contents($this->copy));
        self::assertSame([$aside], $ledger->remembered);
        self::assertSame($this->copy, $ledger->sources[$aside]);
        self::assertSame([], $ledger->forgotten);
    }

    public function testTheNextRunPutsTheNameBackAndFinishesTheMove(): void
    {
        $aside = $this->stopBeforeTheDelete(new FakeTempFileRegistry());
        $ledger = new FakeTempFileRegistry();
        $transfer = FileTransferFactory::scriptedSource($ledger);

        $putBack = $transfer->putBackSetAsideSource($this->source, TransferOptions::labeled('test'));

        self::assertTrue($putBack->isSuccess(), $putBack->getMessage());
        self::assertTrue($putBack->getValue());
        self::assertSame('the bytes', file_get_contents($this->source));
        self::assertFileDoesNotExist($aside);
        self::assertContains($aside, $ledger->forgotten);

        self::assertTrue($transfer->isStoppedMove($this->source, $this->copy));
        $finished = $transfer->finishStoppedMove($this->source, $this->copy, TransferOptions::labeled('test'));

        self::assertTrue($finished->isSuccess(), $finished->getMessage());
        self::assertSame([], $this->namesIn('source'));
        self::assertSame(['a.mkv'], $this->namesIn('destination'));
        self::assertSame('the bytes', file_get_contents($this->copy));
    }

    public function testASetAsideSourceWhoseCopyIsGoneTakesItsNameBack(): void
    {
        $aside = $this->stopBeforeTheDelete(new FakeTempFileRegistry());
        unlink($this->copy);

        $putBack = FileTransferFactory::crossDevice()->putBackSetAsideSource($this->source, TransferOptions::labeled('test'));

        self::assertTrue($putBack->isSuccess(), $putBack->getMessage());
        self::assertSame(['a.mkv'], $this->namesIn('source'));
        self::assertSame('the bytes', file_get_contents($this->source));
        self::assertFileDoesNotExist($aside);
    }

    public function testNothingIsPutBackWhileTheSourceHasItsName(): void
    {
        $aside = $this->stopBeforeTheDelete(new FakeTempFileRegistry());
        $this->put($this->source, 'a newer file');

        $putBack = FileTransferFactory::crossDevice()->putBackSetAsideSource($this->source, TransferOptions::labeled('test'));

        self::assertTrue($putBack->isSuccess(), $putBack->getMessage());
        self::assertFalse($putBack->getValue());
        self::assertSame('a newer file', file_get_contents($this->source));
        self::assertSame('the bytes', file_get_contents($aside));
    }

    public function testAFileOfAnotherNameIsNotTakenForTheSetAsideSource(): void
    {
        $other = $this->root . '/source/b.mkv.1a2b3c4d.move-finishing';
        $this->put($other, 'another file');

        $putBack = FileTransferFactory::crossDevice()->putBackSetAsideSource($this->source, TransferOptions::labeled('test'));

        self::assertTrue($putBack->isSuccess(), $putBack->getMessage());
        self::assertFalse($putBack->getValue());
        self::assertFileDoesNotExist($this->source);
        self::assertSame('another file', file_get_contents($other));
    }

    /** Two can only come from two stops, and nothing says which a person would keep. */
    public function testTwoSetAsideCopiesOfOneFileBothStay(): void
    {
        $first = $this->root . '/source/a.mkv.1a2b3c4d.move-finishing';
        $second = $this->root . '/source/a.mkv.5e6f7a8b.move-finishing';
        $this->put($first, 'one');
        $this->put($second, 'two');

        $putBack = FileTransferFactory::crossDevice()->putBackSetAsideSource($this->source, TransferOptions::labeled('test'));

        self::assertTrue($putBack->isFailure());
        self::assertStringContainsString('a.mkv.1a2b3c4d.move-finishing', $putBack->getMessage());
        self::assertStringContainsString('a.mkv.5e6f7a8b.move-finishing', $putBack->getMessage());
        self::assertSame('one', file_get_contents($first));
        self::assertSame('two', file_get_contents($second));
    }

    public function testTheSweepRemovesASetAsideSourceWhoseCopyIsWhole(): void
    {
        $aside = $this->stopBeforeTheDelete(new FakeTempFileRegistry());

        $settled = FileTransferFactory::crossDevice()->settleSetAsideSource($aside, $this->copy, TransferOptions::labeled('test'));

        self::assertTrue($settled->isSuccess(), $settled->getMessage());
        self::assertSame([], $this->namesIn('source'));
        self::assertSame('the bytes', file_get_contents($this->copy));
    }

    /** @return array<string, array{?string}> */
    public static function copiesThatAreNotWhole(): array
    {
        return [
            'no copy' => [null],
            'a shorter copy' => ['the byt'],
            'other bytes of the same size' => ['THE BYTES'],
            'an empty copy' => [''],
        ];
    }

    #[DataProvider('copiesThatAreNotWhole')]
    public function testTheSweepNeverRemovesASetAsideSourceWhoseCopyIsNotWhole(?string $copyHolds): void
    {
        $aside = $this->stopBeforeTheDelete(new FakeTempFileRegistry());
        unlink($this->copy);
        if ($copyHolds !== null) {
            $this->put($this->copy, $copyHolds);
        }

        $settled = FileTransferFactory::crossDevice()->settleSetAsideSource($aside, $this->copy, TransferOptions::labeled('test'));

        self::assertTrue($settled->isSuccess(), $settled->getMessage());
        self::assertSame(['a.mkv'], $this->namesIn('source'));
        self::assertSame('the bytes', file_get_contents($this->source));
        self::assertSame($copyHolds, is_file($this->copy) ? file_get_contents($this->copy) : null);
    }

    public function testTheSweepLeavesBothWhenTheCopyIsNotWholeAndTheOldNameIsTaken(): void
    {
        $aside = $this->stopBeforeTheDelete(new FakeTempFileRegistry());
        unlink($this->copy);
        $this->put($this->source, 'a newer file');

        $settled = FileTransferFactory::crossDevice()->settleSetAsideSource($aside, $this->copy, TransferOptions::labeled('test'));

        self::assertTrue($settled->isFailure());
        self::assertStringContainsString(basename($aside), $settled->getMessage());
        self::assertSame('the bytes', file_get_contents($aside));
        self::assertSame('a newer file', file_get_contents($this->source));
    }

    /** A name that was cut to fit does not hold the old name, so the file can only stay. */
    public function testTheSweepLeavesASetAsideSourceWhoseOldNameCannotBeRead(): void
    {
        $long = str_repeat('n', 251) . '.mkv';
        $aside = $this->root . '/source/' . TempDirectoryNames::moveFinishingName($long);
        $this->put($aside, 'the bytes');

        $settled = FileTransferFactory::crossDevice()->settleSetAsideSource($aside, $this->copy, TransferOptions::labeled('test'));

        self::assertTrue($settled->isFailure());
        self::assertSame('the bytes', file_get_contents($aside));
    }

    /**
     * Runs a stopped move's finish up to the delete of the source, where the process ends, and
     * returns the name the source was left under.
     */
    private function stopBeforeTheDelete(FakeTempFileRegistry $ledger): string
    {
        foreach ([$this->source, $this->copy] as $path) {
            $this->put($path, 'the bytes');
        }
        $transfer = FileTransferFactory::scriptedSource($ledger, removeSource: static function (string $path): bool {
            // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a process that ends at this step)
            throw new \RuntimeException('the process ends here');
        });
        try {
            $finish = $transfer->finishStoppedMove($this->source, $this->copy, TransferOptions::labeled('test'));
            self::fail('The finish went past the delete: ' . $finish->getMessage());
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException) {
        }
        $left = $this->namesIn('source');
        self::assertCount(1, $left);
        self::assertTrue(TempDirectoryNames::isMoveFinishingNameOf($left[0], 'a.mkv'), $left[0]);

        return $this->root . '/source/' . $left[0];
    }

    private function partialCopy(string $name): string
    {
        $folder = $this->root . '/destination/.tmp';
        if (!is_dir($folder)) {
            mkdir($folder);
        }
        $this->put($folder . '/' . $name, 'part of the by');

        return $folder . '/' . $name;
    }

    private function put(string $path, string $bytes): void
    {
        file_put_contents($path, $bytes);
        touch($path, 1_700_000_000);
    }

    /** @return list<string> */
    private function namesIn(string $folder): array
    {
        $names = scandir($this->root . '/' . $folder);
        self::assertIsArray($names);

        return array_values(array_diff($names, ['.', '..']));
    }
}
