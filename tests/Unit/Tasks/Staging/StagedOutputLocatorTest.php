<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputLocator;
use App\Tasks\Staging\StagedOutputRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Playback resolves only readable held outputs from the requested stored entry. */
final class StagedOutputLocatorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    #[DataProvider('roles')]
    public function testPlaybackRequiresAHeldRole(StagedFileRole $role, bool $playable): void
    {
        $path = $this->createTemporaryFile('staged-play', 'output.mkv');
        $row = new StagedOutput(1, 2, 'split', 3, 'source', 4, 5, [new StagedFile($path, 'final', $role)], 6, '2026-01-01');
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->expects($this->exactly(3))->method('find')->with(1)->willReturn(Result::successWithObject($row));
        $locator = new StagedOutputLocator($repository, new ResultHandler(self::createStub(LoggerInterface::class)), \Tests\Support\Files\ProbeGuardFactory::probesEverything());

        self::assertSame($playable ? realpath($path) : null, $locator->playablePath(1, 0), 'An output plays from its real path.');
        self::assertNull($locator->playablePath(1, -1));
        self::assertNull($locator->playablePath(1, 1));
    }

    /** @return iterable<string, array{StagedFileRole, bool}> */
    public static function roles(): iterable
    {
        foreach (StagedFileRole::cases() as $role) {
            // Part 1 of a join and a file named after it are library files, never outputs.
            yield $role->value => [$role, !in_array($role, [StagedFileRole::Archive, StagedFileRole::ReplacedPart, StagedFileRole::FollowingSidecar], true)];
        }
    }

    /**
     * A file that waits in a row is found by the temp path the row names for it, held to the
     * checks Play holds it to, and a path the row does not name is not found.
     */
    public function testAWaitingFileIsFoundOnlyAtTheTempPathItsRowNames(): void
    {
        $folder = $this->createTemporaryDirectory('staged-waiting');
        mkdir($folder . '/.tmp');
        file_put_contents($folder . '/.tmp/new.srt', "1\n00:00:01,000 --> 00:00:02,000\nOne\n");
        file_put_contents($folder . '/.tmp/other.srt', 'not staged');
        $row = new StagedOutput(1, 2, 'ocr', 3, 'source.mkv', 4, 5, [new StagedFile($folder . '/.tmp/new.srt', 'final.en.srt', StagedFileRole::Beside)], 6, '2026-01-01');
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithObject($row));
        $locator = new StagedOutputLocator($repository, new ResultHandler(self::createStub(LoggerInterface::class)), \Tests\Support\Files\ProbeGuardFactory::probesEverything());

        self::assertSame(realpath($folder . '/.tmp/new.srt'), $locator->waitingPath(1, $folder . '/.tmp/new.srt'));
        self::assertNull($locator->waitingPath(1, $folder . '/.tmp/other.srt'));
    }

    /** An output that is a link was not written by the app, so it does not play, wherever it points. */
    public function testAnOutputThatIsALinkDoesNotPlay(): void
    {
        $folder = $this->createTemporaryDirectory('staged-link');
        mkdir($folder . '/.tmp');
        file_put_contents($folder . '/.tmp/real.mkv', 'matroska bytes');
        if (!@symlink($folder . '/.tmp/real.mkv', $folder . '/.tmp/out.mkv')) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }
        $row = new StagedOutput(1, 2, 'split', 3, 'source', 4, 5, [new StagedFile($folder . '/.tmp/out.mkv', 'final', StagedFileRole::Part)], 6, '2026-01-01');
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithObject($row));
        $locator = new StagedOutputLocator($repository, new ResultHandler(self::createStub(LoggerInterface::class)), \Tests\Support\Files\ProbeGuardFactory::probesEverything());

        self::assertNull($locator->playablePath(1, 0));
    }

    /**
     * A `.tmp` folder that is a link was not made by the app, so an output in it does not play,
     * though the output itself is a plain file.
     */
    public function testAnOutputInATmpFolderThatIsALinkDoesNotPlay(): void
    {
        $folder = $this->createTemporaryDirectory('staged-folder-link');
        mkdir($folder . '/elsewhere');
        file_put_contents($folder . '/elsewhere/out.mkv', 'outside bytes');
        mkdir($folder . '/Film');
        if (!@symlink($folder . '/elsewhere', $folder . '/Film/.tmp')) {
            self::markTestSkipped('Cannot create a folder symlink here.');
        }
        $row = new StagedOutput(1, 2, 'split', 3, 'source', 4, 5, [new StagedFile($folder . '/Film/.tmp/out.mkv', 'final', StagedFileRole::Part)], 6, '2026-01-01');
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithObject($row));
        $locator = new StagedOutputLocator($repository, new ResultHandler(self::createStub(LoggerInterface::class)), \Tests\Support\Files\ProbeGuardFactory::probesEverything());

        self::assertNull($locator->playablePath(1, 0));
    }

    /** An output on a share that gives no answer is false, at once, and asked from a child. */
    public function testAnOutputOnASilentShareIsNotAnswering(): void
    {
        $row = new StagedOutput(1, 2, 'split', 3, 'source', 4, 5, [new StagedFile('//nas/media/Film/.tmp/out.mkv', 'final', StagedFileRole::Part)], 6, '2026-01-01');
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithObject($row));
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $locator = new StagedOutputLocator($repository, new ResultHandler(self::createStub(LoggerInterface::class)), \Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/media', $disk));

        self::assertFalse($locator->playablePath(1, 0));
        self::assertSame(['//nas/media'], $disk->asked);
    }

    /**
     * The original of a split whose stopped install sent it to the trash plays from its trash
     * path, by the index of the entry that names it, while its own path holds nothing. Once the
     * original is back at its path, or the row is not a split, the entry plays nothing.
     */
    public function testTheOriginalOfAStoppedSplitPlaysFromTheTrash(): void
    {
        $folder = $this->createTemporaryDirectory('staged-original-trash');
        mkdir($folder . '/Show/.tmp', 0777, true);
        mkdir($folder . '/trash');
        $source = $folder . '/Show/Show - S01E01-E02.mkv';
        $trashed = $folder . '/trash/Show - S01E01-E02.mkv';
        file_put_contents($trashed, 'original bytes');
        file_put_contents($folder . '/Show/.tmp/part1.mkv', 'part one');
        file_put_contents($folder . '/Show/.tmp/part2.mkv', 'part two');
        $files = [
            new StagedFile($folder . '/Show/.tmp/part1.mkv', $folder . '/Show/Show - S01E01.mkv', StagedFileRole::Part),
            new StagedFile($folder . '/Show/.tmp/part2.mkv', $folder . '/Show/Show - S01E02.mkv', StagedFileRole::Part),
            new StagedFile($source, $trashed, StagedFileRole::Archive, \App\Tasks\Batch\Results\OutputKind::Trash),
        ];
        $split = new StagedOutput(1, 2, 'split', 3, $source, 14, 5, $files, 16, '2026-01-01');
        $notSplit = new StagedOutput(1, 2, 'convert', 3, $source, 14, 5, [new StagedFile($folder . '/Show/.tmp/part1.mkv', $source, StagedFileRole::Replacement), $files[2]], 8, '2026-01-01');
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('find')->willReturnOnConsecutiveCalls(
            Result::successWithObject($split),
            Result::successWithObject($notSplit),
            Result::successWithObject($split),
        );
        $locator = new StagedOutputLocator($repository, new ResultHandler(self::createStub(LoggerInterface::class)), \Tests\Support\Files\ProbeGuardFactory::probesEverything());

        self::assertSame(realpath($trashed), $locator->playablePath(1, 2));
        self::assertNull($locator->playablePath(1, 1), 'A row with no part is no split.');
        file_put_contents($source, 'original bytes');
        self::assertNull($locator->playablePath(1, 2), 'An original back at its path plays as a library file.');
        self::assertSame(2, \App\Tasks\Staging\SplitOriginalInTrash::archiveIndexOf($split));
        self::assertNull(\App\Tasks\Staging\SplitOriginalInTrash::archiveIndexOf($notSplit));
    }

    public function testMissingFilesAndMissingRowsHaveNoPlaybackPath(): void
    {
        $path = $this->createTemporaryDirectory('staged-missing') . '/absent.mkv';
        $row = new StagedOutput(1, 2, 'split', 3, 'source', 4, 5, [new StagedFile($path, 'final', StagedFileRole::Part)], 6, '2026-01-01');
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('find')->willReturnOnConsecutiveCalls(
            Result::successWithObject($row),
            Result::successWithNullableObject(null, StagedOutput::class),
            Result::databaseFailure('read refused'),
        );
        $locator = new StagedOutputLocator($repository, new ResultHandler(self::createStub(LoggerInterface::class)), \Tests\Support\Files\ProbeGuardFactory::probesEverything());

        self::assertNull($locator->playablePath(1, 0));
        self::assertNull($locator->playablePath(2, 0));
        self::assertNull($locator->playablePath(3, 0));
    }
}
