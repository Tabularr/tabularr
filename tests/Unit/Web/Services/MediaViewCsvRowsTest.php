<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CsvWriter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ResultHandler;
use App\Tasks\System\ViewExport\ViewExportCounts;
use App\Web\Models\MediaQueryState;
use App\Web\Presenters\MediaGridRows;
use App\Web\Services\FileIconService;
use App\Web\Services\MediaTableService;
use App\Web\Services\MediaViewCsvRows;
use PHPUnit\Framework\TestCase;

/**
 * Pins how Export Table View as CSV reads the table: a block at a time of one list in the view's own state,
 * the header written once, and every block reported.
 */
final class MediaViewCsvRowsTest extends TestCase
{
    public function testEveryBlockOfTheListIsWrittenUnderOneHeader(): void
    {
        /** @var list<array{MediaQueryState, int}> $asked */
        $asked = [];
        $service = self::createStub(MediaTableService::class);
        $service->method('streamRows')->willReturnCallback(static function (MediaQueryState $state, int $blockRows, \Closure $onBlock) use (&$asked): Result {
            $asked[] = [clone $state, $blockRows];
            foreach ([[1, 2], [3]] as $ids) {
                if (!$onBlock(['rows' => array_map(static fn(int $id): array => ['id' => $id], $ids)], 3)) {
                    break;
                }
            }

            return Result::successWithInt(4);
        });
        $grid = self::createStub(MediaGridRows::class);
        $grid->method('columns')->willReturn(['keys' => ['file.filename'], 'metadata' => ['file.filename' => ['key' => 'file.filename', 'label' => 'Filename']], 'configs' => []]);
        $grid->method('textCells')->willReturnCallback(static function (array $payload): array {
            $cells = [];
            foreach (is_array($payload['rows'] ?? null) ? $payload['rows'] : [] as $row) {
                $cells[] = ['file-' . (is_array($row) ? Cast::toString($row['id'] ?? '') : '')];
            }
            return $cells;
        });

        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        $csv = new CsvWriter($stream);
        $progress = [];
        $result = $this->rows($service, $grid)->write(
            '?view=tree&sort=size&dir=asc&page=7&known_total_rows=9&library_ids=3',
            $csv,
            static function (int $done, int $all) use (&$progress): bool {
                $progress[] = [$done, $all];
                return true;
            },
        );
        self::assertTrue($csv->finish()->isSuccess());
        rewind($stream);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertEquals(new ViewExportCounts(3, 4), $result->getValue());
        self::assertCount(1, $asked, 'the view is listed once');
        self::assertSame(MediaViewCsvRows::BLOCK_ROWS, $asked[0][1]);
        self::assertSame(['flat', 'size', 'asc', true, [3]], [$asked[0][0]->view, $asked[0][0]->sort, $asked[0][0]->dir, $asked[0][0]->sortExplicit, $asked[0][0]->activeLibraryIds]);
        self::assertSame([[2, 3], [3, 3]], $progress);
        self::assertSame(CsvWriter::BYTE_ORDER_MARK . "Filename\r\nfile-1\r\nfile-2\r\nfile-3\r\n", stream_get_contents($stream));
    }

    public function testARefusedBlockStopsTheReading(): void
    {
        $calls = 0;
        $service = self::createStub(MediaTableService::class);
        $service->method('streamRows')->willReturnCallback(static function (MediaQueryState $state, int $blockRows, \Closure $onBlock) use (&$calls): Result {
            do {
                $calls++;
            } while ($onBlock(['rows' => [['id' => 1]]], 5000));

            return Result::successWithInt(0);
        });
        $grid = self::createStub(MediaGridRows::class);
        $grid->method('columns')->willReturn(['keys' => [], 'metadata' => [], 'configs' => []]);
        $grid->method('textCells')->willReturn([['x']]);
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);

        $result = $this->rows($service, $grid)->write('view=flat', new CsvWriter($stream), static fn(): bool => false);

        self::assertTrue($result->isFailure());
        self::assertSame('The export stopped after 1 row.', $result->getMessage());
        self::assertSame(1, $calls);
    }

    public function testAFailedReadIsAFailedExport(): void
    {
        $service = self::createStub(MediaTableService::class);
        $service->method('streamRows')->willReturn(Result::databaseFailure('database is locked'));
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);

        $result = $this->rows($service, self::createStub(MediaGridRows::class))->write('view=flat', new CsvWriter($stream), static fn(): bool => true);

        self::assertTrue($result->isFailure());
        self::assertSame('The view could not be read: ' . ReaderMessage::DATABASE_BUSY, $result->getMessage());
    }

    public function testACellTheTableMarksBlankIsWrittenEmpty(): void
    {
        $service = self::createStub(MediaTableService::class);
        $service->method('streamRows')->willReturnCallback(static function (MediaQueryState $state, int $blockRows, \Closure $onBlock): Result {
            $onBlock(['rows' => [['id' => 1]]], 1);

            return Result::successWithInt(0);
        });
        $grid = self::createStub(MediaGridRows::class);
        $grid->method('columns')->willReturn(['keys' => [], 'metadata' => [], 'configs' => []]);
        $grid->method('textCells')->willReturn([['Arrival', '-', '-1 dB', 'a-b']]);
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        $csv = new CsvWriter($stream);

        self::assertTrue($this->rows($service, $grid)->write('view=flat', $csv, static fn(): bool => true)->isSuccess());
        self::assertTrue($csv->finish()->isSuccess());
        rewind($stream);

        self::assertSame(CsvWriter::BYTE_ORDER_MARK . "\r\nArrival,,'-1 dB,a-b\r\n", stream_get_contents($stream));
    }

    public function testViewParamsDropThePagingAndReadTheTreeAsFlat(): void
    {
        self::assertSame(
            ['view' => 'flat', 'q' => 'a b', 'temp_filters' => '[{"x":1}]'],
            MediaViewCsvRows::viewParams('?view=tree&page=3&known_total_rows=40&q=a+b&temp_filters=%5B%7B%22x%22%3A1%7D%5D'),
        );
        self::assertSame(['view' => 'folder'], MediaViewCsvRows::viewParams('view=folder'));
    }

    private function rows(MediaTableService $service, MediaGridRows $grid): MediaViewCsvRows
    {
        $icons = self::createStub(FileIconService::class);
        $icons->method('buildExtensionMap')->willReturn([]);

        return new MediaViewCsvRows($service, $grid, $icons, new DateFormatterFactory(self::createStub(Config::class), new AutomaticSettings()), new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
