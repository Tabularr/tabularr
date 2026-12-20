<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Utils\DateFormatter;
use App\Core\Utils\NameMark;
use App\Tasks\Jobs\ReviewSource;
use PHPUnit\Framework\TestCase;

/** The stored spellings of a review source and the badge title each one writes. */
final class ReviewSourceTest extends TestCase
{
    public function testTheStoredValuesAreTheThreeSources(): void
    {
        self::assertSame(['manual', 'retry', 'health'], array_map(static fn(ReviewSource $source): string => $source->value, ReviewSource::cases()));
    }

    public function testAManualReviewNamesItsTimeInTheConfiguredZone(): void
    {
        $formatter = new DateFormatter('iso', 'America/New_York');

        self::assertSame('Marked reviewed on 2026-10-16 08:30:00', ReviewSource::Manual->badgeTitle('2026-10-16 12:30:00', $formatter));
        self::assertSame('Marked reviewed on 2026-10-16 12:30:00', ReviewSource::Manual->badgeTitle('2026-10-16 12:30:00', null));
    }

    public function testARetryNamesTheRetryWhenItIsKnown(): void
    {
        self::assertSame('Reviewed when it was retried as #812', ReviewSource::Retry->badgeTitle(null, null, 812));
        self::assertSame('Reviewed when it was retried', ReviewSource::Retry->badgeTitle(null, null));
        self::assertSame('Reviewed when it was retried', ReviewSource::Retry->badgeTitle(null, null, 0));
    }

    public function testAHealthDismissalSaysSo(): void
    {
        self::assertSame(NameMark::fromStars('Reviewed when the *Health* alert was dismissed'), ReviewSource::Health->badgeTitle('2026-10-16 12:30:00', null));
    }
}
