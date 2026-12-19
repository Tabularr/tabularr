<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Identity\FilmExtraKeyFollower;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\EdgeHashReader;
use App\Library\Services\LiveFileRegistrar;
use App\Library\Services\ProcessedFileLineageService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaInfo\RecordingMediaInfoHistory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Guards the lineage service's translation of the repository's return shapes into
 * Result success/failure, in particular that the transaction closure's ok=false
 * failure shape is not mistaken for a success, and that a trusted source id is
 * threaded through to the repository.
 */
final class ProcessedFileLineageServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var MediaFileLifecycleRepository&MockObject */ private MediaFileLifecycleRepository $mediaFileRepository;
    /** @var RegenerableFileDataCleaner&Stub */ private RegenerableFileDataCleaner $regenerableCleaner;
    private RecordingMediaInfoHistory $history;

    protected function setUp(): void
    {
        $this->mediaFileRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $this->regenerableCleaner = self::createStub(RegenerableFileDataCleaner::class);
        $this->history = new RecordingMediaInfoHistory();
    }

    private function service(): ProcessedFileLineageService
    {
        return new ProcessedFileLineageService(
            $this->mediaFileRepository,
            self::createStub(LoggerInterface::class),
            $this->regenerableCleaner,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(EdgeHashReader::class),
            self::createStub(FilmExtraKeyFollower::class),
            self::createStub(LiveFileRegistrar::class),
            self::createStub(TitlePathResolver::class),
            $this->history,
            self::identity(),
        );
    }

    /** The lines of added files, none of which this unit gives, so the file goes where the repository puts it. */
    private static function identity(): \App\Library\Identity\MediaIdentityRepository
    {
        $identity = self::createStub(\App\Library\Identity\MediaIdentityRepository::class);
        $identity->method('lineForAddedMediaFile')->willReturn(Result::successWithNullableInt(null));
        $identity->method('lineForAddedSideFile')->willReturn(Result::successWithNullableInt(null));

        return $identity;
    }

    private function tempFile(): string
    {
        $path = $this->createTemporaryDirectory('lineage-new') . '/lineage-new.mkv';
        file_put_contents($path, 'x');
        return $path;
    }

    public function testOkFalseFromRepositoryIsTreatedAsFailure(): void
    {
        $newPath = $this->tempFile();

        try {
            // The transaction closure's insert-prepare failure shape: non-null but ok=false.
            $this->mediaFileRepository->expects($this->once())
                ->method('replaceProcessedFile')
                ->willReturn(['ok' => false, 'error' => 'insert prepare failed']);

            $result = $this->service()->recordProcessedReplacement(
                '/library/Show/Episode.mkv',
                $newPath,
                'processed',
            );

            self::assertTrue($result->isFailure());
            self::assertStringContainsString('insert prepare failed', $result->getMessage());
        } finally {
            @unlink($newPath);
        }
    }

    /** Each new row carries the edge hash read from its file, so a later move outside the app matches it. */
    public function testEveryNewRowCarriesTheEdgeHashReadFromItsFile(): void
    {
        $newPath = $this->tempFile();
        $reader = self::createStub(EdgeHashReader::class);
        $reader->method('forFile')->willReturn("\x00hash");
        $service = new ProcessedFileLineageService(
            $this->mediaFileRepository,
            self::createStub(LoggerInterface::class),
            $this->regenerableCleaner,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $reader,
            self::createStub(FilmExtraKeyFollower::class),
            self::createStub(LiveFileRegistrar::class),
            self::createStub(TitlePathResolver::class),
            $this->history,
            self::identity(),
        );
        $this->mediaFileRepository->expects($this->once())->method('replaceProcessedFile')
            ->with('/library/a.mkv', $newPath, 'processed', self::anything(), "\x00hash", null, null)
            ->willReturn(['old_media_file_id' => 1, 'new_media_file_id' => 2]);
        $this->mediaFileRepository->expects($this->once())->method('registerProducedFile')
            ->with(1, $newPath, self::anything(), "\x00hash")
            ->willReturn(Result::successWithArray(['new_media_file_id' => 3]));
        $this->mediaFileRepository->expects($this->once())->method('recordFileMoved')
            ->with(1, $newPath, self::anything(), self::isInstanceOf(\Closure::class))
            ->willReturn(['ok' => true, 'old_id' => 1, 'new_id' => 4]);

        self::assertTrue($service->recordProcessedReplacement('/library/a.mkv', $newPath, 'processed', purgeOldFile: false)->isSuccess());
        self::assertTrue($service->recordAddedFile(1, $newPath)->isSuccess());
        self::assertTrue($service->recordFileMoved(1, $newPath, false)->isSuccess());
    }

    public function testNullFromRepositoryIsTreatedAsFailure(): void
    {
        $newPath = $this->tempFile();

        try {
            $this->mediaFileRepository->expects($this->once())
                ->method('replaceProcessedFile')
                ->willReturn(null);

            $result = $this->service()->recordProcessedReplacement(
                '/library/Show/Episode.mkv',
                $newPath,
                'processed',
            );

            self::assertTrue($result->isFailure());
        } finally {
            @unlink($newPath);
        }
    }

    public function testSourceIdIsForwardedToRepository(): void
    {
        $newPath = $this->tempFile();

        try {
            $this->regenerableCleaner->method('purgeByMediaFileIds')
                ->willReturn(Result::success());

            $this->mediaFileRepository->expects($this->once())
                ->method('replaceProcessedFile')
                ->with('/library/Show/Episode.mkv', $newPath, 'processed', self::anything(), null, 42)
                ->willReturn(['old_media_file_id' => 42, 'new_media_file_id' => 43]);

            $result = $this->service()->recordProcessedReplacement(
                '/library/Show/Episode.mkv',
                $newPath,
                'processed',
                'processor',
                null,
                42,
            );

            self::assertTrue($result->isSuccess());
        } finally {
            @unlink($newPath);
        }
    }

    /** A nonexistent output never creates a replacement record. */
    public function testMissingProcessedOutputIsRefused(): void
    {
        $path = $this->createTemporaryDirectory('missing-output') . '/missing.mkv';
        $this->mediaFileRepository->expects(self::never())->method('replaceProcessedFile');

        $result = $this->service()->recordProcessedReplacement($path, $path, 'convert');

        self::assertSame([true, ResultSubtype::FileSystemFailure, NameMark::fromStars('*New file* does not exist: ') . PathNormalizer::forDisplay($path)], [
            $result->isFailure(), $result->getSubtype(), $result->getMessage(),
        ]);
    }

    /** A move returns the repository ids, lets an extra's key follow, and purges the retired row only when requested. */
    #[DataProvider('cleanupModes')]
    public function testMoveTranslatesIdsAndControlsCleanup(bool $purge): void
    {
        $path = $this->tempFile();
        $this->mediaFileRepository->expects(self::once())->method('recordFileMoved')
            ->with(41, $path, self::matchesRegularExpression('/^\d{4}-\d{2}-\d{2} /'))
            ->willReturn(['ok' => true, 'old_id' => 41, 'new_id' => 42]);
        $cleaner = $this->createMock(RegenerableFileDataCleaner::class);
        $cleaner->expects($purge ? self::once() : self::never())->method('purgeByMediaFileIds')
            ->with([41])->willReturn(Result::success());
        $logger = self::createStub(LoggerInterface::class);
        $follower = $this->createMock(FilmExtraKeyFollower::class);
        $follower->expects(self::once())->method('follow')->with(42, $path, self::matchesRegularExpression('/^\d{4}-\d{2}-\d{2} /'));
        $service = new ProcessedFileLineageService($this->mediaFileRepository, $logger, $cleaner, new ResultHandler($logger), self::createStub(EdgeHashReader::class), $follower, self::createStub(LiveFileRegistrar::class), self::createStub(TitlePathResolver::class), $this->history, self::createStub(\App\Library\Identity\MediaIdentityRepository::class));

        $result = $service->recordFileMoved(41, $path, $purge);

        self::assertTrue($result->isSuccess());
        self::assertSame(['old_media_file_id' => 41, 'new_media_file_id' => 42], $result->getValue());
        // A move keeps the same bytes, so there is no earlier MediaInfo to keep.
        self::assertSame([], $this->history->kept);
    }

    /**
     * A replacement snapshots the old version's MediaInfo before the purge that deletes it,
     * and still snapshots it when the caller defers the purge to carry side-table rows first.
     */
    #[DataProvider('cleanupModes')]
    public function testAReplacementKeepsTheOldVersionsMediaInfoBeforeItIsPurged(bool $purge): void
    {
        $newPath = $this->tempFile();
        $this->mediaFileRepository->expects(self::once())->method('replaceProcessedFile')
            ->willReturn(['old_media_file_id' => 41, 'new_media_file_id' => 42]);
        $cleaner = $this->createMock(RegenerableFileDataCleaner::class);
        $cleaner->expects($purge ? self::once() : self::never())->method('purgeByMediaFileIds')->with([41])
            ->willReturnCallback(function (): Result {
                $this->history->calls[] = 'purge';
                return Result::successWithArray([]);
            });
        $logger = self::createStub(LoggerInterface::class);
        $service = new ProcessedFileLineageService($this->mediaFileRepository, $logger, $cleaner, new ResultHandler($logger), self::createStub(EdgeHashReader::class), self::createStub(FilmExtraKeyFollower::class), self::createStub(LiveFileRegistrar::class), self::createStub(TitlePathResolver::class), $this->history, self::createStub(\App\Library\Identity\MediaIdentityRepository::class));

        $result = $service->recordProcessedReplacement('/library/Show/Episode.mkv', $newPath, 'processed', purgeOldFile: $purge);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($purge ? ['keep:41', 'purge'] : ['keep:41'], $this->history->calls);
    }

    public function testAFailedReplacementKeepsNothing(): void
    {
        $this->mediaFileRepository->expects(self::once())->method('replaceProcessedFile')->willReturn(null);

        $result = $this->service()->recordProcessedReplacement('/library/Show/Episode.mkv', $this->tempFile(), 'processed');

        self::assertTrue($result->isDatabaseFailure());
        self::assertSame([], $this->history->kept);
    }

    /** @return iterable<string, array{bool}> */
    public static function cleanupModes(): iterable
    {
        yield 'immediate' => [true];
        yield 'deferred' => [false];
    }

    /**
     * Repository failures retain their detail or receive the move fallback message.
     * @param array<string, mixed> $reply
     */
    #[DataProvider('moveFailures')]
    public function testMoveFailureIsTranslated(array $reply, string $message): void
    {
        $this->mediaFileRepository->expects(self::once())->method('recordFileMoved')->willReturn($reply);

        $result = $this->service()->recordFileMoved(41, $this->tempFile());

        self::assertSame([true, ResultSubtype::DatabaseFailure, $message], [
            $result->isFailure(), $result->getSubtype(), $result->getMessage(),
        ]);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function moveFailures(): iterable
    {
        yield 'detail' => [['ok' => false, 'error' => 'write refused'], 'write refused'];
        yield 'fallback' => [[], 'recordFileMoved failed for old_id=41'];
    }

    /** A produced sidecar returns its own id under the supplied source identity. */
    public function testAddedFileReturnsTheProducedIdentity(): void
    {
        $path = $this->tempFile();
        $this->mediaFileRepository->expects(self::once())->method('registerProducedFile')
            ->with(41, $path, self::matchesRegularExpression('/^\d{4}-\d{2}-\d{2} /'))
            ->willReturn(Result::successWithArray(['new_media_file_id' => 42]));

        $result = $this->service()->recordAddedFile(41, $path);

        self::assertTrue($result->isSuccess());
        self::assertSame(['new_media_file_id' => 42], $result->getValue());
    }

    /** A failed sidecar registration propagates the repository failure unchanged. */
    public function testAddedFileFailureIsPropagated(): void
    {
        $failure = Result::databaseFailure('sidecar insert failed');
        $this->mediaFileRepository->expects(self::once())->method('registerProducedFile')->willReturn($failure);

        $result = $this->service()->recordAddedFile(41, $this->tempFile());

        self::assertSame([true, $failure], [$result->isFailure(), $result]);
    }
}
