<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Config\SettingsRegistry;
use App\MetadataProvider\MetadataProviderRefetchSpread;
use PHPUnit\Framework\TestCase;

/**
 * The daily slice of titles a refresh refetches ahead of the age limit: small enough that no
 * day refetches a library fetched in one day, large enough that no title passes the limit.
 */
final class MetadataProviderRefetchSpreadTest extends TestCase
{
    private const string LIMIT_DAY = '2026-11-18';

    public function testNothingHeldIsNoSlice(): void
    {
        self::assertSame(0, MetadataProviderRefetchSpread::sliceSize([], self::limitDay()));
    }

    public function testALibraryFetchedInOneDayIsSpreadOverTheLookAhead(): void
    {
        $entering = self::day(SettingsRegistry::METADATA_PROVIDER_REFETCH_SPREAD_DAYS - 1);

        self::assertSame(731, MetadataProviderRefetchSpread::sliceSize([$entering => 43_860], self::limitDay()), 'TheTVDB on 2026-11-17: 43,860 titles over 60 refreshes.');
        self::assertSame(774, MetadataProviderRefetchSpread::sliceSize([$entering => 46_381], self::limitDay()), 'TMDB on 2026-11-17: 46,381 titles over 60 refreshes.');
    }

    public function testATitleOnTheLimitsDayIsTakenToday(): void
    {
        self::assertSame(7, MetadataProviderRefetchSpread::sliceSize([self::LIMIT_DAY => 7, self::day(100) => 50], self::limitDay()));
    }

    public function testTheTightestDeadlineSetsTheSlice(): void
    {
        // 10 titles with 2 refreshes left need 5 a day. 40 more with 10 refreshes left need 5 a day too, and 60 with 30 left need 4.
        $days = [self::day(1) => 10, self::day(9) => 40, self::day(29) => 60];

        self::assertSame(5, MetadataProviderRefetchSpread::sliceSize($days, self::limitDay()));
        self::assertSame(6, MetadataProviderRefetchSpread::sliceSize([self::day(1) => 11] + $days, self::limitDay()));
    }

    public function testEveryTitleIsFetchedBeforeItPassesTheLimitWhenTheOldestSliceIsTakenDaily(): void
    {
        // Ages in days: 300 titles fetched 140 days ago and 1,000 fetched 20 days ago.
        $ages = array_merge(array_fill(0, 300, 140), array_fill(0, 1_000, 20));
        $limit = SettingsRegistry::METADATA_PROVIDER_REFETCH_AGE_DAYS;
        $lookAhead = SettingsRegistry::METADATA_PROVIDER_REFETCH_SPREAD_DAYS;
        $peak = 0;
        for ($run = 0; $run < 400; $run++) {
            self::assertLessThanOrEqual($limit, max($ages), 'A title passed the limit on refresh ' . $run . '.');
            $perDay = [];
            foreach ($ages as $age) {
                if ($age > $limit - $lookAhead) {
                    $perDay[self::day($limit - $age)] = ($perDay[self::day($limit - $age)] ?? 0) + 1;
                }
            }
            $slice = MetadataProviderRefetchSpread::sliceSize($perDay, self::limitDay());
            $peak = max($peak, $slice);
            rsort($ages);
            for ($i = 0; $i < $slice; $i++) {
                $ages[$i] = 0;
            }
            $ages = array_map(static fn(int $age): int => $age + 1, $ages);
        }

        self::assertSame(28, $peak, 'The 300 near the limit spread over their 11 refreshes, and no day takes the library.');
    }

    private static function limitDay(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::LIMIT_DAY, new \DateTimeZone('UTC'));
    }

    /** The day `$after` days after the limit's day, `Y-m-d`. */
    private static function day(int $after): string
    {
        return self::limitDay()->modify('+' . $after . ' days')->format('Y-m-d');
    }
}
