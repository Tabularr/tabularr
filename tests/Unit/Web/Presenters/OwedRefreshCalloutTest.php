<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCost;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\OwedRefreshes\OpenOwedRefresh;
use App\Library\OwedRefreshes\OpenOwedRefreshes;
use App\Library\OwedRefreshes\OwedRefreshReader;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Presenters\OwedRefreshCallout;
use PHPUnit\Framework\TestCase;

/** The callout groups owed refreshes by their run, and a group runs on its rows' libraries. */
final class OwedRefreshCalloutTest extends TestCase
{
    public function testRowsOfOnePresetShareAGroupThatOwesTheUnionOfTheirLibraries(): void
    {
        $groups = $this->callout(new OpenOwedRefreshes([
            new OpenOwedRefresh(self::refresh('media_manager_details', 'scan-and-update', OwedRefreshCost::Light), [1 => 'Movies']),
            new OpenOwedRefresh(self::refresh('tvmaze_ids', 'scan-and-update', OwedRefreshCost::Heavy), [3 => 'TV', 1 => 'Movies']),
            new OpenOwedRefresh(self::refresh('names', OwedRefresh::REREAD_NAMES, OwedRefreshCost::Light), [3 => 'TV']),
        ], [1, 3]))->groups();

        self::assertCount(2, $groups);
        self::assertSame('scan-and-update', $groups[0]['preset']);
        self::assertSame('Scan & Update', $groups[0]['label']);
        self::assertTrue($groups[0]['heavy'], 'One heavy row makes the group heavy.');
        self::assertSame([1, 3], $groups[0]['library_ids']);
        self::assertTrue($groups[0]['all_libraries']);
        self::assertSame(['media_manager_details', 'tvmaze_ids'], array_column($groups[0]['rows'], 'key'));
        self::assertSame(['TV', 'Movies'], $groups[0]['rows'][1]['libraries']);

        self::assertSame('Re-read Names', $groups[1]['label']);
        self::assertFalse($groups[1]['heavy']);
        self::assertSame([3], $groups[1]['library_ids']);
        self::assertFalse($groups[1]['all_libraries']);
    }

    public function testAFailedReadRendersNoGroup(): void
    {
        $reader = self::createStub(OwedRefreshReader::class);
        $reader->method('open')->willReturn(Result::databaseFailure('no such table: notices'));

        self::assertSame([], (new OwedRefreshCallout($reader, new TaskRegistry(), self::resultHandler()))->groups());
    }

    private function callout(OpenOwedRefreshes $open): OwedRefreshCallout
    {
        $reader = self::createStub(OwedRefreshReader::class);
        $reader->method('open')->willReturn(Result::successWithObject($open));

        return new OwedRefreshCallout($reader, new TaskRegistry(), self::resultHandler());
    }

    private static function refresh(string $key, string $preset, OwedRefreshCost $cost): OwedRefresh
    {
        return new OwedRefresh($key, $preset, [], ucfirst($key), 'Fills ' . $key . '.', $cost);
    }

    private static function resultHandler(): ResultHandler
    {
        return new ResultHandler(self::createStub(LoggerInterface::class));
    }
}
