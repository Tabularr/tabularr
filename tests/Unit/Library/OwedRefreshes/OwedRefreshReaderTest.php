<?php

declare(strict_types=1);

namespace Tests\Unit\Library\OwedRefreshes;

use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCatalog;
use App\Core\Database\Migration\OwedRefreshCost;
use App\Core\Models\Result;
use App\Core\Notices\NoticeKind;
use App\Library\Libraries\LibraryRepository;
use App\Library\OwedRefreshes\OwedRefreshReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\InMemoryNoticeRepository;

/** The owed refreshes a user still sees, read against the libraries that exist now. */
final class OwedRefreshReaderTest extends TestCase
{
    use AssertsResults;

    private InMemoryNoticeRepository $notices;

    protected function setUp(): void
    {
        $this->notices = new InMemoryNoticeRepository();
    }

    public function testNothingOwedReadsNoLibrary(): void
    {
        $libraries = $this->createMock(LibraryRepository::class);
        $libraries->expects(self::never())->method('listLibrariesWithPaths');

        $open = self::assertSucceeded((new OwedRefreshReader($this->notices, $libraries, self::catalog(), resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), ))->open());

        self::assertTrue($open->isEmpty());
    }

    public function testADeletedLibraryIsDroppedFromTheRowWhenRead(): void
    {
        self::assertSucceeded($this->notices->raise(NoticeKind::Refresh, 'tvmaze_ids', '[2,3,9]'));

        $open = self::assertSucceeded($this->reader()->open());

        self::assertCount(1, $open->refreshes);
        self::assertSame('tvmaze_ids', $open->refreshes[0]->refresh->key);
        self::assertSame([2 => 'TV', 3 => 'Anime'], $open->refreshes[0]->libraries);
        self::assertSame([1, 2, 3], $open->libraryIds);
    }

    public function testARowWhoseLibrariesAreAllGoneIsNotOpen(): void
    {
        self::assertSucceeded($this->notices->raise(NoticeKind::Refresh, 'tvmaze_ids', '[9]'));

        self::assertTrue(self::assertSucceeded($this->reader()->open())->isEmpty());
    }

    public function testADismissedRowAndAnUndeclaredRowAreNotOpen(): void
    {
        self::assertSucceeded($this->notices->raise(NoticeKind::Refresh, 'tvmaze_ids', '[2]'));
        self::assertSucceeded($this->notices->dismiss(NoticeKind::Refresh, 'tvmaze_ids'));
        self::assertSucceeded($this->notices->raise(NoticeKind::Refresh, 'from_a_removed_step', '[2]'));

        self::assertTrue(self::assertSucceeded($this->reader()->open())->isEmpty());
        self::assertSame([], self::assertSucceeded($this->reader()->owedLibraryIds()));
    }

    public function testALibraryWithNoPathIsNotLive(): void
    {
        $live = self::assertSucceeded($this->reader()->liveLibraries());

        self::assertArrayNotHasKey(4, $live);
        self::assertSame(['/media/tv', '/media/tv-extra'], $live[2]['paths']);
    }

    private function reader(): OwedRefreshReader
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['id' => 1, 'name' => 'Movies', 'paths' => [['path' => '/media/movies']]],
            ['id' => 2, 'name' => 'TV', 'paths' => [['path' => '/media/tv'], ['path' => '/media/tv-extra']]],
            ['id' => 3, 'name' => 'Anime', 'paths' => [['path' => '/media/anime']]],
            ['id' => 4, 'name' => 'Empty', 'paths' => []],
        ]));

        return new OwedRefreshReader($this->notices, $libraries, self::catalog(), resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), );
    }

    private static function catalog(): OwedRefreshCatalog
    {
        $catalog = self::createStub(OwedRefreshCatalog::class);
        $catalog->method('byKey')->willReturn([
            'tvmaze_ids' => new OwedRefresh('tvmaze_ids', 'scan-and-update', [], 'TVmaze IDs', 'Matches series.', OwedRefreshCost::Heavy),
        ]);

        return $catalog;
    }
}
