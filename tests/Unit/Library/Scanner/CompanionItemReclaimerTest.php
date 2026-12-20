<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Scanner\CompanionItemReclaimer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Reclaim gives the side files of changed titles the lines a find-only placement names. */
final class CompanionItemReclaimerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private MediaFileRepository&MockObject $files;
    private MediaFileLifecycleRepository&MockObject $lifecycle;
    private MediaIdentityRepository&MockObject $identities;
    private MediaItemIdentityResolver&MockObject $resolver;
    private LoggerInterface&Stub $logger;

    protected function setUp(): void
    {
        $this->files = $this->createMock(MediaFileRepository::class);
        $this->lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $this->identities = $this->createMock(MediaIdentityRepository::class);
        $this->resolver = $this->createMock(MediaItemIdentityResolver::class);
        $this->logger = self::createStub(LoggerInterface::class);
    }

    public function testAnEmptyLedgerIssuesNoReadOrWrite(): void
    {
        $this->identities->expects(self::never())->method('findTitleIdentitiesByPaths');
        $this->files->expects(self::never())->method('findLiveSideFilesWithoutVideo');
        $this->resolver->expects(self::never())->method('placeSideFile');
        $this->lifecycle->expects(self::never())->method('relinkMediaFileItem');

        self::assertSame(0, $this->reclaimer()->reclaim([])->getValue());
    }

    public function testAnIdentityReadFailureIsReturnedWithoutAnyWrite(): void
    {
        $this->identities->expects(self::once())->method('findTitleIdentitiesByPaths')
            ->with(['/changed'])->willReturn(Result::databaseFailure('identity read failed'));
        $this->files->expects(self::never())->method('findLiveSideFilesWithoutVideo');
        $this->resolver->expects(self::never())->method('placeSideFile');
        $this->lifecycle->expects(self::never())->method('relinkMediaFileItem');

        $result = $this->reclaimer()->reclaim(['/changed']);

        self::assertTrue($result->isFailure());
        self::assertSame('identity read failed', $result->getMessage());
    }

    #[DataProvider('foundItems')]
    public function testOnlyADifferentLineReceivesTheSideFile(?int $itemId): void
    {
        $path = $this->createTemporaryDirectory('reclaim') . '/Show.S01E01.srt';
        $this->identities->expects(self::once())->method('findTitleIdentitiesByPaths')
            ->with(['/changed'])->willReturn(Result::successWithArray(['/changed' => ['id' => 3, 'music' => false]]));
        $this->files->expects(self::once())->method('findLiveSideFilesWithoutVideo')->with([3], self::anything())
            ->willReturn(Result::successWithArray([3 => [['id' => 7, 'file_path' => $path, 'media_item_id' => 4]]]));
        $this->resolver->expects(self::once())->method('placeSideFile')
            ->with(3, 7, 4, $path, '/changed', self::anything())->willReturn(Result::successWithNullableInt($itemId));
        $moves = $itemId !== null && $itemId !== 4;
        $this->lifecycle->expects($moves ? self::once() : self::never())->method('relinkMediaFileItem')
            ->with(7, $itemId)->willReturn(Result::successWithInt(1));

        self::assertSame($itemId !== null ? 1 : 0, $this->reclaimer()->reclaim(['/changed'])->getValue(), 'A line placed in place is counted too.');
    }

    /** @return iterable<string, array{?int}> */
    public static function foundItems(): iterable
    {
        yield 'different item' => [5];
        yield 'nothing found' => [null];
        yield 'already linked item' => [4];
    }

    /** A film extra's subtitle walked before the extra takes the line placement gives it. */
    public function testAnExtrasSideFileTakesItsLine(): void
    {
        $title = $this->createTemporaryDirectory('reclaim');
        $path = $title . '/Trailers/Teaser.en.srt';
        $this->identities->expects(self::once())->method('findTitleIdentitiesByPaths')
            ->willReturn(Result::successWithArray([$title => ['id' => 3, 'music' => false]]));
        $this->files->expects(self::once())->method('findLiveSideFilesWithoutVideo')
            ->willReturn(Result::successWithArray([3 => [['id' => 7, 'file_path' => $path, 'media_item_id' => 4]]]));
        $this->resolver->expects(self::once())->method('placeSideFile')
            ->with(3, 7, 4, $path, $title, self::anything())->willReturn(Result::successWithNullableInt(6));
        $this->lifecycle->expects(self::once())->method('relinkMediaFileItem')
            ->with(7, 6)->willReturn(Result::successWithInt(1));

        self::assertSame(1, $this->reclaimer()->reclaim([$title])->getValue());
    }

    /** Side files that find nothing do not stop later candidates in the same title. */
    public function testEarlierUnplacedSideFilesDoNotHideLaterOnes(): void
    {
        $root = $this->createTemporaryDirectory('reclaim');
        $this->identities->expects(self::once())->method('findTitleIdentitiesByPaths')
            ->with([$root])->willReturn(Result::successWithArray([$root => ['id' => 1, 'music' => false]]));
        $this->files->expects(self::once())->method('findLiveSideFilesWithoutVideo')->with([1], self::anything())
            ->willReturn(Result::successWithArray([1 => [
                ['id' => 7, 'file_path' => $root . '/unresolved.srt', 'media_item_id' => 4],
                ['id' => 8, 'file_path' => $root . '/poster.png', 'media_item_id' => 4],
                ['id' => 9, 'file_path' => $root . '/episode.srt', 'media_item_id' => 4],
            ]]));
        $this->resolver->expects(self::exactly(3))->method('placeSideFile')->willReturn(Result::successWithNullableInt(null), Result::successWithNullableInt(null), Result::successWithNullableInt(1));
        $this->lifecycle->expects(self::once())->method('relinkMediaFileItem')
            ->with(9, 1)->willReturn(Result::successWithInt(1));

        self::assertSame(1, $this->reclaimer()->reclaim([$root])->getValue());
    }

    /** One read covers every changed title, and a rolled-back ledger entry is not asked for. */
    public function testOneReadCoversEveryChangedTitle(): void
    {
        $path = $this->createTemporaryDirectory('reclaim') . '/Show.S01E01.srt';
        $this->identities->expects(self::once())->method('findTitleIdentitiesByPaths')
            ->with(['/one', '/two', '/three'])->willReturn(Result::successWithArray([
                '/rolled-back' => ['id' => 0, 'music' => false],
                '/one' => ['id' => 3, 'music' => false],
                '/two' => ['id' => 8, 'music' => false],
                '/three' => ['id' => 9, 'music' => false],
            ]));
        $this->files->expects(self::once())->method('findLiveSideFilesWithoutVideo')->with([3, 8, 9], self::anything())
            ->willReturn(Result::successWithArray([
                3 => [['id' => 30, 'file_path' => $path, 'media_item_id' => 4]],
                8 => [['id' => 80, 'file_path' => $path, 'media_item_id' => 4]],
            ]));
        $this->resolver->expects(self::exactly(2))->method('placeSideFile')
            ->willReturnCallback(static function (int $titleId, int $fileId, int $lineId, string $file, string $titlePath): Result {
                self::assertSame($titleId === 3 ? '/one' : '/two', $titlePath);

                return Result::successWithNullableInt(5);
            });
        $this->lifecycle->expects(self::exactly(2))->method('relinkMediaFileItem')->willReturn(Result::successWithInt(1));

        self::assertSame(2, $this->reclaimer()->reclaim(['/one', '/two', '/three'])->getValue());
    }

    public function testACandidateReadFailureIsReturnedWithoutAnyWrite(): void
    {
        $this->identities->expects(self::once())->method('findTitleIdentitiesByPaths')->willReturn(Result::successWithArray(['/one' => ['id' => 3, 'music' => false]]));
        $this->files->expects(self::once())->method('findLiveSideFilesWithoutVideo')->willReturn(Result::databaseFailure('candidate read failed'));
        $this->resolver->expects(self::never())->method('placeSideFile');
        $this->lifecycle->expects(self::never())->method('relinkMediaFileItem');

        $result = $this->reclaimer()->reclaim(['/one']);

        self::assertTrue($result->isFailure());
        self::assertSame('candidate read failed', $result->getMessage());
    }

    /** A title whose relink fails does not stop the titles after it. */
    public function testLaterTitlesAreReclaimedAfterAnEarlierRelinkFails(): void
    {
        $path = $this->createTemporaryDirectory('reclaim') . '/Show.S01E01.srt';
        $this->identities->expects(self::once())->method('findTitleIdentitiesByPaths')->willReturn(Result::successWithArray([
            '/one' => ['id' => 3, 'music' => false],
            '/two' => ['id' => 8, 'music' => false],
        ]));
        $this->files->expects(self::once())->method('findLiveSideFilesWithoutVideo')->willReturn(Result::successWithArray([
            3 => [['id' => 3, 'file_path' => $path, 'media_item_id' => 4]],
            8 => [['id' => 8, 'file_path' => $path, 'media_item_id' => 4]],
        ]));
        $this->resolver->expects(self::exactly(2))->method('placeSideFile')->willReturn(Result::successWithNullableInt(5));
        $this->lifecycle->expects(self::exactly(2))->method('relinkMediaFileItem')
            ->willReturnCallback(static fn(int $fileId): Result => $fileId === 3
                ? Result::databaseFailure('relink failed') : Result::successWithInt(1));

        self::assertSame(1, $this->reclaimer()->reclaim(['/one', '/two'])->getValue());
    }

    /** The pass counts the changed titles it checked, which on a first scan is every title. */
    public function testThePassCountsTheTitlesItChecked(): void
    {
        $this->identities->expects(self::once())->method('findTitleIdentitiesByPaths')->willReturn(Result::successWithArray([
            '/rolled-back' => ['id' => 0, 'music' => false],
            '/one' => ['id' => 3, 'music' => false],
        ]));
        $this->files->expects(self::once())->method('findLiveSideFilesWithoutVideo')->willReturn(Result::successWithArray([]));
        $this->resolver->expects(self::never())->method('placeSideFile');
        $this->lifecycle->expects(self::never())->method('relinkMediaFileItem');
        $progress = new \Tests\Support\RecordingWorkProgress();

        $this->reclaimer()->reclaim(['/rolled-back', '/one'], $progress)->log(new \App\Core\Utils\ResultHandler($this->logger), __METHOD__);

        self::assertSame([[0, 1], [1, 1]], $progress->counts);
    }

    /** Builds the real reclaimer over observed repository boundaries. */
    private function reclaimer(): CompanionItemReclaimer
    {
        return new CompanionItemReclaimer($this->files, $this->lifecycle, $this->identities, $this->resolver, $this->logger, new \Tests\Support\Identity\CueSheetsReadNothing());
    }
}
