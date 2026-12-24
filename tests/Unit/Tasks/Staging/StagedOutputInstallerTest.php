<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Staging\JoinedInstallUndo;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutputInstaller;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The install a live run and Accept share: parts first, the original only once every part
 * is in place, a repeat of an install that already landed changes nothing, and a
 * replacement goes through FileInstaller.
 */
final class StagedOutputInstallerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;
    private string $source;
    private string $archivePath;

    private FileInstaller $fileInstaller;

    protected function setUp(): void
    {
        $this->fileInstaller = self::createStub(FileInstaller::class);
        $this->dir = $this->createTemporaryDirectory('staged-install');
        mkdir($this->dir . '/.tmp');
        $this->source = $this->dir . '/Show - S01E01-E02.mkv';
        $this->archivePath = $this->dir . '/Originals/Show - S01E01-E02.mkv';
        file_put_contents($this->source, 'original');
    }

    public function testEachPartIsInstalledAndTheOriginalArchivedAfterThem(): void
    {
        $files = [$this->part('S01E01'), $this->part('S01E02'), $this->archive()];

        $outcome = $this->install($files, FileTransferFactory::sameDevice());

        self::assertSame('part S01E01', file_get_contents($this->dir . '/Show - S01E01.mkv'));
        self::assertSame('part S01E02', file_get_contents($this->dir . '/Show - S01E02.mkv'));
        self::assertFileDoesNotExist($this->dir . '/.tmp/Show - S01E01.a1b2c3d4.mkv');
        self::assertFileDoesNotExist($this->source);
        self::assertSame('original', file_get_contents($this->archivePath));
        self::assertSame([
            [$this->dir . '/Show - S01E01.mkv', OutputKind::AddIndependent],
            [$this->dir . '/Show - S01E02.mkv', OutputKind::AddIndependent],
            [$this->archivePath, OutputKind::Trash],
        ], self::declared($outcome));
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate);
        self::assertFalse($outcome->writeRunHistory);
    }

    public function testAPartThatCannotMoveLeavesTheOriginalWhereItIs(): void
    {
        $first = $this->part('S01E01');
        $second = $this->part('S01E02');

        $result = (new StagedOutputInstaller(
            FileTransferFactory::refusingToMoveFrom($second->tempPath),
            OutputTempPaths::alwaysReturning('/unused'),
            new ResultHandler(FileTransferFactory::silentLogger()),
            FileTransferFactory::silentLogger(),
            $this->fileInstaller,
            FixedLongNameConfig::policy(),
            self::createStub(JoinedInstallUndo::class),
        ))->install([$first, $second, $this->archive()], new TaskRunFile($this->source));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('the original stays where it is', $result->getMessage());
        self::assertStringContainsString('Show - S01E02.mkv', $result->getMessage());
        self::assertSame('original', file_get_contents($this->source));
        self::assertFileDoesNotExist($this->archivePath);
        self::assertFileExists($second->tempPath, 'the part that did not move is still staged');
    }

    /**
     * A file that took a later episode's name since the cut stops the install before any
     * part moves, so no earlier part lands in the library beside the original.
     */
    public function testATakenPartNameStopsTheInstallBeforeAnyPartMoves(): void
    {
        $first = $this->part('S01E01');
        $second = $this->part('S01E02');
        file_put_contents($second->finalPath, 'downloaded since');

        $result = (new StagedOutputInstaller(
            FileTransferFactory::sameDevice(),
            OutputTempPaths::alwaysReturning('/unused'),
            new ResultHandler(FileTransferFactory::silentLogger()),
            FileTransferFactory::silentLogger(),
            $this->fileInstaller,
            FixedLongNameConfig::policy(),
            self::createStub(JoinedInstallUndo::class),
        ))->install([$first, $second, $this->archive()], new TaskRunFile($this->source));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Show - S01E02.mkv', $result->getMessage());
        self::assertFileExists($first->tempPath, 'the part before the taken name did not move');
        self::assertFileDoesNotExist($first->finalPath);
        self::assertSame('downloaded since', file_get_contents($second->finalPath));
        self::assertSame('original', file_get_contents($this->source));
    }

    /**
     * Accept that fails after its moves, and runs again, finds the parts and the original
     * where the first attempt put them and declares them the same way.
     */
    public function testARepeatedInstallFindsItsEarlierWorkAndDeclaresItAgain(): void
    {
        $files = [$this->part('S01E01'), $this->archive()];
        $this->install($files, FileTransferFactory::sameDevice());

        $again = $this->install($files, FileTransferFactory::sameDevice());

        self::assertSame([
            [$this->dir . '/Show - S01E01.mkv', OutputKind::AddIndependent],
            [$this->archivePath, OutputKind::Trash],
        ], self::declared($again));
        self::assertSame('part S01E01', file_get_contents($this->dir . '/Show - S01E01.mkv'));
        self::assertSame('original', file_get_contents($this->archivePath));
    }

    /**
     * An original that cannot be archived is still in the library, so it is not declared
     * Trash: the reconciler would retire a file that sits at its live path.
     */
    public function testAnOriginalThatCannotBeArchivedIsNotDeclaredTrash(): void
    {
        $result = (new StagedOutputInstaller(
            FileTransferFactory::refusingToMoveFrom($this->source),
            OutputTempPaths::alwaysReturning('/unused'),
            new ResultHandler(FileTransferFactory::silentLogger()),
            FileTransferFactory::silentLogger(),
            $this->fileInstaller,
            FixedLongNameConfig::policy(),
            self::createStub(JoinedInstallUndo::class),
        ))->install([$this->part('S01E01'), $this->archive()], new TaskRunFile($this->source));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        /** @var ProcessOutcome $outcome */
        $outcome = $result->getValue();
        self::assertSame([[$this->dir . '/Show - S01E01.mkv', OutputKind::AddIndependent]], self::declared($outcome));
        self::assertSame('original', file_get_contents($this->source));
    }

    /**
     * A replacement installs through FileInstaller over the original, which records the
     * transition the reconciler follows, so the outcome declares no output for it.
     */
    public function testAReplacementInstallsThroughFileInstallerAndDeclaresNothing(): void
    {
        $original = new TaskRunFile($this->source);
        $replacement = new StagedFile($this->dir . '/.tmp/held.mkv', $this->dir . '/Show - S01E01-E02 [MBv1].mkv', StagedFileRole::Replacement);
        $installer = $this->createMock(FileInstaller::class);
        $installer->expects($this->once())
            ->method('installHeldVersion')
            ->with($original, $replacement->tempPath, null)
            ->willReturn(Result::successWithObject(FileReplacement::make($this->source, $replacement->finalPath, '/trash/x.mkv')));
        $this->fileInstaller = $installer;

        $outcome = $this->install([$replacement], FileTransferFactory::sameDevice(), $original);

        self::assertSame([], $outcome->outputs);
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate);
        self::assertTrue($outcome->writeRunHistory, 'a Restore follows the recorded replacement back to the original');
    }

    /**
     * The subtitle files an embed took into the video go to the trash after the new version is in
     * place, and keep their names while it takes one of its own. One that changed since stays beside
     * the video, because the trash would take words the video does not hold, and one that is gone
     * stops nothing.
     */
    public function testTheEmbeddedSubtitleFilesGoToTheTrashAfterTheNewVersion(): void
    {
        $replacement = new StagedFile($this->dir . '/.tmp/held.mkv', $this->source, StagedFileRole::Replacement);
        $same = $this->embedded('Show - S01E01-E02.en.srt');
        $changed = $this->embedded('Show - S01E01-E02.de.srt');
        $gone = $this->embedded('Show - S01E01-E02.fr.srt');
        file_put_contents($changed->tempPath, 'a better subtitle than before');
        unlink($gone->tempPath);
        $installer = $this->createMock(FileInstaller::class);
        $installer->expects($this->once())
            ->method('installHeldVersion')
            ->with(self::anything(), $replacement->tempPath, null, [$same->tempPath])
            ->willReturnCallback(function () use ($same, $replacement): Result {
                self::assertFileExists($same->tempPath, 'The subtitle file leaves only once the video holds it.');

                return Result::successWithObject(FileReplacement::make($this->source, $replacement->finalPath, '/trash/x.mkv'));
            });
        $this->fileInstaller = $installer;

        $outcome = $this->install([$replacement, $same, $changed, $gone], FileTransferFactory::sameDevice());

        self::assertSame([[$same->tempPath, OutputKind::TrashConsumed]], self::declared($outcome));
        self::assertFileDoesNotExist($same->tempPath);
        self::assertFileExists($same->finalPath);
        self::assertSame('a better subtitle than before', file_get_contents($changed->tempPath));
        self::assertSame(
            ['Show - S01E01-E02.de.srt changed after the output was staged, so it stays beside the video'],
            array_column($outcome->report->details ?? [], 'text'),
        );
    }

    /** A subtitle file in the folder as it was when the output was staged. */
    private function embedded(string $name): StagedFile
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, 'words');
        $stamp = FileStamp::of($path);

        return new StagedFile($path, $this->dir . '/trash/' . $name, StagedFileRole::Archive, OutputKind::TrashConsumed, sourceSize: $stamp?->size, sourceMtime: $stamp?->mtime, sourceIdentity: $stamp?->identity, sourceEdges: StagedFile::edgesOf($stamp));
    }

    public function testAnInPlaceSubtitleInstallsAtTheOriginalPath(): void
    {
        $original = new TaskRunFile($this->source);
        $staged = new StagedFile($this->dir . '/.tmp/held.srt', $this->source, StagedFileRole::InPlace);
        $installer = $this->createMock(FileInstaller::class);
        $installer->expects($this->once())
            ->method('installInPlaceEdit')
            ->with($original, $staged->tempPath)
            ->willReturn(Result::successWithObject(FileReplacement::make($this->source, $this->source, null)));
        $this->fileInstaller = $installer;

        $outcome = $this->install([$staged], FileTransferFactory::sameDevice(), $original);

        self::assertSame([], $outcome->outputs);
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->writeRunHistory, 'a Restore follows the recorded edit back to the original');
    }

    /**
     * An in-place install the trash refused, as when the startup check already found the trash
     * folder unwritable, is the trash's refusal, which Accept says in its own words, because
     * nothing was moved and the trash refused the original.
     */
    public function testAnInPlaceInstallTheTrashRefusedIsTheTrashsRefusal(): void
    {
        $original = new TaskRunFile($this->source);
        $staged = new StagedFile($this->dir . '/.tmp/held.srt', $this->source, StagedFileRole::InPlace);
        $installer = self::createStub(FileInstaller::class);
        $installer->method('installInPlaceEdit')->willReturn(Result::fileSystemFailure('The trash folder /srv/trash2 is read-only.')->withFailureReason(\App\Library\Cleanup\TrashFailure::CopyRefused));
        $this->fileInstaller = $installer;

        $result = (new StagedOutputInstaller(
            FileTransferFactory::sameDevice(),
            OutputTempPaths::alwaysReturning('/unused'),
            new ResultHandler(FileTransferFactory::silentLogger()),
            FileTransferFactory::silentLogger(),
            $this->fileInstaller,
            FixedLongNameConfig::policy(),
            self::createStub(JoinedInstallUndo::class),
        ))->install([$staged], $original);

        self::assertTrue($result->isFailure());
        self::assertSame(\App\Tasks\Staging\StagedInstallRefusal::TrashRefused, $result->getFailureReason());
    }

    /**
     * A file staged beside the original under a name of its own, such as a cover script beside its
     * subtitle, is installed over the file at that name, which goes to the trash, and the original
     * goes to its trash path when the row archives it, recorded so a Restore brings it back.
     */
    public function testAFileBesideTheOriginalIsInstalledOverItsNameAndTheOriginalArchived(): void
    {
        $original = new TaskRunFile($this->source);
        $cover = $this->dir . '/Show - S01E01-E02.en.ass';
        file_put_contents($cover, 'earlier cover');
        $temp = $this->dir . '/.tmp/cover.ass';
        file_put_contents($temp, 'new cover');
        $stamp = \App\Core\Files\FileStamp::of($cover);
        $beside = new StagedFile($temp, $cover, StagedFileRole::Beside, OutputKind::AddIndependent, sourceSize: $stamp?->size, sourceMtime: $stamp?->mtime);
        $installer = $this->createMock(FileInstaller::class);
        $installer->expects($this->once())->method('installBeside')->with($original, $temp, $cover)->willReturn(Result::successWithString('/trash/earlier.ass'));
        $installer->expects($this->once())->method('trashOriginal')->with($original, $this->archivePath)->willReturn(Result::successWithString($this->archivePath));
        $this->fileInstaller = $installer;

        $outcome = $this->install([$beside, $this->archive()], FileTransferFactory::sameDevice(), $original);

        self::assertSame([[$cover, OutputKind::AddIndependent], [$this->archivePath, OutputKind::Trash]], self::declared($outcome));
        self::assertFalse($outcome->writeRunHistory, 'nothing takes the original\'s place');
    }

    /**
     * Convert Image-Based Subtitles to SRT Files stages its SRT files beside the video and the video
     * without the tracks they were read from as its replacement, so Accept is what removes the
     * tracks: the replacement takes the video's place, with the video in the trash, and the SRT
     * files go beside it.
     */
    public function testAcceptOfSrtFilesBesideAVideoWithoutItsTracksInstallsBoth(): void
    {
        $original = new TaskRunFile($this->source);
        $srt = $this->dir . '/Show - S01E01-E02.en.srt';
        $temp = $this->dir . '/.tmp/read.srt';
        file_put_contents($temp, "1\n00:00:01,000 --> 00:00:02,000\nHi.\n");
        $beside = new StagedFile($temp, $srt, StagedFileRole::Beside, OutputKind::AddIndependent);
        $video = new StagedFile($this->dir . '/.tmp/held.mkv', $this->source, StagedFileRole::Replacement);
        $installer = $this->createMock(FileInstaller::class);
        $installer->expects($this->once())->method('installHeldVersion')->with($original, $video->tempPath, null)
            ->willReturn(Result::successWithObject(FileReplacement::make($this->source, $this->source, '/trash/x.mkv')));
        // A failed install leaves the SRT file at its temp, where the next Accept finds it.
        $installer->expects($this->once())->method('installBeside')->with($original, $temp, $srt, true)->willReturn(Result::successWithString(''));
        $this->fileInstaller = $installer;

        $outcome = $this->install([$beside, $video], FileTransferFactory::sameDevice(), $original);

        self::assertSame([[$srt, OutputKind::AddIndependent]], self::declared($outcome));
        self::assertTrue($outcome->writeRunHistory, 'a Restore follows the recorded replacement back to the video with its tracks');
    }

    /**
     * A video whose replacement the trash refuses keeps its tracks beside the SRT files already in
     * place, which the next Accept passes over.
     */
    public function testARefusedReplacementLeavesTheVideoWithItsTracksBesideTheSrtFiles(): void
    {
        $original = new TaskRunFile($this->source);
        $temp = $this->dir . '/.tmp/read.srt';
        file_put_contents($temp, 'text');
        $beside = new StagedFile($temp, $this->dir . '/Show - S01E01-E02.en.srt', StagedFileRole::Beside, OutputKind::AddIndependent);
        $video = new StagedFile($this->dir . '/.tmp/held.mkv', $this->source, StagedFileRole::Replacement);
        $installer = $this->createMock(FileInstaller::class);
        $installer->method('installHeldVersion')->willReturn(Result::fileSystemFailure('The trash folder is read-only.'));
        $installer->expects($this->once())->method('installBeside')->willReturn(Result::successWithString(''));
        $this->fileInstaller = $installer;

        $result = (new StagedOutputInstaller(
            FileTransferFactory::sameDevice(),
            OutputTempPaths::alwaysReturning('/unused'),
            new ResultHandler(FileTransferFactory::silentLogger()),
            FileTransferFactory::silentLogger(),
            $this->fileInstaller,
            FixedLongNameConfig::policy(),
            self::createStub(JoinedInstallUndo::class),
        ))->install([$beside, $video], $original);

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('The files beside the original are in place, and the original stays where it is.', $result->getMessage());
    }

    /**
     * An SRT file that cannot be placed stops the Accept before the video loses its tracks, so the
     * video keeps them and no text it held is left only in the trash.
     */
    public function testAnSrtFileThatCannotBePlacedLeavesTheVideoWithItsTracks(): void
    {
        $original = new TaskRunFile($this->source);
        $temp = $this->dir . '/.tmp/read.srt';
        file_put_contents($temp, 'text');
        $beside = new StagedFile($temp, $this->dir . '/Show - S01E01-E02.en.srt', StagedFileRole::Beside, OutputKind::AddIndependent);
        $video = new StagedFile($this->dir . '/.tmp/held.mkv', $this->source, StagedFileRole::Replacement);
        $installer = $this->createMock(FileInstaller::class);
        $installer->method('installBeside')->willReturn(Result::fileSystemFailure('The folder is read-only.'));
        $installer->expects($this->never())->method('installHeldVersion');
        $this->fileInstaller = $installer;

        $result = $this->installer()->install([$beside, $video], $original);

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('The output was not installed, and the original stays where it is.', $result->getMessage());
    }

    /**
     * An Accept stopped after the SRT files moved, or whose video the trash refused, leaves each SRT
     * file at its name and its temp gone, so the next Accept passes over it, declares it again, and
     * puts the video without its tracks in place.
     */
    public function testAnAcceptStoppedAfterItsSrtFilesMovedPassesOverThemAndInstallsTheVideo(): void
    {
        $original = new TaskRunFile($this->source);
        $srt = $this->dir . '/Show - S01E01-E02.en.srt';
        // The name was free at staging, and the earlier attempt moved the SRT file there.
        file_put_contents($srt, "1\n00:00:01,000 --> 00:00:02,000\nHi.\n");
        $beside = new StagedFile($this->dir . '/.tmp/read.srt', $srt, StagedFileRole::Beside, OutputKind::AddIndependent);
        $video = new StagedFile($this->dir . '/.tmp/held.mkv', $this->source, StagedFileRole::Replacement);
        $installer = $this->createMock(FileInstaller::class);
        $installer->expects($this->never())->method('installBeside');
        $installer->expects($this->once())->method('installHeldVersion')->with($original, $video->tempPath, null)
            ->willReturn(Result::successWithObject(FileReplacement::make($this->source, $this->source, '/trash/x.mkv')));
        $this->fileInstaller = $installer;

        $outcome = $this->install([$beside, $video], FileTransferFactory::sameDevice(), $original);

        self::assertSame([[$srt, OutputKind::AddIndependent]], self::declared($outcome));
    }

    /**
     * An SRT file whose temp is gone while the file at its name is still the one that was there at
     * staging was never placed, so the Accept refuses rather than install the video without it.
     */
    public function testAnSrtFileWhoseTempIsGoneAndWasNeverPlacedStopsTheAccept(): void
    {
        $original = new TaskRunFile($this->source);
        $srt = $this->dir . '/Show - S01E01-E02.en.srt';
        file_put_contents($srt, 'an earlier subtitle');
        $stamp = \App\Core\Files\FileStamp::of($srt);
        $beside = new StagedFile($this->dir . '/.tmp/read.srt', $srt, StagedFileRole::Beside, OutputKind::AddIndependent, sourceSize: $stamp?->size, sourceMtime: $stamp?->mtime);
        $video = new StagedFile($this->dir . '/.tmp/held.mkv', $this->source, StagedFileRole::Replacement);
        $installer = $this->createMock(FileInstaller::class);
        $installer->method('installBeside')->willReturn(Result::fileSystemFailure('The SRT file is gone.'));
        $installer->expects($this->never())->method('installHeldVersion');
        $this->fileInstaller = $installer;

        self::assertTrue($this->installer()->install([$beside, $video], $original)->isFailure());
    }

    /**
     * A cover's row counts the subtitle once, though it is both the row's original and the entry that
     * sends it to the trash, and the earlier cover at the name it replaces.
     */
    public function testACoverRowCountsItsSubtitleOnceAndTheCoverItReplaces(): void
    {
        $row = new \App\Tasks\Staging\StagedOutput(1, 1, '47b73511', 1, $this->source, 107, 1, [
            new StagedFile($this->dir . '/.tmp/cover.ass', $this->dir . '/a.ass', StagedFileRole::Beside, OutputKind::AddIndependent, sourceSize: 679, sourceMtime: 1),
            new StagedFile($this->source, $this->archivePath, StagedFileRole::Archive, OutputKind::Trash, sourceSize: 107, sourceMtime: 1),
        ], 679, '2026-12-17 10:00:00');

        self::assertSame(107 + 679, $row->replacedBytes());
    }

    /**
     * What happened at a cover's name since the output was staged, as the refusal says it: a file
     * took a name that was free, the earlier file at the name is gone, or the file there changed.
     *
     * @return iterable<string, array{?string, ?string, string, \App\Tasks\Staging\StagedInstallRefusal}>
     */
    public static function namesChangedSinceStaging(): iterable
    {
        yield 'a file took a name that was free' => [null, 'a styled subtitle that arrived since', 'A file took the name %s after the output was staged.', \App\Tasks\Staging\StagedInstallRefusal::NameTaken];
        yield 'the earlier cover is gone' => ['earlier cover', null, '%s is no longer there.', \App\Tasks\Staging\StagedInstallRefusal::FileGone];
        yield 'the file at the name changed' => ['earlier cover', 'an earlier cover a person edited', '%s changed after the output was staged.', \App\Tasks\Staging\StagedInstallRefusal::FileChanged];
    }

    /**
     * A name whose file came, went, or changed since the output was staged stops the install, says
     * which in words and by its kind, which Accept Staged Output's row reads, and nothing moves.
     */
    #[DataProvider('namesChangedSinceStaging')]
    public function testAFileBesideWhoseNameChangedSinceStagingStopsTheInstall(?string $atStaging, ?string $now, string $what, \App\Tasks\Staging\StagedInstallRefusal $kind): void
    {
        $cover = $this->dir . '/Show - S01E01-E02.en.ass';
        $temp = $this->dir . '/.tmp/cover.ass';
        file_put_contents($temp, 'new cover');
        if ($atStaging !== null) {
            file_put_contents($cover, $atStaging);
        }
        $stamp = \App\Core\Files\FileStamp::of($cover);
        $beside = new StagedFile($temp, $cover, StagedFileRole::Beside, OutputKind::AddIndependent, sourceSize: $stamp?->size, sourceMtime: $stamp?->mtime);
        if ($now === null) {
            unlink($cover);
        } else {
            file_put_contents($cover, $now);
        }
        $installer = $this->createMock(FileInstaller::class);
        $installer->expects($this->never())->method('installBeside');
        $this->fileInstaller = $installer;

        $result = (new StagedOutputInstaller(
            FileTransferFactory::sameDevice(),
            OutputTempPaths::alwaysReturning('/unused'),
            new ResultHandler(FileTransferFactory::silentLogger()),
            FileTransferFactory::silentLogger(),
            $this->fileInstaller,
            FixedLongNameConfig::policy(),
            self::createStub(JoinedInstallUndo::class),
        ))->install([$beside], new TaskRunFile($this->source));

        self::assertTrue($result->isFailure());
        self::assertSame(
            'The output was not installed, and the original stays where it is. '
            . sprintf($what, \App\Core\Logging\LogText::name('Show - S01E01-E02.en.ass'))
            . ' Reject the output and run the task again.',
            $result->getMessage(),
        );
        self::assertSame($kind, $result->getFailureReason());
        self::assertSame($now, is_file($cover) ? file_get_contents($cover) : null, 'The file at the name stays as it is.');
        self::assertSame('new cover', file_get_contents($temp), 'The staged cover waits.');
    }

    /** A conversion was held under its new container, which the install must keep. */
    public function testAReplacementHeldUnderAnotherContainerKeepsIt(): void
    {
        $original = new TaskRunFile($this->source);
        $replacement = new StagedFile($this->dir . '/.tmp/held.mp4', $this->dir . '/Show - S01E01-E02.mp4', StagedFileRole::Replacement);
        $installer = $this->createMock(FileInstaller::class);
        $installer->expects($this->once())
            ->method('installHeldVersion')
            ->with($original, $replacement->tempPath, 'mp4')
            ->willReturn(Result::successWithObject(FileReplacement::make($this->source, $replacement->finalPath, null)));
        $this->fileInstaller = $installer;

        $this->install([$replacement], FileTransferFactory::sameDevice(), $original);
    }

    public function testAReplacementThatCannotInstallFailsTheAccept(): void
    {
        $replacement = new StagedFile($this->dir . '/.tmp/held.mkv', $this->dir . '/Show.mkv', StagedFileRole::Replacement);
        $installer = self::createStub(FileInstaller::class);
        $installer->method('installHeldVersion')->willReturn(Result::fileSystemFailure('Output file was not created or is empty'));
        $this->fileInstaller = $installer;

        $result = (new StagedOutputInstaller(
            FileTransferFactory::sameDevice(),
            OutputTempPaths::alwaysReturning('/unused'),
            new ResultHandler(FileTransferFactory::silentLogger()),
            FileTransferFactory::silentLogger(),
            $this->fileInstaller,
            FixedLongNameConfig::policy(),
            self::createStub(JoinedInstallUndo::class),
        ))->install([$replacement], new TaskRunFile($this->source));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('the original stays where it is', $result->getMessage());
        self::assertStringContainsString('Output file was not created', $result->getMessage());
    }

    public function testAPartPastTheNameLimitIsInstalledUnderItsFittedName(): void
    {
        $long = $this->longPart('S01E01 - ' . trim(str_repeat('Long Title ', 25)) . ' [WEBDL-1080p]-GRP');

        $outcome = $this->install([$long, $this->part('S01E02'), $this->archive()], FileTransferFactory::sameDevice());

        $installed = self::declared($outcome)[0][0];
        self::assertSame($this->dir, dirname($installed));
        self::assertLessThanOrEqual(255, strlen(basename($installed)));
        self::assertStringEndsWith('... [WEBDL-1080p]-GRP.mkv', $installed);
        self::assertSame('long part', file_get_contents($installed));
    }

    public function testAPartRefusedByTheSettingStopsTheInstallBeforeAnyPartMoves(): void
    {
        $first = $this->part('S01E01');
        $long = $this->longPart('S01E02 - ' . trim(str_repeat('Long Title ', 25)));

        $result = (new StagedOutputInstaller(
            FileTransferFactory::sameDevice(),
            OutputTempPaths::alwaysReturning('/unused'),
            new ResultHandler(FileTransferFactory::silentLogger()),
            FileTransferFactory::silentLogger(),
            $this->fileInstaller,
            FixedLongNameConfig::policy('refuse'),
            self::createStub(JoinedInstallUndo::class),
        ))->install([$first, $long, $this->archive()], new TaskRunFile($this->source));

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('The output was not installed, and the original stays where it is. The name ', $result->getMessage());
        self::assertFileExists($first->tempPath);
        self::assertFileDoesNotExist($first->finalPath);
        self::assertSame('original', file_get_contents($this->source));
    }

    /**
     * The pictures of the original's Jellyfin `.trickplay` folder go to the trash with it, and the
     * folder they leave empty goes too, while a `.trickplay` folder named after another video stays.
     */
    public function testTheOriginalsTrickplayFolderGoesWithIt(): void
    {
        $own = $this->dir . '/Show - S01E01-E02.trickplay';
        mkdir($own . '/320 - 10x10', 0777, true);
        file_put_contents($own . '/320 - 10x10/0.jpg', 'tile');
        mkdir($this->dir . '/Show - S01E01.trickplay');
        file_put_contents($this->dir . '/Show - S01E01.trickplay/0.jpg', 'another tile');
        $tile = new StagedFile($own . '/320 - 10x10/0.jpg', $this->dir . '/Originals/0.jpg', StagedFileRole::Archive, OutputKind::TrashConsumed);

        $outcome = $this->install([$this->part('S01E01'), $this->archive(), $tile], FileTransferFactory::sameDevice());

        self::assertSame('tile', file_get_contents($this->dir . '/Originals/0.jpg'));
        self::assertDirectoryDoesNotExist($own);
        self::assertSame('another tile', file_get_contents($this->dir . '/Show - S01E01.trickplay/0.jpg'));
        self::assertContains([$own . '/320 - 10x10/0.jpg', OutputKind::TrashConsumed], self::declared($outcome));
    }

    private function part(string $episode): StagedFile
    {
        $temp = $this->dir . '/.tmp/Show - ' . $episode . '.a1b2c3d4.mkv';
        file_put_contents($temp, 'part ' . $episode);

        return new StagedFile($temp, $this->dir . '/Show - ' . $episode . '.mkv', StagedFileRole::Part, OutputKind::AddIndependent);
    }

    /** A part whose final name is past 255 bytes, staged under a short temp name as the app stages one. */
    private function longPart(string $episode): StagedFile
    {
        $temp = $this->dir . '/.tmp/long.a1b2c3d4.mkv';
        file_put_contents($temp, 'long part');
        $part = new StagedFile($temp, $this->dir . '/Show - ' . $episode . '.mkv', StagedFileRole::Part, OutputKind::AddIndependent);
        self::assertGreaterThan(255, strlen(basename($part->finalPath)));

        return $part;
    }

    private function archive(): StagedFile
    {
        return new StagedFile($this->source, $this->archivePath, StagedFileRole::Archive, OutputKind::Trash);
    }

    private function installer(): StagedOutputInstaller
    {
        return new StagedOutputInstaller(
            FileTransferFactory::sameDevice(),
            OutputTempPaths::alwaysReturning('/unused'),
            new ResultHandler(FileTransferFactory::silentLogger()),
            FileTransferFactory::silentLogger(),
            $this->fileInstaller,
            FixedLongNameConfig::policy(),
            self::createStub(JoinedInstallUndo::class),
        );
    }

    /** @param list<StagedFile> $files */
    private function install(array $files, FileTransfer $transfer, ?TaskRunFile $original = null): ProcessOutcome
    {
        $result = (new StagedOutputInstaller(
            $transfer,
            OutputTempPaths::alwaysReturning('/unused'),
            new ResultHandler(FileTransferFactory::silentLogger()),
            FileTransferFactory::silentLogger(),
            $this->fileInstaller,
            FixedLongNameConfig::policy(),
            self::createStub(JoinedInstallUndo::class),
        ))->install($files, $original ?? new TaskRunFile($this->source));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        /** @var ProcessOutcome $outcome */
        $outcome = $result->getValue();

        return $outcome;
    }

    /** @return list<array{string, OutputKind}> */
    private static function declared(ProcessOutcome $outcome): array
    {
        return array_values(array_map(
            static fn(OutputFile $output): array => [$output->path, $output->kind],
            $outcome->outputs,
        ));
    }
}
