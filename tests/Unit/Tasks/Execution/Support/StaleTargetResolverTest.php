<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileRepository;
use App\Tasks\Execution\Support\StaleTargetResolver;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

#[AllowMockObjectsWithoutExpectations]
final class StaleTargetResolverTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    use CreatesTemporaryDirectories;

    private string $tempDir;
    private MediaFileRepository&MockObject $mediaFiles;
    private MediaFileEventRepository&Stub $events;
    private TaskQueueRepository&Stub $jobs;
    private StaleTargetResolver $resolver;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('stale');

        $this->mediaFiles = $this->createMock(MediaFileRepository::class);
        $this->events = self::createStub(MediaFileEventRepository::class);
        $this->jobs = self::createStub(TaskQueueRepository::class);
        // No queue contention unless a test overrides it.
        $this->jobs->method('hasActiveJobForPath')->willReturn(Result::successWithBool(false, '', LogLevel::Debug));

        $this->resolver = new StaleTargetResolver(
            $this->mediaFiles,
            $this->events,
            $this->jobs,
            self::noRenamedFolder(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );
    }

    /** A failed exclusivity check preserves the original target and logs the refusal. */
    public function testQueueLookupFailureKeepsOriginalTarget(): void
    {
        $missing = $this->tempDir . '/old.mkv';
        $live = $this->makeFile('live.mkv');
        $this->mediaFiles->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 5]));
        $this->mediaFiles->method('findLiveFilesByMediaItemId')->willReturn([['id' => 2, 'file_path' => $live]]);
        $this->events->method('findForwardReplacement')->willReturn(Result::successWithNullableInt(null));
        $jobs = self::createStub(TaskQueueRepository::class);
        $failure = Result::databaseFailure('Queue lookup unavailable.');
        $jobs->method('hasActiveJobForPath')->willReturn($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::stringContains('Queue lookup failed'),
            'StaleTargetResolver',
        );
        $logger->expects(self::never())->method('info');
        // The handler is handed each read on the way, and the queue's failure is the one it must get.
        $logged = [];
        $handler = self::createStub(ResultHandler::class);
        $handler->method('log')->willReturnCallback(static function (Result $result) use (&$logged): void {
            $logged[] = $result;
        });
        $resolver = new StaleTargetResolver($this->mediaFiles, $this->events, $jobs, self::noRenamedFolder(), $logger, $handler);

        self::assertSame([$missing], $resolver->resolve([$missing], 'task', 42));
        self::assertSame([$failure], array_values(array_filter($logged, static fn(Result $result): bool => $result->isFailure())));
    }

    /** A replacement the database did not answer about is logged, and the target keeps its path. */
    public function testAReplacementReadThatFailsIsLoggedAndKeepsTheTarget(): void
    {
        $missing = $this->tempDir . '/file.mkv';
        $failure = Result::databaseFailure('The events could not be read.');
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 5]));
        $mediaFiles->method('findLiveFilesByMediaItemId')->willReturn([]);
        $events = self::createStub(MediaFileEventRepository::class);
        $events->method('findForwardReplacement')->willReturn($failure);
        $logged = [];
        $handler = self::createStub(ResultHandler::class);
        $handler->method('log')->willReturnCallback(static function (Result $result) use (&$logged): void {
            $logged[] = $result;
        });
        $resolver = new StaleTargetResolver($mediaFiles, $events, $this->jobs, self::noRenamedFolder(), self::createStub(LoggerInterface::class), $handler);

        self::assertSame(
            [[$missing], [$failure]],
            [$resolver->resolve([$missing], 'task', 42), array_values(array_filter($logged, static fn(Result $result): bool => $result->isFailure()))],
        );
    }

    /**
     * A record of the missing target that the database did not answer about is logged, and the
     * target keeps its path, because no other file can be named for it without the record.
     */
    public function testAnIdentityReadThatFailsIsLoggedAndKeepsTheTarget(): void
    {
        $missing = $this->tempDir . '/file.mkv';
        $failure = FileRowLookup::failed();
        $mediaFiles = $this->createMock(MediaFileRepository::class);
        $mediaFiles->method('findMediaFileIdentityByPath')->willReturn($failure);
        $mediaFiles->expects(self::never())->method('findLiveFilesByMediaItemId');
        $logged = [];
        $handler = self::createStub(ResultHandler::class);
        $handler->method('log')->willReturnCallback(static function (Result $result) use (&$logged): void {
            $logged[] = $result;
        });
        $resolver = new StaleTargetResolver($mediaFiles, self::createStub(MediaFileEventRepository::class), $this->jobs, self::noRenamedFolder(), self::createStub(LoggerInterface::class), $handler);

        self::assertSame([[$missing], [$failure]], [$resolver->resolve([$missing], 'task', 42), $logged]);
    }

    /** A Title History in which no title folder was ever renamed. */
    private static function noRenamedFolder(): \App\Library\TitleHistory\TitleHistoryRepository
    {
        $history = self::createStub(\App\Library\TitleHistory\TitleHistoryRepository::class);
        $history->method('foldersNow')->willReturn(Result::successWithArray([]));

        return $history;
    }

    private function makeFile(string $name): string
    {
        $path = $this->tempDir . '/' . $name;
        file_put_contents($path, 'x');
        return $path;
    }

    private function resolveOne(string $path): string
    {
        return $this->resolver->resolve([$path], TaskKeys::of(RemoveNonEnglishSubtitles::class), 42)[0];
    }


    // Pass-through: existing files and directories are never re-resolved.


    public function testExistingFileIsPassedThroughUntouched(): void
    {
        $existing = $this->makeFile('present.mkv');
        // No identity lookup should even happen for a present file.
        $this->mediaFiles->expects($this->never())->method('findMediaFileIdentityByPath');

        $this->assertSame($existing, $this->resolveOne($existing));
    }

    public function testDirectoryIsPassedThroughUntouched(): void
    {
        $this->mediaFiles->expects($this->never())->method('findMediaFileIdentityByPath');
        $this->assertSame($this->tempDir, $this->resolveOne($this->tempDir));
    }


    // Rule 1. No DB identity for the missing path ⇒ give up (unchanged).


    public function testMissingPathWithNoIdentityIsLeftUnchanged(): void
    {
        $missing = $this->tempDir . '/never-seen.mkv';
        $this->mediaFiles->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(null));

        $this->assertSame($missing, $this->resolveOne($missing));
    }


    // Rule 2. Event chain resolves to a live on-disk file.


    public function testEventChainResolvesToRenamedFile(): void
    {
        $missing = $this->tempDir . '/file.mkv';                // task 1 renamed this away
        $renamed = $this->makeFile('file [CMv1].mkv');          // to this (exists on disk)

        $this->mediaFiles->expects($this->atLeastOnce())->method('findMediaFileIdentityByPath')
            ->with($missing)->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 5]));
        // 1 to 2, then no further hop.
        $this->events->method('findForwardReplacement')
            ->willReturnCallback(static fn(int $id): Result => Result::successWithNullableInt($id === 1 ? 2 : null));
        $this->mediaFiles->expects($this->atLeastOnce())->method('findMediaFileById')
            ->with(2)->willReturn(Result::successWithArray(['id' => 2, 'media_item_id' => 5, 'file_path' => $renamed, 'deleted_at' => null]));

        $this->assertSame($renamed, $this->resolveOne($missing));
    }

    /**
     * The file a chain ends at that the database does not answer about keeps the target, because
     * the per-item fallback would otherwise take the item's one live file, which need not be the
     * file the chain names.
     */
    public function testAChainEndTheDatabaseDoesNotAnswerAboutKeepsTheTarget(): void
    {
        $missing = $this->tempDir . '/file.mkv';
        $this->makeFile('another-version.mkv');
        $this->mediaFiles->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 5]));
        $this->events->method('findForwardReplacement')
            ->willReturnCallback(static fn(int $id): Result => Result::successWithNullableInt($id === 1 ? 2 : null));
        $this->mediaFiles->expects($this->atLeastOnce())->method('findMediaFileById')->with(2)->willReturn(FileRowLookup::failed());
        $this->mediaFiles->method('findLiveFilesByMediaItemId')->willReturn([['id' => 9, 'file_path' => $this->tempDir . '/another-version.mkv']]);

        $this->assertSame($missing, $this->resolveOne($missing));
    }

    /**
     * A replacement read the database does not answer part of the way along the chain keeps the
     * target, rather than resolve it to the file the chain had reached.
     */
    public function testAReplacementReadThatFailsAlongTheChainKeepsTheTarget(): void
    {
        $missing = $this->tempDir . '/file.mkv';
        $halfway = $this->makeFile('file.renamed-once.mkv');
        $this->mediaFiles->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 5]));
        $this->events->method('findForwardReplacement')
            ->willReturnCallback(static fn(int $id): Result => $id === 1 ? Result::successWithNullableInt(2) : FileRowLookup::failed());
        $this->mediaFiles->method('findMediaFileById')->willReturn(FileRowLookup::found(['id' => 2, 'media_item_id' => 5, 'file_path' => $halfway, 'deleted_at' => null]));
        $this->mediaFiles->method('findLiveFilesByMediaItemId')->willReturn([]);

        $this->assertSame($missing, $this->resolveOne($missing));
    }

    public function testEventChainToSoftDeletedRowFallsThrough(): void
    {
        $missing = $this->tempDir . '/file.mkv';
        $liveOnDisk = $this->makeFile('file.current.mkv');

        $this->mediaFiles->method('findMediaFileIdentityByPath')
            ->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 5]));
        $this->events->method('findForwardReplacement')
            ->willReturnCallback(static fn(int $id): Result => Result::successWithNullableInt($id === 1 ? 2 : null));
        // Chain end is soft-deleted to rule 2 fails, fall through to rule 3.
        $this->mediaFiles->expects($this->atLeastOnce())->method('findMediaFileById')
            ->with(2)->willReturn(Result::successWithArray(['id' => 2, 'media_item_id' => 5, 'file_path' => $this->tempDir . '/gone.mkv', 'deleted_at' => '2026-07-06 00:00:00']));
        $this->mediaFiles->expects($this->atLeastOnce())->method('findLiveFilesByMediaItemId')
            ->with(5)->willReturn([['id' => 9, 'file_path' => $liveOnDisk]]);

        $this->assertSame($liveOnDisk, $this->resolveOne($missing));
    }

    public function testEventChainLoopIsGuardedThenFallsThrough(): void
    {
        $missing = $this->tempDir . '/file.mkv';
        $liveOnDisk = $this->makeFile('file.only.mkv');

        $this->mediaFiles->method('findMediaFileIdentityByPath')
            ->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 5]));
        // 1 to 2 to 1 to … loop. The visited-set guard must abandon the chain.
        $this->events->method('findForwardReplacement')
            ->willReturnCallback(static fn(int $id): Result => Result::successWithNullableInt($id === 1 ? 2 : 1));
        $this->mediaFiles->expects($this->atLeastOnce())->method('findLiveFilesByMediaItemId')
            ->with(5)->willReturn([['id' => 9, 'file_path' => $liveOnDisk]]);

        // Falls through to rule 3 which finds the single live file.
        $this->assertSame($liveOnDisk, $this->resolveOne($missing));
    }


    // Rule 3. Per-item fallback requires exactly one live on-disk candidate.


    public function testMediaItemFallbackResolvesSingleOnDiskFile(): void
    {
        $missing = $this->tempDir . '/file.mkv';
        $live = $this->makeFile('file.live.mkv');

        $this->mediaFiles->method('findMediaFileIdentityByPath')
            ->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 7]));
        $this->events->method('findForwardReplacement')->willReturn(Result::successWithNullableInt(null));
        $this->mediaFiles->expects($this->atLeastOnce())->method('findLiveFilesByMediaItemId')
            ->with(7)->willReturn([['id' => 9, 'file_path' => $live]]);

        $this->assertSame($live, $this->resolveOne($missing));
    }

    public function testMediaItemFallbackGivesUpWhenAmbiguous(): void
    {
        $missing = $this->tempDir . '/file.mkv';
        $liveA = $this->makeFile('file.1080p.mkv');
        $liveB = $this->makeFile('file.720p.mkv');

        $this->mediaFiles->method('findMediaFileIdentityByPath')
            ->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 7]));
        $this->events->method('findForwardReplacement')->willReturn(Result::successWithNullableInt(null));
        // Two live on-disk candidates to ambiguous to give up (never guess).
        $this->mediaFiles->expects($this->atLeastOnce())->method('findLiveFilesByMediaItemId')
            ->with(7)->willReturn([['id' => 9, 'file_path' => $liveA], ['id' => 10, 'file_path' => $liveB]]);

        $this->assertSame($missing, $this->resolveOne($missing));
    }

    public function testMediaItemFallbackGivesUpWhenNoneOnDisk(): void
    {
        $missing = $this->tempDir . '/file.mkv';

        $this->mediaFiles->method('findMediaFileIdentityByPath')
            ->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 7]));
        $this->events->method('findForwardReplacement')->willReturn(Result::successWithNullableInt(null));
        $this->mediaFiles->expects($this->atLeastOnce())->method('findLiveFilesByMediaItemId')
            ->with(7)->willReturn([['id' => 9, 'file_path' => $this->tempDir . '/not-there.mkv']]);

        $this->assertSame($missing, $this->resolveOne($missing));
    }


    // Queue exclusivity. A running job already holding the resolved path.


    public function testResolvedPathHeldByRunningJobIsNotSubstituted(): void
    {
        $missing = $this->tempDir . '/file.mkv';
        $renamed = $this->makeFile('file [CMv1].mkv');

        $this->mediaFiles->method('findMediaFileIdentityByPath')
            ->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 5]));
        $this->events->method('findForwardReplacement')
            ->willReturnCallback(static fn(int $id): Result => Result::successWithNullableInt($id === 1 ? 2 : null));
        $this->mediaFiles->expects($this->atLeastOnce())->method('findMediaFileById')
            ->with(2)->willReturn(Result::successWithArray(['id' => 2, 'media_item_id' => 5, 'file_path' => $renamed, 'deleted_at' => null]));

        // Another running job holds the resolved path to leave the original (skip),
        // never double-process the same new file concurrently.
        $jobs = self::createStub(TaskQueueRepository::class);
        $jobs->method('hasActiveJobForPath')->willReturn(Result::successWithBool(true, '', LogLevel::Debug));
        $logger = new \Tests\Support\Logging\SpyLogger();
        $resolver = new StaleTargetResolver(
            $this->mediaFiles,
            $this->events,
            $jobs,
            self::noRenamedFolder(),
            $logger,
            self::createStub(ResultHandler::class),
        );

        $this->assertSame($missing, $resolver->resolve([$missing], TaskKeys::of(RemoveNonEnglishSubtitles::class), 42)[0]);
        $this->assertNormalLog($logger, 'Another running task holds the replacement file, so the original target is kept for skipping.');
        self::assertContains('Replacement held: ' . PathNormalizer::forDisplay($missing) . ' to ' . PathNormalizer::forDisplay($renamed) . '.', $logger->messagesAt(LogLevel::Debug));
    }

    public function testMultipleTargetsAndEmptyTargetsKeepTheirOrder(): void
    {
        $a = $this->makeFile('a.mkv');
        $b = $this->makeFile('b.mkv');
        $this->mediaFiles->expects($this->never())->method('findMediaFileIdentityByPath');

        self::assertSame(['', $a, $b], $this->resolver->resolve(['', $a, $b], 'task', 42));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('chainLengths')]
    public function testChainHopLimit(int $hops, bool $resolves): void
    {
        $missing = $this->tempDir . '/missing.mkv';
        $live = $this->makeFile('live.mkv');
        $this->mediaFiles->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 5]));
        $this->events->method('findForwardReplacement')->willReturnCallback(
            static fn(int $id): Result => Result::successWithNullableInt($id <= $hops ? $id + 1 : null),
        );
        $this->mediaFiles->method('findMediaFileById')->willReturn(Result::successWithArray(['id' => $hops + 1, 'file_path' => $live, 'deleted_at' => null]));
        $this->mediaFiles->method('findLiveFilesByMediaItemId')->willReturn([]);

        self::assertSame($resolves ? $live : $missing, $this->resolveOne($missing));
    }

    /** @return iterable<string, array{int, bool}> */
    public static function chainLengths(): iterable
    {
        yield 'limit' => [10, true];
        yield 'one past limit' => [11, false];
        yield 'two past limit' => [12, false];
    }

    public function testDeletedChainEndpointIsRefusedEvenWhenItsFileExists(): void
    {
        $missing = $this->tempDir . '/missing.mkv';
        $live = $this->makeFile('deleted.mkv');
        $this->mediaFiles->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 5]));
        $this->events->method('findForwardReplacement')->willReturnCallback(static fn(int $id): Result => Result::successWithNullableInt($id === 1 ? 2 : null));
        $this->mediaFiles->method('findMediaFileById')->willReturn(Result::successWithArray(['id' => 2, 'file_path' => $live, 'deleted_at' => '2026-10-09 00:00:00']));
        $this->mediaFiles->method('findLiveFilesByMediaItemId')->willReturn([]);

        self::assertSame($missing, $this->resolveOne($missing));
    }

    public function testQueueLookupUsesTheResolvedPathTaskAndExcludedJob(): void
    {
        $missing = $this->tempDir . '/missing.mkv';
        $live = $this->makeFile('live.mkv');
        $this->mediaFiles->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 5]));
        $this->events->method('findForwardReplacement')->willReturn(Result::successWithNullableInt(null));
        $this->mediaFiles->method('findLiveFilesByMediaItemId')->willReturn([['id' => 2, 'file_path' => $live], ['id' => 3, 'file_path' => $live]]);
        $jobs = $this->createMock(TaskQueueRepository::class);
        $jobs->expects($this->once())->method('hasActiveJobForPath')
            ->with($live, ['task'], [42], true, false, true)
            ->willReturn(Result::successWithBool(false));
        $resolver = new StaleTargetResolver($this->mediaFiles, $this->events, $jobs, self::noRenamedFolder(), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));

        self::assertSame([$live], $resolver->resolve([$missing], 'task', 42));
    }

    /**
     * A video and its subtitles share one item, so the video is no new version of a subtitle that is
     * gone. Move to Trash on that subtitle would otherwise take the video.
     */
    public function testAVideoNeverStandsInForASubtitleThatIsGone(): void
    {
        $missing = $this->tempDir . '/episode.en.srt';
        $video = $this->makeFile('episode.mkv');
        $this->mediaFiles->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 5, 'deleted_at' => '2026-12-15 10:00:00', 'deleted_reason' => 'missing']));
        $this->events->method('findForwardReplacement')->willReturn(Result::successWithNullableInt(null));
        $this->mediaFiles->method('findLiveFilesByMediaItemId')->willReturn([['id' => 2, 'file_path' => $video]]);

        self::assertSame($missing, $this->resolveOne($missing));
    }

    /** Two versions of an episode can stand side by side, and the one that stayed is not the one that left. */
    public function testAVersionThatWasThereBeforeNeverStandsInForTheOneThatIsGone(): void
    {
        $missing = $this->tempDir . '/episode 1080p.mkv';
        $other = $this->makeFile('episode 2160p.mkv');
        $this->mediaFiles->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 5, 'deleted_at' => '2026-12-15 10:00:00', 'deleted_reason' => 'missing']));
        $this->events->method('findForwardReplacement')->willReturn(Result::successWithNullableInt(null));
        $found = '2026-11-01 10:00:00';
        $this->mediaFiles->method('findLiveFilesByMediaItemId')->willReturnCallback(static function () use ($other, &$found): array {
            return [['id' => 2, 'file_path' => $other, 'created_at' => $found]];
        });

        self::assertSame($missing, $this->resolveOne($missing));
        $found = '2026-12-15 09:59:00';
        self::assertSame($other, $this->resolveOne($missing), 'An upgrade is found as the old file leaves.');
    }

    /** Of several files of one item, the one with the content of the file that moved is that file. */
    public function testTheFileWithTheSameContentIsTheOneThatMoved(): void
    {
        $missing = $this->tempDir . '/old/episode.mkv';
        $moved = $this->makeFile('moved.mkv');
        $other = $this->makeFile('other.mkv');
        $this->mediaFiles->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 5, 'deleted_at' => '2026-12-15 10:00:00', 'deleted_reason' => 'moved', 'edge_hash' => 'abc', 'file_size' => 9]));
        $this->events->method('findForwardReplacement')->willReturn(Result::successWithNullableInt(null));
        $this->mediaFiles->method('findLiveFilesByMediaItemId')->willReturn([
            ['id' => 3, 'file_path' => $other, 'edge_hash' => 'abc', 'file_size' => 8],
            ['id' => 2, 'file_path' => $moved, 'edge_hash' => 'abc', 'file_size' => 9],
        ]);

        self::assertSame($moved, $this->resolveOne($missing));
    }

    /** A file a person trashed stays in the trash, whatever other file its episode has. */
    #[\PHPUnit\Framework\Attributes\TestWith(['trashed'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['folder_trashed'])]
    public function testATrashedFileIsNotFollowedToAnotherFile(string $reason): void
    {
        $missing = $this->tempDir . '/episode.mkv';
        $other = $this->makeFile('episode again.mkv');
        $this->mediaFiles->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 5, 'deleted_at' => '2026-12-15 10:00:00', 'deleted_reason' => $reason]));
        $this->events->method('findForwardReplacement')->willReturn(Result::successWithNullableInt(null));
        $this->mediaFiles->method('findLiveFilesByMediaItemId')->willReturn([['id' => 2, 'file_path' => $other]]);

        self::assertSame($missing, $this->resolveOne($missing));
    }

    /** Move to Trash and Delete Title take the file they were given and never the one that replaced it. */
    public function testATaskThatRemovesFilesFollowsAFileOnlyByItsContent(): void
    {
        $missing = $this->tempDir . '/episode.mkv';
        $now = $this->makeFile('episode now.mkv');
        $this->mediaFiles->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 1, 'media_item_id' => 5, 'deleted_at' => '2026-12-15 10:00:00', 'deleted_reason' => 'processed', 'edge_hash' => 'old', 'file_size' => 9]));
        $this->events->method('findForwardReplacement')->willReturnCallback(static fn(int $id): Result => Result::successWithNullableInt($id === 1 ? 2 : null));
        $hash = 'new';
        $this->mediaFiles->method('findMediaFileById')->willReturnCallback(static function () use ($now, &$hash): Result {
            return Result::successWithArray(['id' => 2, 'media_item_id' => 5, 'file_path' => $now, 'deleted_at' => null, 'edge_hash' => $hash, 'file_size' => 9]);
        });

        self::assertSame([$missing], $this->resolver->resolve([$missing], 'task', 42, true));
        self::assertSame([$now], $this->resolver->resolve([$missing], 'task', 42), 'Any other task works on the new version.');
        $hash = 'old';
        self::assertSame([$now], $this->resolver->resolve([$missing], 'task', 42, true), 'A renamed file is the same file.');
    }

    /**
     * The rename of a title folder moves the rows in place, so nothing is left at the old path. The
     * Title History knows the title's folder before, for a file and for the folder itself, as a
     * retry of a run names them.
     */
    public function testATargetUnderARenamedTitleFolderIsFoundAtTheTitlesFolderNow(): void
    {
        $this->makeFile('Show {tvdb-5}.txt');
        mkdir($this->tempDir . '/Show {tvdb-5}/Season 01', 0777, true);
        touch($this->tempDir . '/Show {tvdb-5}/Season 01/e1.mkv');
        $root = \App\Core\Utils\PathNormalizer::normalize($this->tempDir);
        $this->mediaFiles->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(null));
        $history = $this->createMock(\App\Library\TitleHistory\TitleHistoryRepository::class);
        $history->method('foldersNow')->willReturnCallback(static fn(array $folders): Result => Result::successWithArray(in_array($root . '/Show (2020)', $folders, true) ? [$root . '/Show (2020)' => $root . '/Show {tvdb-5}'] : []));
        $resolver = new StaleTargetResolver($this->mediaFiles, $this->events, $this->jobs, $history, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));

        self::assertSame(
            [$root . '/Show {tvdb-5}/Season 01/e1.mkv', $root . '/Show (2020)/Season 01/e2.mkv', $root . '/Show {tvdb-5}', $root . '/Other/e1.mkv'],
            $resolver->resolve([$root . '/Show (2020)/Season 01/e1.mkv', $root . '/Show (2020)/Season 01/e2.mkv', $root . '/Show (2020)', $root . '/Other/e1.mkv'], 'task', 42),
        );
    }
}
