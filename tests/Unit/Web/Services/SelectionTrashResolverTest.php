<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\UntrackedFileCounter;
use App\Web\Http\Request;
use App\Web\Services\MediaTableService;
use App\Web\Services\SelectionHash;
use App\Web\Services\SelectionTrashResolver;
use PHPUnit\Framework\TestCase;

/** The preview resolves live ids before dividing shown from hidden. */
final class SelectionTrashResolverTest extends TestCase
{
    public function testShownIsAnIntersectionAndHiddenSampleIsRelativeSortedAndCapped(): void
    {
        $browser = $this->createStub(MediaTableService::class);
        $browser->method('fetchSelectionIds')->willReturn(Result::successWithArray([1, 99]));
        $scope = $this->createStub(MediaFileScopeRepository::class);
        $scope->method('streamLiveFilesByIds')->willReturnCallback(static function (array $ids, callable $onFile): bool {
            $onFile(20, '/other/Explicit.mkv');
            return true;
        });
        $scope->method('streamLiveFilesByFolderPaths')->willReturnCallback(static function (array $folders, callable $onFile): bool {
            for ($id = 1; $id <= 14; $id++) {
                $onFile($id, '/show/Season/E' . sprintf('%02d', $id) . '.mkv');
            }
            return true;
        });
        $counter = new UntrackedFileCounter(
            $scope,
            $this->createStub(UnreachableRootGuard::class),
            $this->createStub(MonotonicClock::class),
            $this->createStub(\App\Config\Registry\LibraryRegistry::class),
        );
        $resolver = new SelectionTrashResolver($browser, $scope, $counter, $this->createStub(ResultHandler::class));

        $result = $resolver->resolve(new Request('POST', '/selection'), [20], ['/show'], false);

        self::assertTrue($result->isSuccess());
        $value = $result->getValue();
        self::assertSame(15, $value['all']['count']);
        self::assertSame(1, $value['shown']['count']);
        self::assertSame([1], $value['shown']['ids']);
        self::assertSame(14, $value['hidden']['count']);
        self::assertSame([
            'Explicit.mkv', 'Season/E02.mkv', 'Season/E03.mkv', 'Season/E04.mkv',
            'Season/E05.mkv', 'Season/E06.mkv', 'Season/E07.mkv', 'Season/E08.mkv',
            'Season/E09.mkv', 'Season/E10.mkv',
        ], $value['hidden']['sample']);
        self::assertSame(SelectionHash::ofIds($value['all']['ids']), $value['all']['hash']);
        self::assertSame(SelectionHash::ofIds([1]), $value['shown']['hash']);
        // One file per directory, hidden files included, because a Trash all empties those too.
        self::assertSame(['/other/Explicit.mkv', '/show/Season/E01.mkv'], $value['paths']);
    }

    public function testReadFailureRefusesToDescribeASelection(): void
    {
        $browser = $this->createStub(MediaTableService::class);
        $browser->method('fetchSelectionIds')->willReturn(Result::runtimeFailure('Database unavailable.'));
        $scope = $this->createMock(MediaFileScopeRepository::class);
        $scope->expects(self::never())->method('streamLiveFilesByIds');
        $counter = new UntrackedFileCounter(
            $scope,
            $this->createStub(UnreachableRootGuard::class),
            $this->createStub(MonotonicClock::class),
            $this->createStub(\App\Config\Registry\LibraryRegistry::class),
        );
        $resolver = new SelectionTrashResolver($browser, $scope, $counter, $this->createStub(ResultHandler::class));

        self::assertTrue($resolver->resolve(new Request('POST', '/selection'), [1], [], false)->isFailure());
    }

    public function testDuplicateAndInvalidIdsDoNotChangeTheSelectionAndUntrackedDefaultsAreExplicit(): void
    {
        $browser = self::createStub(MediaTableService::class);
        $browser->method('fetchSelectionIds')->willReturn(Result::successWithArray([7]));
        $scope = self::createStub(MediaFileScopeRepository::class);
        $scope->method('streamLiveFilesByIds')->willReturnCallback(static function (array $ids, callable $onFile): bool {
            foreach ([[0, '/show/zero.mkv'], [-1, '/show/negative.mkv'], [7, '/show/one.mkv'], [7, '/different/duplicate.mkv']] as [$id, $path]) {
                self::assertTrue($onFile($id, $path));
            }
            return true;
        });
        $scope->method('streamLiveFilesByFolderPaths')->willReturn(true);
        $counter = new UntrackedFileCounter($scope, self::createStub(UnreachableRootGuard::class), self::createStub(MonotonicClock::class), self::createStub(\App\Config\Registry\LibraryRegistry::class));
        $resolver = new SelectionTrashResolver($browser, $scope, $counter, self::createStub(ResultHandler::class));
        $request = new Request('POST', '/selection');
        $result = $resolver->resolve($request, [7], [], false);

        self::assertTrue($result->isSuccess());
        self::assertSame([7], $result->getValue()['all']['ids']);
        self::assertSame(['/show/one.mkv'], $result->getValue()['paths']);
        self::assertSame(['checked' => false, 'count' => 0, 'complete' => false], $result->getValue()['untracked']);
        $checked = $resolver->resolve($request, [7], []);
        self::assertTrue($checked->isSuccess());
        self::assertSame(['checked' => true, 'count' => 0, 'complete' => true], $checked->getValue()['untracked']);
    }

    public function testHiddenSamplesAreSortedBeforeTheCapAndUseTheClosestFolder(): void
    {
        $browser = self::createStub(MediaTableService::class);
        $browser->method('fetchSelectionIds')->willReturn(Result::successWithArray([]));
        $scope = self::createStub(MediaFileScopeRepository::class);
        $scope->method('streamLiveFilesByIds')->willReturn(true);
        $scope->method('streamLiveFilesByFolderPaths')->willReturnCallback(static function (array $folders, callable $onFile): bool {
            for ($id = 12; $id > 0; $id--) {
                $onFile($id, '/show/Season/E' . sprintf('%02d', $id) . '.mkv');
            }
            return true;
        });
        $counter = new UntrackedFileCounter($scope, self::createStub(UnreachableRootGuard::class), self::createStub(MonotonicClock::class), self::createStub(\App\Config\Registry\LibraryRegistry::class));
        $resolver = new SelectionTrashResolver($browser, $scope, $counter, self::createStub(ResultHandler::class));
        $result = $resolver->resolve(new Request('POST', '/selection'), [], ['/show', '/show/Season'], false);

        self::assertTrue($result->isSuccess());
        self::assertSame(array_map(static fn(int $id): string => 'E' . sprintf('%02d', $id) . '.mkv', range(1, 10)), $result->getValue()['hidden']['sample']);
    }
}
