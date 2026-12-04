<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\OrderMode;
use App\Tasks\TrackEdit\Recipe\V2\OrderSetting;
use App\Tasks\TrackEdit\Recipe\V2\SortCriterion;
use App\Tasks\TrackEdit\Recipe\V2\SortDirection;
use App\Tasks\TrackEdit\Recipe\V2\SortRule;
use PHPUnit\Framework\TestCase;

final class OrderSettingTest extends TestCase
{
    public function testLeaveAsIsStoresItsModeAlone(): void
    {
        $order = new OrderSetting();

        self::assertTrue($order->isLeave());
        self::assertSame(['mode' => 'leave'], $order->toArray());
    }

    public function testSortStoresItsRulesTopRuleFirst(): void
    {
        $order = new OrderSetting(OrderMode::Sort, [
            new SortRule(SortCriterion::Language, ['en']),
            new SortRule(SortCriterion::Channels, [], SortDirection::Descending),
        ]);

        self::assertFalse($order->isLeave());
        self::assertSame([
            'mode' => 'sort',
            'rules' => [
                ['by' => 'language', 'values' => ['en']],
                ['by' => 'channels', 'direction' => 'descending'],
            ],
        ], $order->toArray());
    }
}
