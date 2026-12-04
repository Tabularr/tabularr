<?php

declare(strict_types=1);

namespace App\Connections\Tvdb;

use App\Core\Utils\Cast;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\FinaleType;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use App\MetadataProvider\Models\MetadataProviderEpisodeFacts;
use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderSeason;

/**
 * Reads TheTVDB's season types and episode pages into the metadata provider's episode models.
 *
 * TheTVDB numbers a series in up to seven season types, read from `/seasons/types` on
 * 2026-11-13. Aired Order (`official`), DVD Order and Absolute Order are the app's Aired, DVD and
 * Absolute, the provider's own numbering of each, so they carry no id. The other four are named
 * alternates whose id is the type, as each is requested by it. A type's `alternateName`, such as
 * Netflix, names the order where TheTVDB gives one, and it is the name Sonarr stores.
 *
 * A season's poster rides the series record, under the season of its type, so each order carries
 * the posters of its seasons into the episode list, and the id and languages of each season's plot.
 * An episode's still and plot ride its episode page.
 */
final class TvdbEpisodeMapper
{
    /** The season types that are the app's own orders. */
    private const array OWN_TYPES = [
        'official' => EpisodeOrder::Aired,
        'dvd'      => EpisodeOrder::Dvd,
        'absolute' => EpisodeOrder::Absolute,
    ];

    /** The season types that are named alternates. */
    private const array ALTERNATE_TYPES = ['alternate', 'regional', 'altdvd', 'alttwo'];

    /** The episodes TheTVDB answers on one page. */
    public const int PAGE_SIZE = 500;

    /**
     * The orders a series record offers, Aired first, then in TheTVDB's listing order.
     *
     * @param array<array-key, mixed> $record
     * @return list<MetadataProviderEpisodeOrder>
     */
    public static function orders(array $record): array
    {
        $types = Cast::toList($record['seasonTypes'] ?? null);
        if ($types === []) {
            foreach (Cast::toList($record['seasons'] ?? null) as $season) {
                $types[] = Cast::toStringKeyedArray($season)['type'] ?? null;
            }
        }

        $posters = self::seasonPosters($record);
        $plots = self::seasonPlots($record);
        $orders = [];
        foreach ($types as $entry) {
            $type = Cast::toStringKeyedArray($entry);
            $key = strtolower(trim(Cast::toString($type['type'] ?? null)));
            if (isset($orders[$key])) {
                continue;
            }
            $alternateName = trim(Cast::toString($type['alternateName'] ?? null));
            $own = self::OWN_TYPES[$key] ?? null;
            if ($own !== null) {
                $orders[$key] = new MetadataProviderEpisodeOrder($own, $alternateName !== '' ? $alternateName : $own->label(), seasonPosterPaths: $posters[$key] ?? [], seasonPlots: $plots[$key] ?? []);
            } elseif (in_array($key, self::ALTERNATE_TYPES, true)) {
                $name = $alternateName !== '' ? $alternateName : trim(Cast::toString($type['name'] ?? null));
                $orders[$key] = new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, $name !== '' ? $name : $key, $key, seasonPosterPaths: $posters[$key] ?? [], seasonPlots: $plots[$key] ?? []);
            }
        }
        $orders['official'] ??= new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, EpisodeOrder::Aired->label(), seasonPosterPaths: $posters['official'] ?? [], seasonPlots: $plots['official'] ?? []);

        return [$orders['official'], ...array_values(array_diff_key($orders, ['official' => true]))];
    }

    /**
     * The poster path of each season the record lists, by season type and season number.
     *
     * @param array<array-key, mixed> $record
     * @return array<string, array<int, string>>
     */
    private static function seasonPosters(array $record): array
    {
        $posters = [];
        foreach (Cast::toList($record['seasons'] ?? null) as $season) {
            $row = Cast::toStringKeyedArray($season);
            $number = Cast::toIntOrNull($row['number'] ?? null);
            $type = strtolower(trim(Cast::toString(Cast::toStringKeyedArray($row['type'] ?? null)['type'] ?? null)));
            $path = TvdbArtwork::path($row['image'] ?? null);
            if ($number !== null && $number >= 0 && $type !== '' && $path !== '') {
                $posters[$type][$number] ??= $path;
            }
        }

        return $posters;
    }

    /**
     * The id and the plot languages of each season the record lists, by season type and season
     * number. TheTVDB lists the languages as one string joined by commas.
     *
     * @param array<array-key, mixed> $record
     * @return array<string, array<int, array{id: string, languages: list<string>}>>
     */
    private static function seasonPlots(array $record): array
    {
        $plots = [];
        foreach (Cast::toList($record['seasons'] ?? null) as $season) {
            $row = Cast::toStringKeyedArray($season);
            $number = Cast::toIntOrNull($row['number'] ?? null);
            $type = strtolower(trim(Cast::toString(Cast::toStringKeyedArray($row['type'] ?? null)['type'] ?? null)));
            $id = Cast::toInt($row['id'] ?? null);
            $languages = array_values(array_filter(array_map(
                static fn(string $language): string => strtolower(trim($language)),
                explode(',', implode(',', array_map(Cast::toString(...), Cast::toList($row['overviewTranslations'] ?? null)))),
            ), static fn(string $language): bool => $language !== ''));
            if ($number !== null && $number >= 0 && $type !== '' && $id > 0 && $languages !== []) {
                $plots[$type][$number] ??= ['id' => (string) $id, 'languages' => $languages];
            }
        }

        return $plots;
    }

    /**
     * The id of each season in an order's pages whose plot TheTVDB holds in the language, by season
     * number.
     *
     * @param list<array<array-key, mixed>> $pages
     * @return array<int, string>
     */
    public static function seasonPlotIds(array $pages, MetadataProviderEpisodeOrder $order, string $language): array
    {
        $listed = [];
        foreach ($pages as $page) {
            foreach (Cast::toList(Cast::toStringKeyedArray($page['data'] ?? null)['episodes'] ?? null) as $item) {
                $season = Cast::toIntOrNull(Cast::toStringKeyedArray($item)['seasonNumber'] ?? null);
                if ($season !== null) {
                    $listed[$season] = true;
                }
            }
        }
        $ids = [];
        foreach ($order->seasonPlots as $season => $plot) {
            if (isset($listed[$season]) && in_array($language, $plot['languages'], true)) {
                $ids[$season] = $plot['id'];
            }
        }

        return $ids;
    }

    /**
     * The season numbers of a series record's Aired Order, in order.
     *
     * @param array<array-key, mixed> $record
     * @return list<int>
     */
    public static function seasonNumbers(array $record): array
    {
        $numbers = [];
        foreach (Cast::toList($record['seasons'] ?? null) as $season) {
            $row = Cast::toStringKeyedArray($season);
            $number = Cast::toIntOrNull($row['number'] ?? null);
            if ($number !== null && $number >= 0 && Cast::toString(Cast::toStringKeyedArray($row['type'] ?? null)['type'] ?? null) === 'official') {
                $numbers[$number] = $number;
            }
        }
        ksort($numbers);

        return array_values($numbers);
    }

    /** The season type an order is requested by. */
    public static function seasonType(MetadataProviderEpisodeOrder $order): string
    {
        if ($order->id !== '') {
            return $order->id;
        }

        return (string) (array_search($order->order, self::OWN_TYPES, true) ?: 'official');
    }

    /**
     * The number of pages a first page says the order holds.
     *
     * @param array<array-key, mixed> $answer
     */
    public static function pageCount(array $answer): int
    {
        $links = Cast::toStringKeyedArray($answer['links'] ?? null);
        $total = Cast::toInt($links['total_items'] ?? null);
        $size = Cast::toInt($links['page_size'] ?? null);

        return max(1, (int) ceil($total / max(1, $size > 0 ? $size : self::PAGE_SIZE)));
    }

    /**
     * The seasons and episodes of an order's pages. A season's air date is its first episode's,
     * and an episode with no name in the requested language keeps none.
     *
     * @param list<array<array-key, mixed>> $pages The decoded answers, page 0 first.
     * @param array<int, string> $seasonPlots The plot of each season that has one, by number.
     * @param array<int, string> $seasonNames The name of each season that has one, by number.
     */
    public static function list(array $pages, MetadataProviderEpisodeOrder $order, array $seasonPlots = [], array $seasonNames = []): MetadataProviderEpisodeList
    {
        $absolute = $order->order === EpisodeOrder::Absolute;
        /** @var array<string, MetadataProviderEpisode> $episodes */
        $episodes = [];
        foreach ($pages as $page) {
            foreach (Cast::toList(Cast::toStringKeyedArray($page['data'] ?? null)['episodes'] ?? null) as $item) {
                $fields = Cast::toStringKeyedArray($item);
                $season = Cast::toIntOrNull($fields['seasonNumber'] ?? null);
                $number = Cast::toInt($fields['number'] ?? null);
                if ($season === null || $season < 0 || $number < 1) {
                    continue;
                }
                $id = Cast::toInt($fields['id'] ?? null);
                $runtime = Cast::toInt($fields['runtime'] ?? null);
                $absoluteNumber = Cast::toInt($fields['absoluteNumber'] ?? null);
                $episodes[$season . ':' . $number] ??= new MetadataProviderEpisode(
                    $season,
                    $number,
                    $absolute && $season > 0 ? ($absoluteNumber > 0 ? $absoluteNumber : $number) : null,
                    $id > 0 ? (string) $id : '',
                    trim(Cast::toString($fields['name'] ?? null)),
                    self::date($fields['aired'] ?? null),
                    $runtime > 0 ? $runtime * 60.0 : null,
                    TvdbArtwork::path($fields['image'] ?? null),
                    overview: trim(Cast::toString($fields['overview'] ?? null)),
                    facts: self::facts($fields),
                );
            }
        }
        $list = array_values($episodes);
        usort($list, static fn(MetadataProviderEpisode $a, MetadataProviderEpisode $b): int => [$a->seasonNumber, $a->episodeNumber] <=> [$b->seasonNumber, $b->episodeNumber]);

        /** @var array<int, array{count: int, aired: ?string}> $bySeason */
        $bySeason = [];
        foreach ($list as $episode) {
            $known = $bySeason[$episode->seasonNumber] ?? ['count' => 0, 'aired' => null];
            $aired = $known['aired'];
            if ($episode->airDate !== null && ($aired === null || $episode->airDate < $aired)) {
                $aired = $episode->airDate;
            }
            $bySeason[$episode->seasonNumber] = ['count' => $known['count'] + 1, 'aired' => $aired];
        }
        ksort($bySeason);
        $seasons = [];
        foreach ($bySeason as $number => $season) {
            $seasons[] = new MetadataProviderSeason($number, $seasonNames[$number] ?? '', $season['aired'], $season['count'], $order->seasonPosterPaths[$number] ?? '', $seasonPlots[$number] ?? '');
        }

        return new MetadataProviderEpisodeList($order, $seasons, $list);
    }

    /**
     * The small facts of an episode that the media table shows: whether it ends a part of the
     * series, where a special airs among the aired episodes, and whether TheTVDB marks it as a
     * movie. TheTVDB answers `isMovie` as 0 or 1, and sends `airsAfterSeason` only for a special
     * that airs after a whole season.
     *
     * @param array<string, mixed> $fields
     */
    private static function facts(array $fields): MetadataProviderEpisodeFacts
    {
        $isMovie = $fields['isMovie'] ?? null;
        $finale = $fields['finaleType'] ?? null;

        return new MetadataProviderEpisodeFacts(
            finale: self::finale(is_string($finale) ? $finale : null),
            airsBeforeSeason: self::place($fields['airsBeforeSeason'] ?? null),
            airsBeforeEpisode: self::place($fields['airsBeforeEpisode'] ?? null),
            airsAfterSeason: self::place($fields['airsAfterSeason'] ?? null),
            isMovie: is_bool($isMovie) ? $isMovie : (in_array($isMovie, [0, 1], true) ? $isMovie === 1 : null),
        );
    }

    /** The place TheTVDB's `finaleType` names, where null and '' end nothing, or null for a word TheTVDB adds later. */
    private static function finale(?string $word): ?FinaleType
    {
        return match (strtolower(trim((string) $word))) {
            ''          => FinaleType::None,
            'midseason' => FinaleType::MidSeason,
            'season'    => FinaleType::Season,
            'series'    => FinaleType::Series,
            default     => null,
        };
    }

    /** A season or episode number a special is placed by, or null for none. */
    private static function place(mixed $value): ?int
    {
        $number = Cast::toIntOrNull($value);

        return $number !== null && $number >= 0 ? $number : null;
    }

    private static function date(mixed $value): ?string
    {
        $date = trim(Cast::toString($value));

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;
    }
}
