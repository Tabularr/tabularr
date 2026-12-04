<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\SortCriterion;
use App\Tasks\TrackEdit\Recipe\V2\SortDirection;
use App\Tasks\TrackEdit\Recipe\V2\SortRule;
use PHPUnit\Framework\TestCase;

final class SortRuleTest extends TestCase
{
    public function testARankedRuleStoresItsValues(): void
    {
        self::assertSame(
            ['by' => 'language', 'values' => ['tl', 'original']],
            (new SortRule(SortCriterion::Language, ['tl', 'original']))->toArray(),
        );
        self::assertSame(['by' => 'format', 'values' => []], (new SortRule(SortCriterion::Format))->toArray());
    }

    public function testADirectionRuleStoresItsDirection(): void
    {
        self::assertSame(
            ['by' => 'channels', 'direction' => 'descending'],
            (new SortRule(SortCriterion::Channels, [], SortDirection::Descending))->toArray(),
        );
        self::assertSame(
            ['by' => 'forced', 'direction' => 'first'],
            (new SortRule(SortCriterion::Forced, direction: SortDirection::First))->toArray(),
        );
    }
}
