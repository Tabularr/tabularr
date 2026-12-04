<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerTitleRefusal;
use PHPUnit\Framework\TestCase;

final class MediaManagerTitleRefusalTest extends TestCase
{
    public function testItCarriesTheFieldAndTheValueTheAppKept(): void
    {
        $refusal = new MediaManagerTitleRefusal('seasonType', 'Episode order', 'official', 'Aired Order');

        self::assertSame('seasonType', $refusal->key);
        self::assertSame('Episode order', $refusal->label);
        self::assertSame('official', $refusal->keptValue);
        self::assertSame('Aired Order', $refusal->keptLabel);
    }
}
