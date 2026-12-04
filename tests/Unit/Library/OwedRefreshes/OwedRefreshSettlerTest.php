<?php

declare(strict_types=1);

namespace Tests\Unit\Library\OwedRefreshes;

use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCatalog;
use App\Core\Database\Migration\OwedRefreshCost;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Notices\NoticeKind;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Library\OwedRefreshes\OwedRefreshReader;
use App\Library\OwedRefreshes\OwedRefreshSettler;
use App\Library\ValueObjects\ScanGates;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\InMemoryNoticeRepository;

/**
 * A finished run removes the libraries it covered from each owed refresh its preset covers.
 *
 * Covering a library means walking every one of its paths, so a run narrowed to a folder
 * inside a library settles nothing. Movies has one path, TV has two and Anime has one.
 */
final class OwedRefreshSettlerTest extends TestCase
{
    use AssertsResults;

    private const array EVERY_PATH = ['/media/movies', '/media/tv', '/media/tv-extra', '/media/anime'];

    private InMemoryNoticeRepository $notices;

    protected function setUp(): void
    {
        $this->notices = new InMemoryNoticeRepository();
        self::assertSame(1, $this->notices->raise(NoticeKind::Refresh, 'tvmaze_ids', '[1,2,3]')->getValue());
        self::assertSame(1, $this->notices->raise(NoticeKind::Refresh, 'names', '[1,2,3]')->getValue());
    }

    public function testAFullRunSettlesTheRowAndDeletesIt(): void
    {
        $this->settler()->settleScan(ScanGates::scanAndUpdate(), self::EVERY_PATH);

        self::assertNull($this->payload('tvmaze_ids'));
        self::assertSame('[1,2,3]', $this->payload('names'), 'A scan settles no Re-read Names row.');
    }

    public function testAPerLibraryRunRemovesOnlyThatLibrary(): void
    {
        $this->settler()->settleScan(ScanGates::scanAndUpdate(), ['/media/tv', '/media/tv-extra']);

        self::assertSame('[1,3]', $this->payload('tvmaze_ids'));
    }

    public function testARunThatWalkedOnlyPartOfALibrarySettlesNothing(): void
    {
        $this->settler()->settleScan(ScanGates::scanAndUpdate(), ['/media/tv']);
        $this->settler()->settleScan(ScanGates::scanAndUpdate(), ['/media/movies/Heat (1995)']);

        self::assertSame('[1,2,3]', $this->payload('tvmaze_ids'));
    }

    public function testARunOverAParentFolderCoversTheLibrariesBelowIt(): void
    {
        $this->settler()->settleScan(ScanGates::scanAndUpdate(), ['/media']);

        self::assertNull($this->payload('tvmaze_ids'));
    }

    public function testACoveringPresetSettlesTheRow(): void
    {
        $this->settler()->settleScan(ScanGates::deepScanAndUpdate(), self::EVERY_PATH);

        self::assertNull($this->payload('tvmaze_ids'));
    }

    public function testANonCoveringPresetSettlesNothing(): void
    {
        $this->settler()->settleScan(ScanGates::scan(), self::EVERY_PATH);
        $this->settler()->settleScan(ScanGates::forcePopulateServarr(), self::EVERY_PATH);

        self::assertSame('[1,2,3]', $this->payload('tvmaze_ids'));
    }

    public function testAPlainScanReadsNoNoticeAndNoLibrary(): void
    {
        $libraries = $this->createMock(LibraryRepository::class);
        $libraries->expects(self::never())->method('listLibrariesWithPaths');

        $this->settler($libraries)->settleScan(ScanGates::scan(), self::EVERY_PATH);
    }

    public function testADeletedLibraryIsDroppedWhenTheRestIsSettled(): void
    {
        self::assertSame(1, $this->notices->updatePayload(NoticeKind::Refresh, 'tvmaze_ids', '[2,9]')->getValue());

        $this->settler()->settleScan(ScanGates::scanAndUpdate(), ['/media/tv', '/media/tv-extra']);

        self::assertNull($this->payload('tvmaze_ids'));
    }

    public function testADismissedRowIsLeftAsItIs(): void
    {
        self::assertSucceeded($this->notices->dismiss(NoticeKind::Refresh, 'tvmaze_ids'));

        $this->settler()->settleScan(ScanGates::scanAndUpdate(), self::EVERY_PATH);

        self::assertSame('[1,2,3]', $this->payload('tvmaze_ids'));
    }

    public function testReReadNamesSettlesOnlyItsOwnRows(): void
    {
        $this->settler()->settleRereadNames(['/media/anime']);

        self::assertSame('[1,2]', $this->payload('names'));
        self::assertSame('[1,2,3]', $this->payload('tvmaze_ids'));
    }

    private function payload(string $key): ?string
    {
        $rows = $this->notices->all(NoticeKind::Refresh)->getValue();

        return isset($rows[$key]) ? $rows[$key]->payloadJson : null;
    }

    private function settler(?LibraryRepository $libraries = null): OwedRefreshSettler
    {
        if ($libraries === null) {
            $libraries = self::createStub(LibraryRepository::class);
            $libraries->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
                ['id' => 1, 'name' => 'Movies', 'paths' => [['path' => '/media/movies']]],
                ['id' => 2, 'name' => 'TV', 'paths' => [['path' => '/media/tv'], ['path' => '/media/tv-extra']]],
                ['id' => 3, 'name' => 'Anime', 'paths' => [['path' => '/media/anime']]],
            ]));
        }
        $catalog = self::catalog();

        return new OwedRefreshSettler(
            new OwedRefreshReader($this->notices, $libraries, $catalog, resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), ),
            $catalog,
            $this->notices,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
        );
    }

    private static function catalog(): OwedRefreshCatalog
    {
        $catalog = self::createStub(OwedRefreshCatalog::class);
        $catalog->method('byKey')->willReturn([
            'tvmaze_ids' => new OwedRefresh('tvmaze_ids', 'scan-and-update', [], 'TVmaze IDs', 'Matches series.', OwedRefreshCost::Heavy),
            'names'      => new OwedRefresh('names', OwedRefresh::REREAD_NAMES, [], 'Names', 'Links episodes.', OwedRefreshCost::Light),
        ]);

        return $catalog;
    }
}
