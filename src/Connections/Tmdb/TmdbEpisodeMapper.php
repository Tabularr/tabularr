<?php

declare(strict_types=1);

namespace App\Connections\Tmdb;

use App\Core\Utils\Cast;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\FinaleType;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use App\MetadataProvider\Models\MetadataProviderEpisodeFacts;
use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderSeason;
use App\MetadataProvider\Support\UsualEpisodeLength;

/**
 * Reads TMDB's seasons and episode groups into the metadata provider's episode models.
 *
 * A series' own `seasons` are its aired order, and Absolute numbers seasons 1 and up of it in one
 * run, specials left out. Every other order is a community episode group, whose type maps onto
 * the app's orders by {@see GROUP_TYPES}, numbered as {@see groupList()} says.
 */
final class TmdbEpisodeMapper
{
    /** TMDB's episode group types, measured 2026-11-13, in the app's orders. */
    private const array GROUP_TYPES = [
        1 => EpisodeOrder::Alternate, // Original air date
        2 => EpisodeOrder::Absolute,
        3 => EpisodeOrder::Dvd,
        4 => EpisodeOrder::Alternate, // Digital
        5 => EpisodeOrder::Alternate, // Story arc
        6 => EpisodeOrder::Alternate, // Production
        7 => EpisodeOrder::Alternate, // TV
    ];

    /** The name of a season 0 made of several of a group's lists. */
    private const string SPECIALS_NAME = 'Specials';

    /** @var array{directors: list<string>, writers: list<string>} */
    private const array NO_CREW = ['directors' => [], 'writers' => []];

    /** The most `season/N` appends TMDB answers on one request. 21 answers 400. */
    public const int SEASON_APPEND_CAP = 20;

    /**
     * The name of Tabularr's own Absolute order over TMDB's aired seasons. TMDB's community names
     * many of its groups Absolute or Absolute Order, 25 of the 894 series with TMDB orders on a
     * library of 2026-12-06, so a plain Absolute would read as one of those groups.
     */
    public const string OWN_ABSOLUTE_NAME = 'Absolute from Aired';

    /**
     * The orders a series answer offers: its aired seasons, Absolute over them, and each episode
     * group in TMDB's listing order, each under a name no other order of the series has, by
     * {@see namedApart()}.
     *
     * @param array<array-key, mixed> $answer
     * @return list<MetadataProviderEpisodeOrder>
     */
    public static function orders(array $answer): array
    {
        $aired = Cast::toInt($answer['number_of_episodes'] ?? null);
        $orders = [
            new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, EpisodeOrder::Aired->label(), '', $aired > 0 ? $aired : null),
            new MetadataProviderEpisodeOrder(EpisodeOrder::Absolute, self::OWN_ABSOLUTE_NAME, '', $aired > 0 ? $aired : null),
        ];
        foreach (Cast::toList(Cast::toStringKeyedArray($answer['episode_groups'] ?? null)['results'] ?? null) as $group) {
            $row = Cast::toStringKeyedArray($group);
            $id = trim(Cast::toString($row['id'] ?? null));
            $order = self::GROUP_TYPES[Cast::toInt($row['type'] ?? null)] ?? null;
            if ($id === '' || $order === null) {
                continue;
            }
            $count = Cast::toInt($row['episode_count'] ?? null);
            $orders[] = new MetadataProviderEpisodeOrder($order, trim(Cast::toString($row['name'] ?? null)), $id, $count > 0 ? $count : null);
        }

        return self::namedApart($orders);
    }

    /**
     * The orders with a name that repeats an earlier order's, ignoring case, followed by the lowest
     * number from 2 that makes a name none of the orders has, because a community can give two of a
     * series' groups one name and every place that lists the orders names them by it.
     *
     * @param list<MetadataProviderEpisodeOrder> $orders
     * @return list<MetadataProviderEpisodeOrder>
     */
    private static function namedApart(array $orders): array
    {
        $taken = [];
        foreach ($orders as $order) {
            $taken[mb_strtolower($order->name)] = true;
        }
        $seen = [];
        foreach ($orders as $index => $order) {
            $key = mb_strtolower($order->name);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                continue;
            }
            $number = 2;
            while (isset($taken[mb_strtolower($order->name . ' ' . $number)])) {
                $number++;
            }
            $name = $order->name . ' ' . $number;
            $taken[mb_strtolower($name)] = true;
            $orders[$index] = new MetadataProviderEpisodeOrder($order->order, $name, $order->id, $order->episodeCount, $order->seasonPosterPaths, $order->seasonPlots);
        }

        return $orders;
    }

    /**
     * The season numbers a series answer lists, in order.
     *
     * @param array<array-key, mixed> $answer
     * @return list<int>
     */
    public static function seasonNumbers(array $answer): array
    {
        $numbers = [];
        foreach (Cast::toList($answer['seasons'] ?? null) as $season) {
            $number = Cast::toIntOrNull(Cast::toStringKeyedArray($season)['season_number'] ?? null);
            if ($number !== null && $number >= 0) {
                $numbers[$number] = $number;
            }
        }
        ksort($numbers);

        return array_values($numbers);
    }

    /**
     * The episodes each season of a series' own `seasons` lists, keyed by season number.
     *
     * @param array<array-key, mixed> $answer
     * @return array<int, int>
     */
    public static function seasonEpisodeCounts(array $answer): array
    {
        $counts = [];
        foreach (Cast::toList($answer['seasons'] ?? null) as $season) {
            $row = Cast::toStringKeyedArray($season);
            $number = Cast::toIntOrNull($row['season_number'] ?? null);
            if ($number !== null && $number >= 0) {
                $counts[$number] = max(0, Cast::toInt($row['episode_count'] ?? null));
            }
        }
        ksort($counts);

        return $counts;
    }

    /**
     * The aired seasons of one or more `season/N` append answers, in Aired or Absolute.
     *
     * @param list<array<array-key, mixed>> $answers
     */
    public static function airedList(array $answers, MetadataProviderEpisodeOrder $order): MetadataProviderEpisodeList
    {
        $seasons = [];
        $episodes = [];
        foreach ($answers as $answer) {
            foreach ($answer as $key => $value) {
                if (!is_string($key) || !str_starts_with($key, 'season/')) {
                    continue;
                }
                $season = Cast::toStringKeyedArray($value);
                $number = Cast::toIntOrNull($season['season_number'] ?? null);
                if ($number === null || $number < 0) {
                    continue;
                }
                $list = Cast::toList($season['episodes'] ?? null);
                $seasons[$number] = new MetadataProviderSeason(
                    $number,
                    trim(Cast::toString($season['name'] ?? null)),
                    self::date($season['air_date'] ?? null),
                    count($list),
                    TmdbTitleMapper::imagePath($season['poster_path'] ?? null),
                    trim(Cast::toString($season['overview'] ?? null)),
                    self::rating($season['vote_average'] ?? null),
                );
                foreach ($list as $item) {
                    $fields = Cast::toStringKeyedArray($item);
                    $episode = self::episode($fields, $number, Cast::toInt($fields['episode_number'] ?? null), self::crew($fields));
                    if ($episode !== null) {
                        $episodes[$number . ':' . $episode->episodeNumber] = $episode;
                    }
                }
            }
        }
        ksort($seasons);
        $episodes = self::sorted($episodes);

        return new MetadataProviderEpisodeList($order, array_values($seasons), $order->order === EpisodeOrder::Absolute ? self::numberedInARun($episodes) : $episodes);
    }

    /**
     * The usual length of the regular episodes of the seasons a series answer brings along, in
     * seconds, or null when it brings none with a length.
     *
     * @param array<array-key, mixed> $answer
     */
    public static function usualLength(array $answer): ?float
    {
        $lengths = [];
        foreach ($answer as $key => $value) {
            $season = is_string($key) && str_starts_with($key, 'season/') ? Cast::toStringKeyedArray($value) : [];
            if (Cast::toInt($season['season_number'] ?? null) < 1) {
                continue;
            }
            foreach (Cast::toList($season['episodes'] ?? null) as $episode) {
                $lengths[] = Cast::toInt(Cast::toStringKeyedArray($episode)['runtime'] ?? null) * 60.0;
            }
        }

        return UsualEpisodeLength::of($lengths);
    }

    /**
     * The crew of every episode of one or more `season/N` append answers, by episode id.
     *
     * @param list<array<array-key, mixed>> $answers
     * @return array<int, array{directors: list<string>, writers: list<string>}>
     */
    public static function crewByEpisode(array $answers): array
    {
        $crew = [];
        foreach ($answers as $answer) {
            foreach ($answer as $key => $value) {
                if (!is_string($key) || !str_starts_with($key, 'season/')) {
                    continue;
                }
                foreach (Cast::toList(Cast::toStringKeyedArray($value)['episodes'] ?? null) as $item) {
                    $fields = Cast::toStringKeyedArray($item);
                    $crew[Cast::toInt($fields['id'] ?? null)] = self::crew($fields);
                }
            }
        }

        return $crew;
    }

    /**
     * The seasons of one `/tv/episode_group/{id}` answer, numbered as Plex numbers them, because
     * the files on disk are numbered for what plays them.
     *
     * The lists become seasons 1 and up in their `order`, whatever the `order` values are, and
     * each list's episodes are numbered from 1 in theirs. A list whose episodes are mostly TMDB
     * specials, those of aired season 0, becomes season 0, and the lists after it close up. Several such
     * lists share season 0 and number from 1 each, so one number can hold several episodes, told
     * apart by their positions. An empty list is no season. Measured against 54 groups of 40
     * shows in Plex on 2026-11-23, where exactly half specials kept a season number.
     *
     * A group's episode carries the `episode_type` of its aired season, which says nothing about
     * where the group puts it, so a DVD order that opens with an aired season finale would read
     * that finale as the end of its first season. An episode read from a group keeps no finale
     * kind for that reason, and its other facts stay.
     *
     * @param array<array-key, mixed> $answer
     * @param array<int, array{directors: list<string>, writers: list<string>}> $crew By episode id,
     *        since a group's episodes carry none.
     */
    public static function groupList(array $answer, MetadataProviderEpisodeOrder $order, array $crew = []): MetadataProviderEpisodeList
    {
        $names = [];
        $counts = [];
        $episodes = [];
        $season = 0;
        foreach (self::inOrder($answer['groups'] ?? null) as $group) {
            $list = self::inOrder($group['episodes'] ?? null);
            if ($list === []) {
                continue;
            }
            $specials = count(array_filter($list, static fn(array $fields): bool => Cast::toIntOrNull($fields['season_number'] ?? null) === 0));
            $number = $specials * 2 > count($list) ? 0 : ++$season;
            $names[$number][] = trim(Cast::toString($group['name'] ?? null));
            $counts[$number] = ($counts[$number] ?? 0) + count($list);
            foreach ($list as $index => $fields) {
                $place = $number . ':' . ($index + 1);
                $episodes[$place][] = self::episode($fields, $number, $index + 1, $crew[Cast::toInt($fields['id'] ?? null)] ?? self::NO_CREW, count($episodes[$place] ?? []) + 1, false);
            }
        }
        ksort($counts);
        $seasons = [];
        foreach ($counts as $number => $count) {
            $seasons[] = new MetadataProviderSeason($number, count($names[$number]) === 1 ? $names[$number][0] : self::SPECIALS_NAME, null, $count);
        }
        $sorted = self::sorted(array_values(array_filter(array_merge(...array_values($episodes)))));

        return new MetadataProviderEpisodeList($order, $seasons, $order->order === EpisodeOrder::Absolute ? self::numberedInARun($sorted) : $sorted);
    }

    /**
     * The rows of a group's list by their `order`, and rows with one `order` as TMDB lists them.
     *
     * @return list<array<string, mixed>>
     */
    private static function inOrder(mixed $rows): array
    {
        $list = array_map(Cast::toStringKeyedArray(...), Cast::toList($rows));
        usort($list, static fn(array $a, array $b): int => Cast::toInt($a['order'] ?? null) <=> Cast::toInt($b['order'] ?? null));

        return $list;
    }

    /**
     * The episode of the series a `/find` answer names, or ''. An id TMDB links to another show's
     * episode names none, and so does an id TMDB links to two episodes of the series, because the
     * link then tells neither.
     *
     * @param array<array-key, mixed> $answer
     */
    public static function foundEpisodeId(array $answer, string $seriesId): string
    {
        $found = [];
        foreach (Cast::toList($answer['tv_episode_results'] ?? null) as $result) {
            $row = Cast::toStringKeyedArray($result);
            $id = Cast::toInt($row['id'] ?? null);
            if ($id > 0 && (string) Cast::toInt($row['show_id'] ?? null) === $seriesId) {
                $found[$id] = true;
            }
        }

        return count($found) === 1 ? (string) array_key_first($found) : '';
    }

    /**
     * The directors and writers an episode of a season answer names, each once, in TMDB's order.
     *
     * @param array<string, mixed> $fields
     * @return array{directors: list<string>, writers: list<string>}
     */
    private static function crew(array $fields): array
    {
        $names = ['director' => [], 'writer' => []];
        foreach (Cast::toList($fields['crew'] ?? null) as $entry) {
            $member = Cast::toStringKeyedArray($entry);
            $role = TmdbTitleMapper::crewRole($member);
            $name = trim(Cast::toString($member['name'] ?? null));
            if (($role === 'director' || $role === 'writer') && $name !== '') {
                $names[$role][$name] = $name;
            }
        }

        return ['directors' => array_values($names['director']), 'writers' => array_values($names['writer'])];
    }

    /**
     * @param array<string, mixed> $fields
     * @param array{directors: list<string>, writers: list<string>} $crew
     * @param bool $aired Whether the episode is read in TMDB's aired order, where its finale kind holds.
     */
    private static function episode(array $fields, int $season, int $number, array $crew, int $position = 1, bool $aired = true): ?MetadataProviderEpisode
    {
        if ($number < 1) {
            return null;
        }
        $id = Cast::toInt($fields['id'] ?? null);
        $runtime = Cast::toInt($fields['runtime'] ?? null);

        return new MetadataProviderEpisode(
            $season,
            $number,
            null,
            $id > 0 ? (string) $id : '',
            trim(Cast::toString($fields['name'] ?? null)),
            self::date($fields['air_date'] ?? null),
            $runtime > 0 ? $runtime * 60.0 : null,
            TmdbTitleMapper::imagePath($fields['still_path'] ?? null),
            $position,
            trim(Cast::toString($fields['overview'] ?? null)),
            $crew['directors'],
            $crew['writers'],
            self::facts($fields, $aired),
        );
    }

    /**
     * The small facts of an episode that the media table shows: whether it ends a season, its
     * production code, and its rating with the votes behind it. A rating with no votes is none,
     * and an episode read from a group keeps no finale kind, as {@see groupList()} says.
     *
     * @param array<string, mixed> $fields
     */
    private static function facts(array $fields, bool $aired): MetadataProviderEpisodeFacts
    {
        $votes = Cast::toIntOrNull($fields['vote_count'] ?? null);
        $votes = $votes !== null && $votes >= 0 ? $votes : null;

        return new MetadataProviderEpisodeFacts(
            finale: $aired ? FinaleType::fromTmdb(Cast::toString($fields['episode_type'] ?? null)) : null,
            productionCode: mb_substr(trim(Cast::toString($fields['production_code'] ?? null)), 0, 64),
            rating: ($votes ?? 0) > 0 ? self::rating($fields['vote_average'] ?? null) : null,
            voteCount: $votes,
        );
    }

    /** A rating on TMDB's 0 to 10 scale, where 0 is the average of no votes and so no rating. */
    private static function rating(mixed $value): ?float
    {
        $rating = Cast::toFloat($value);

        return $rating > 0.0 && $rating <= 10.0 ? round($rating, 3) : null;
    }

    /**
     * Episodes by season, number, and position.
     *
     * @param array<array-key, MetadataProviderEpisode> $episodes
     * @return list<MetadataProviderEpisode>
     */
    private static function sorted(array $episodes): array
    {
        $list = array_values($episodes);
        usort($list, static fn(MetadataProviderEpisode $a, MetadataProviderEpisode $b): int => [$a->seasonNumber, $a->episodeNumber, $a->position] <=> [$b->seasonNumber, $b->episodeNumber, $b->position]);

        return $list;
    }

    /**
     * The episodes with absolute numbers counted in one run over seasons 1 and up.
     *
     * @param list<MetadataProviderEpisode> $episodes Sorted by season, then number.
     * @return list<MetadataProviderEpisode>
     */
    private static function numberedInARun(array $episodes): array
    {
        $absolute = 0;
        $out = [];
        foreach ($episodes as $episode) {
            $out[] = $episode->seasonNumber < 1 ? $episode : $episode->withAbsoluteNumber(++$absolute);
        }

        return $out;
    }

    private static function date(mixed $value): ?string
    {
        $date = trim(Cast::toString($value));

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;
    }
}
