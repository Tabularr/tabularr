<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\SettingsRegistry;

/**
 * How many titles a refresh refetches ahead of the age limit, so a library fetched in one day
 * comes due a slice a day rather than all at once. See docs/METADATA_PROVIDERS.md "What the
 * daily refresh fetches".
 *
 * The slice is the fewest titles a day that, taken oldest first by one refresh a day, refetches
 * each title it is given before it passes the limit. A slice smaller than that lets a title pass.
 */
final class MetadataProviderRefetchSpread
{
    /**
     * The days before today's UTC midnight that {@see latestDueInstant()} names: a title fetched
     * before then enters the refresh's spread within that many days of today.
     */
    public const int DAYS_TO_SPREAD_START = SettingsRegistry::METADATA_PROVIDER_REFETCH_AGE_DAYS - SettingsRegistry::METADATA_PROVIDER_REFETCH_SPREAD_DAYS + 1;

    /**
     * The instant a title fetched then enters today's spread with the most refreshes left. A title
     * fetched before it comes due within the spread already, so turning Details to Keep to Detailed
     * marks only the titles fetched after it.
     */
    public static function latestDueInstant(\DateTimeImmutable $today): string
    {
        $day = $today->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0)
            ->modify('-' . self::DAYS_TO_SPREAD_START . ' days');

        return $day->format('Y-m-d H:i:s');
    }

    /**
     * The day, as `Y-m-d`, by which the daily refresh fetches again a title that turning Details to
     * Keep to Detailed marked, which gives it the whole spread of refreshes, so the marked titles come
     * due a slice a day over {@see SettingsRegistry::METADATA_PROVIDER_REFETCH_SPREAD_DAYS} days
     * rather than all at once. The mark leaves the day the title was fetched as it is.
     */
    public static function detailedDueDay(\DateTimeImmutable $today): string
    {
        return $today->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0)
            ->modify('+' . (SettingsRegistry::METADATA_PROVIDER_REFETCH_SPREAD_DAYS - 1) . ' days')->format('Y-m-d');
    }

    /**
     * How many titles to refetch today. For every count of refreshes `k`, the titles with at most
     * `k` refreshes left are divided by `k` and rounded up, and the slice is the largest of those.
     *
     * @param array<string, int> $titlesPerDay Titles per UTC day of their oldest fetch, `Y-m-d`,
     *        none before `$limitDay`. The caller passes the days within the look-ahead it uses.
     * @param \DateTimeImmutable $limitDay The UTC midnight a title fetched before has passed the limit.
     */
    public static function sliceSize(array $titlesPerDay, \DateTimeImmutable $limitDay): int
    {
        $limit = $limitDay->getTimestamp();
        $byRefreshesLeft = [];
        foreach ($titlesPerDay as $day => $titles) {
            $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
            if ($start === false || $titles < 1) {
                continue;
            }
            $left = max(1, intdiv($start->getTimestamp() - $limit, 86400) + 1);
            $byRefreshesLeft[$left] = ($byRefreshesLeft[$left] ?? 0) + $titles;
        }
        ksort($byRefreshesLeft);

        $due = 0;
        $slice = 0;
        foreach ($byRefreshesLeft as $left => $titles) {
            $due += $titles;
            $slice = max($slice, intdiv($due + $left - 1, $left));
        }

        return $slice;
    }
}
