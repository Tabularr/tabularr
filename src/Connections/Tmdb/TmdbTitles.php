<?php

declare(strict_types=1);

namespace App\Connections\Tmdb;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatter;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderLocale;

/**
 * TMDB's titles: one `append_to_response` request per title, with a series' first season in it for a
 * caller that asks for the lengths of its episodes, `/find` for another scheme's id,
 * `/search` by name and year in batches, the `/changes` lists one day at a time, and a title's
 * own change list for a day the lists cannot give in full.
 *
 * A day of the lists is read whole or not at all. TMDB counts the end date in, so a day is asked
 * with itself as both its start and its end, and a window that ended on the next day read two days
 * and read each day twice. A day of up to {@see SettingsRegistry::TMDB_CHANGE_LIST_PAGE_LIMIT} pages
 * is read, such as the movie changes of 2026-12-20, which took 1,704. Its pages are asked for in
 * portions, and only the ids are kept of each, because the answers of a long day together take more
 * memory than a task worker has.
 */
final readonly class TmdbTitles implements MetadataProviderTitles
{
    public function __construct(private TmdbClient $client) {}

    public function types(): array
    {
        return [TmdbModule::TYPE];
    }

    public function idScheme(): ExternalIdScheme
    {
        return ExternalIdScheme::Tmdb;
    }

    public function titles(Connection $connection, array $requests, MetadataProviderPass $pass): array
    {
        $credential = TmdbCredential::forConnectionKey($connection->apiKey);
        $out = [];
        $sends = [];
        foreach ($requests as $key => $request) {
            $segment = TmdbTitleMapper::segment($request['kind']);
            $id = trim($request['id']);
            if ($segment === null || preg_match('/^\d+$/', $id) !== 1) {
                $out[$key] = self::failure('TMDB holds no ' . $request['kind']->value . ' under "' . $id . '".', MetadataProviderFailure::NotFound, LogLevel::Debug);
                continue;
            }
            $sends[$key] = [
                'path'  => '/' . $segment . '/' . $id,
                'query' => ['append_to_response' => TmdbTitleMapper::appendsFor($request['kind'], $request['credits'] ?? false, $connection->keepsDetails(), $request['episodeLengths'] ?? false), 'language' => $request['locale']->language],
            ];
        }

        foreach ($this->client->getMany($credential, $sends, $pass) as $key => $answer) {
            if ($answer->isFailure()) {
                $out[$key] = $answer;
                continue;
            }
            $title = TmdbTitleMapper::title($answer->getValue(), $requests[$key]['kind'], $requests[$key]['locale']->certificationCountry, $connection->keepsDetails());
            $out[$key] = $title->providerId === ''
                ? self::failure('TMDB answered ' . $sends[$key]['path'] . ' without an ID.', MetadataProviderFailure::BadAnswer)
                : Result::successWithObject($title, '', LogLevel::Debug);
        }
        ksort($out);

        return $out;
    }

    public function convert(Connection $connection, MediaKind $kind, ExternalIdScheme $scheme, string $externalId, MetadataProviderPass $pass): Result
    {
        $id = trim($externalId);
        if ($scheme === ExternalIdScheme::Tmdb) {
            return Result::successWithString($id, '', LogLevel::Debug);
        }
        // TMDB maps a TVDB id to a series alone. A movie's TVDB id finds nothing, measured
        // 2026-11-13, so it is not asked.
        if (TmdbTitleMapper::segment($kind) === null || ($scheme === ExternalIdScheme::Tvdb && $kind !== MediaKind::Series) || $id === '') {
            return Result::successWithString('', 'TMDB converts no such ID.', LogLevel::Debug);
        }

        $found = $this->client->get(
            TmdbCredential::forConnectionKey($connection->apiKey),
            '/find/' . rawurlencode($id),
            ['external_source' => $scheme->value . '_id'],
            $pass,
        );
        if ($found->isFailure()) {
            return $found;
        }

        return Result::successWithString(TmdbTitleMapper::foundId($found->getValue(), $kind), '', LogLevel::Debug);
    }

    /** TMDB's title pages name the id first in their path, as `/movie/949-heat` and `/tv/2316`, so no request is sent. */
    public function addressId(Connection $connection, MediaKind $kind, string $address, MetadataProviderPass $pass): Result
    {
        $segment = $kind === MediaKind::Series ? 'tv' : 'movie';
        if (TmdbTitleMapper::segment($kind) === null || preg_match('~themoviedb\.org/' . $segment . '/([1-9]\d*)~i', $address, $match) !== 1) {
            return Result::successWithString('', 'Not a TMDB title page.', LogLevel::Debug);
        }

        return Result::successWithString($match[1], '', LogLevel::Debug);
    }

    public function searchRetries(): array
    {
        return [];
    }

    public function searches(Connection $connection, array $requests, MetadataProviderLocale $locale, MetadataProviderPass $pass): array
    {
        $out = [];
        $sends = [];
        foreach ($requests as $key => $request) {
            $segment = TmdbTitleMapper::segment($request['kind']);
            $name = trim($request['name']);
            if ($segment === null || $name === '') {
                $out[$key] = Result::successWithArray([], 'Nothing to search for.', LogLevel::Debug);
                continue;
            }
            $query = ['query' => $name, 'language' => $locale->language, 'include_adult' => 'true'];
            if ($request['year'] !== null) {
                $query[$request['kind'] === MediaKind::Series ? 'first_air_date_year' : 'year'] = (string) $request['year'];
            }
            $sends[$key] = ['path' => '/search/' . $segment, 'query' => $query];
        }

        foreach ($this->client->getMany(TmdbCredential::forConnectionKey($connection->apiKey), $sends, $pass) as $key => $answer) {
            $out[$key] = $answer->isFailure()
                ? $answer
                : Result::successWithArray(TmdbTitleMapper::candidates($answer->getValue(), $requests[$key]['kind']), '', LogLevel::Debug);
        }
        ksort($out);

        return $out;
    }

    public function changedIds(Connection $connection, MediaKind $kind, string $day, MetadataProviderPass $pass): Result
    {
        $segment = TmdbTitleMapper::segment($kind);
        $window = self::dayWindow($day);
        if ($segment === null || $window === null) {
            return self::failure('TMDB keeps no change feed for ' . $kind->value . ' on "' . $day . '".', MetadataProviderFailure::FeedDayUnlisted, LogLevel::Debug);
        }
        $credential = TmdbCredential::forConnectionKey($connection->apiKey);
        $path = '/' . $segment . '/changes';
        $limit = SettingsRegistry::TMDB_CHANGE_LIST_PAGE_LIMIT;

        $first = $this->client->get($credential, $path, $window + ['page' => '1'], $pass);
        if ($first->isFailure()) {
            return $first;
        }
        $pages = max(1, Cast::toInt($first->getValue()['total_pages'] ?? null));
        if ($pages > $limit) {
            return self::failure(
                sprintf('TMDB lists %s pages of %s changes on %s, past the %s pages Tabularr reads.', number_format($pages), $kind->value, DateFormatter::storedDay($day), number_format($limit)),
                MetadataProviderFailure::FeedDayUnlisted,
                LogLevel::Debug,
            );
        }

        $ids = array_fill_keys(TmdbTitleMapper::changedIds($first->getValue()), true);
        for ($from = 2; $from <= $pages; $from += SettingsRegistry::TMDB_CHANGE_LIST_PORTION_PAGES) {
            $portion = [];
            for ($page = $from; $page <= min($pages, $from + SettingsRegistry::TMDB_CHANGE_LIST_PORTION_PAGES - 1); $page++) {
                $portion[$page] = ['path' => $path, 'query' => $window + ['page' => (string) $page]];
            }
            foreach ($this->client->getMany($credential, $portion, $pass) as $page => $answer) {
                if ($answer->getFailureReason() === MetadataProviderFailure::FeedDayUnlisted) {
                    return self::failure(
                        sprintf('TMDB listed %s pages of %s changes on %s and refused page %d.', number_format($pages), $kind->value, DateFormatter::storedDay($day), $page),
                        MetadataProviderFailure::FeedDayUnlisted,
                        LogLevel::Debug,
                    );
                }
                if ($answer->isFailure()) {
                    return $answer;
                }
                foreach (TmdbTitleMapper::changedIds($answer->getValue()) as $id) {
                    $ids[$id] = true;
                }
            }
        }

        return Result::successWithArray(array_map(strval(...), array_keys($ids)), '', LogLevel::Debug);
    }

    /**
     * A series is asked over up to {@see SettingsRegistry::TMDB_TITLE_CHANGE_WINDOW_DAYS} days, because its fetch is a
     * request with everything appended, one more for each 20 seasons, and one for each episode
     * group it reads, so a series that did not change costs one request rather than those. A
     * movie's fetch is one request with everything appended, as an ask is, so a movie is fetched
     * again with no ask.
     */
    public function titleChangeWindowDays(MediaKind $kind): ?int
    {
        return $kind === MediaKind::Series ? SettingsRegistry::TMDB_TITLE_CHANGE_WINDOW_DAYS : null;
    }

    /** One request a title, to the title's own change list over the days. */
    public function changedBetween(Connection $connection, MediaKind $kind, array $providerIds, string $firstDay, string $lastDay, MetadataProviderPass $pass): array
    {
        $segment = TmdbTitleMapper::segment($kind);
        $window = self::titleWindow($firstDay, $lastDay);
        $out = [];
        $sends = [];
        foreach ($providerIds as $key => $id) {
            if ($segment === null || $window === null || preg_match('/^\d+$/', $id) !== 1) {
                $out[$key] = self::failure('TMDB holds no change list for ' . $kind->value . ' "' . $id . '" from "' . $firstDay . '" through "' . $lastDay . '".', MetadataProviderFailure::NotFound, LogLevel::Debug);
                continue;
            }
            $sends[$key] = ['path' => '/' . $segment . '/' . $id . '/changes', 'query' => $window];
        }

        foreach ($this->client->getMany(TmdbCredential::forConnectionKey($connection->apiKey), $sends, $pass) as $key => $answer) {
            $out[$key] = $answer->isFailure()
                ? $answer
                : Result::successWithBool(Cast::toList($answer->getValue()['changes'] ?? null) !== [], '', LogLevel::Debug);
        }
        ksort($out);

        return $out;
    }

    /**
     * The query that asks TMDB for one UTC day, `Y-m-d`, alone, or null for a text that is no day.
     *
     * @return array{start_date: string, end_date: string}|null
     */
    private static function dayWindow(string $day): ?array
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
        if ($start === false || $start->format('Y-m-d') !== $day) {
            return null;
        }

        return ['start_date' => $day, 'end_date' => $day];
    }

    /**
     * The query that asks a title's own change list from one UTC day through another, `Y-m-d`, both
     * counted, or null for a text that is no day or a span TMDB does not take. A title's change list
     * counts its end date out, unlike a day's list of changes, which counts it in, so the query ends
     * on the day after the last: asked with a day as both ends, a movie TMDB's list of that day named
     * answers no change.
     *
     * @return array{start_date: string, end_date: string}|null
     */
    private static function titleWindow(string $firstDay, string $lastDay): ?array
    {
        $utc = new \DateTimeZone('UTC');
        $first = \DateTimeImmutable::createFromFormat('!Y-m-d', $firstDay, $utc);
        $last = \DateTimeImmutable::createFromFormat('!Y-m-d', $lastDay, $utc);
        if ($first === false || $last === false || $first->format('Y-m-d') !== $firstDay || $last->format('Y-m-d') !== $lastDay) {
            return null;
        }
        $end = $last->modify('+1 day');
        $days = intdiv($end->getTimestamp() - $first->getTimestamp(), 86400);
        if ($days < 1 || $days > SettingsRegistry::TMDB_TITLE_CHANGE_WINDOW_DAYS) {
            return null;
        }

        return ['start_date' => $firstDay, 'end_date' => $end->format('Y-m-d')];
    }

    /** @return Result<never> */
    private static function failure(string $message, MetadataProviderFailure $reason, LogLevel $level = LogLevel::Warning): Result
    {
        return Result::invalidArgumentFailure($message, $level, $reason)->withCategory(LogCategory::forClass(self::class));
    }
}
