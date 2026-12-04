<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Restore;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Library\Models\MediaFile;
use App\Library\Restore\TrashSourceResolver;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The resolver answers "where are this version's bytes now?".
 *
 * The load-bearing case is the last one: the recorded `trashed_path` must keep working
 * after `trash_dir` is re-pointed. That is the whole reason the column exists. The
 * basename search it replaced looks only inside the CURRENT setting, so it goes blind
 * the moment the setting moves while the files stay where they are.
 */
final class TrashSourceResolverTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempRoot;
    private string $trashDir;

    protected function setUp(): void
    {
        $this->tempRoot = $this->createTemporaryDirectory('trashsource') . '/trashsource';
        $this->trashDir = $this->tempRoot . '/Trash';
        mkdir($this->trashDir . '/FixSubtitleFiles', 0777, true);
    }

    public function testALiveVersionHasNothingToResolve(): void
    {
        $resolver = $this->resolver($this->trashDir);

        self::assertNull($resolver->resolve($this->version(deletedAt: null, trashedPath: null)));
    }

    public function testTheRecordedPathIsUsedVerbatimWhenTheFileIsThere(): void
    {
        $trashed = $this->trashDir . '/FixSubtitleFiles/a.mkv';
        file_put_contents($trashed, 'bytes');

        $source = $this->resolver($this->trashDir)->resolve($this->version(trashedPath: $trashed));

        self::assertNotNull($source);
        self::assertSame($trashed, $source->path);
        self::assertTrue($source->recorded);
    }

    /**
     * A recorded name ending in a space is looked up and answered as recorded, because the
     * trimmed name names a different file. PHP on Windows refuses to create such a name and
     * resolves it to the name without the space, so there the file is created under that name.
     */
    /**
     * A request passes its guard, so a recorded copy on a share that gives no answer ends the
     * lookup at once. The share is asked from a child, and its mark is left for the caller.
     */
    public function testARequestStopsAtACopyOnASilentShare(): void
    {
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $guard = \Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/media', $disk);

        $source = $this->resolver($this->trashDir)->resolve($this->version(trashedPath: '//nas/media/.trash/a.mkv'), null, $guard);

        self::assertNull($source);
        self::assertSame(['//nas/media'], $disk->asked, 'Nothing else is asked, the trash folder walk included.');
        self::assertTrue($guard->isMarked('//nas/media/.trash/a.mkv'));
    }

    /** A request finds a recorded copy on a disk that answers, as a task does. */
    public function testARequestFindsARecordedCopyThroughItsGuard(): void
    {
        $trashed = $this->trashDir . '/FixSubtitleFiles/a.mkv';
        file_put_contents($trashed, 'bytes');

        $source = $this->resolver($this->trashDir)->resolve($this->version(trashedPath: $trashed), null, \Tests\Support\Files\ProbeGuardFactory::probesEverything());

        self::assertSame($trashed, $source?->path);
    }

    public function testARecordedPathEndingInASpaceIsFoundAsRecorded(): void
    {
        $trashed = $this->trashDir . '/FixSubtitleFiles/Episode ';
        file_put_contents(PHP_OS_FAMILY === 'Windows' ? rtrim($trashed) : $trashed, 'bytes');

        $source = $this->resolver($this->trashDir)->resolve($this->version(trashedPath: $trashed, filename: 'Episode '));

        self::assertNotNull($source);
        self::assertSame($trashed, $source->path);
        self::assertTrue($source->recorded);
    }

    public function testAGoneRecordedPathFallsBackToSearchingTheTrashDirectoryByName(): void
    {
        $actual = $this->trashDir . '/FixSubtitleFiles/a.mkv';
        file_put_contents($actual, 'bytes');

        // The row points somewhere that no longer holds the file (an old trash tree the
        // user emptied), but a same-named file is still in the configured trash.
        $source = $this->resolver($this->trashDir)
            ->resolve($this->version(trashedPath: $this->tempRoot . '/OldTrash/a.mkv'));

        self::assertNotNull($source);
        self::assertSame($this->unix($actual), $this->unix($source->path));
        self::assertFalse($source->recorded, 'A searched-for match must not be reported as recorded.');
    }

    public function testALegacyRowWithNoRecordedPathIsFoundByItsFilename(): void
    {
        $actual = $this->trashDir . '/FixSubtitleFiles/a.mkv';
        file_put_contents($actual, 'bytes');

        $source = $this->resolver($this->trashDir)->resolve($this->version(trashedPath: null));

        self::assertNotNull($source);
        self::assertSame($this->unix($actual), $this->unix($source->path));
        self::assertFalse($source->recorded);
    }

    public function testALegacyRowPrefersTheBasenameTheRunRecorded(): void
    {
        // The trash path builder uniquifies collisions, so the trashed copy is named
        // "a (1).mkv" while the library file is "a.mkv". Searching for the library name
        // would find the wrong file, or, as here, nothing at all.
        $actual = $this->trashDir . '/FixSubtitleFiles/a (1).mkv';
        file_put_contents($actual, 'bytes');

        $source = $this->resolver($this->trashDir)->resolve($this->version(trashedPath: null), 'a (1).mkv');

        self::assertNotNull($source);
        self::assertSame($this->unix($actual), $this->unix($source->path));
    }

    public function testNothingIsFoundWhenTheTrashDirectoryDoesNotHoldTheFile(): void
    {
        self::assertNull($this->resolver($this->trashDir)->resolve($this->version(trashedPath: null)));
    }

    /**
     * The regression this whole design exists to prevent: the user re-points
     * `trash_dir` at a new folder, the previously-trashed files stay where they are,
     * and a restore must still find them.
     */
    public function testARecordedPathSurvivesTheTrashDirectorySettingBeingRepointed(): void
    {
        $trashed = $this->trashDir . '/FixSubtitleFiles/a.mkv';
        file_put_contents($trashed, 'bytes');

        $newTrashDir = $this->tempRoot . '/TrashV2';
        mkdir($newTrashDir, 0777, true);

        // Config now reports a completely different, empty trash directory.
        $source = $this->resolver($newTrashDir)->resolve($this->version(trashedPath: $trashed));

        self::assertNotNull($source, 'A recorded absolute path must not depend on the trash_dir setting.');
        self::assertSame($trashed, $source->path);
        self::assertTrue($source->recorded);
    }

    /**
     * The durable ledger's read-path contract, stated from this side.
     *
     * Since v71 a `media_file_trash_entries` row survives its copy leaving the trash, and every
     * query that feeds this resolver joins `AND mft.deleted_at IS NULL`. So a removed row
     * arrives here with `trashedPath` null, exactly like a row that never had a copy. That
     * is the whole point of the guard: the resolver must not need to know about the ledger
     * at all, and a marked row must degrade to the legacy basename search rather than
     * resolving a path whose bytes were deleted.
     *
     * The search then misses, because the file really is gone, and the UI correctly reports
     * the copy unavailable.
     */
    public function testARowWhoseLedgerEntryWasMarkedRemovedResolvesLikeOneWithNoPointer(): void
    {
        // The guard hands us null where the removed row's path would have been, and the
        // bytes it named are gone from the trash tree.
        $removedRow = $this->version(trashedPath: null, filename: 'expired.mkv');

        self::assertNull($this->resolver($this->trashDir)->resolve($removedRow));
    }

    public function testALegacyRowIsUnrecoverableOnceTheTrashDirectoryIsRepointed(): void
    {
        // The counterpart to the test above, stated so the degradation is explicit:
        // with nothing recorded, the search has only the new (empty) directory to look
        // in, so the UI must present these as not restorable rather than guess.
        file_put_contents($this->trashDir . '/FixSubtitleFiles/a.mkv', 'bytes');

        $newTrashDir = $this->tempRoot . '/TrashV2';
        mkdir($newTrashDir, 0777, true);

        self::assertNull($this->resolver($newTrashDir)->resolve($this->version(trashedPath: null)));
    }

    // Helpers

    /** Directory iteration returns OS separators; comparisons here are about identity, not slashes. */
    private function unix(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    private function resolver(string $trashDir): TrashSourceResolver
    {
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($trashDir);

        return new TrashSourceResolver(self::createStub(LoggerInterface::class), \Tests\Support\TrashLocationsFactory::forConfig($config));
    }

    private function version(
        int     $id = 1,
        ?string $deletedAt = '2026-07-27 10:00:00',
        ?string $trashedPath = null,
        string  $filename = 'a.mkv',
    ): MediaFile {
        return new MediaFile(
            id           : $id,
            mediaItemId  : 100,
            libraryId    : 1,
            filePath     : '/media/Series/Show/' . $filename,
            filename     : $filename,
            fileExtension: 'mkv',
            fileSize     : 5,
            edgeHash     : null,
            fileMtime    : 0,
            deletedAt    : $deletedAt,
            deletedReason: $deletedAt === null ? null : 'processed',
            createdAt    : '2026-07-01 00:00:00',
            trashedPath  : $trashedPath,
        );
    }
    public function testAnAbsoluteDefaultTrashCompanionResolvesOnlyWithinTrash(): void
    {
        $root = $this->createTemporaryDirectory('restore-default');
        mkdir($root . '/.trash/Task', 0777, true);
        $path = $root . '/.trash/Task/a.srt.trashed';
        file_put_contents($path, 'subtitle');
        $source = $this->resolver('')->resolve($this->version(), $path);
        self::assertNotNull($source);
        self::assertSame($path, $this->unix($source->path));
        self::assertNull($this->resolver('')->resolve($this->version(), $root . '/a.srt'));
    }
}
