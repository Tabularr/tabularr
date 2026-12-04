<?php

declare(strict_types=1);

namespace App\Connections\Tmdb;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderLocale;

/**
 * TMDB's titles: one `append_to_response` request per title, `/find` for another scheme's id,
 * `/search` by name and year in batches, and the `/changes` feed one day at a time.
 *
 * A day of the feed is read whole or not at all. TMDB answers at most
 * {@see CHANGE_FEED_PAGE_CAP} pages, and one day of movie changes took 186 of them on
 * 2026-11-13, so a longer window cannot be read in one query.
 */
final readonly class TmdbTitles implements MetadataProviderTitles
{
    /** The last page TMDB serves of any list. Page 501 answers 400. */
    public const int CHANGE_FEED_PAGE_CAP = 500;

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
                'query' => ['append_to_response' => TmdbTitleMapper::appendsFor($request['kind'], $request['credits'] ?? false, $connection->keepsDetails()), 'language' => $request['locale']->language],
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
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
        if ($segment === null || $start === false) {
            return self::failure('TMDB keeps no change feed for ' . $kind->value . ' on "' . $day . '".', MetadataProviderFailure::FeedDayUnlisted, LogLevel::Debug);
        }
        $credential = TmdbCredential::forConnectionKey($connection->apiKey);
        $path = '/' . $segment . '/changes';
        $window = ['start_date' => $start->format('Y-m-d'), 'end_date' => $start->modify('+1 day')->format('Y-m-d')];

        $first = $this->client->get($credential, $path, $window + ['page' => '1'], $pass);
        if ($first->isFailure()) {
            return $first;
        }
        $pages = max(1, Cast::toInt($first->getValue()['total_pages'] ?? null));
        if ($pages > self::CHANGE_FEED_PAGE_CAP) {
            return self::failure(
                sprintf('TMDB lists %d pages of %s changes on %s, past the %d it serves.', $pages, $segment, $day, self::CHANGE_FEED_PAGE_CAP),
                MetadataProviderFailure::FeedDayUnlisted,
            );
        }

        $ids = TmdbTitleMapper::changedIds($first->getValue());
        $rest = [];
        for ($page = 2; $page <= $pages; $page++) {
            $rest[$page] = ['path' => $path, 'query' => $window + ['page' => (string) $page]];
        }
        foreach ($this->client->getMany($credential, $rest, $pass) as $answer) {
            if ($answer->isFailure()) {
                return $answer;
            }
            array_push($ids, ...TmdbTitleMapper::changedIds($answer->getValue()));
        }

        return Result::successWithArray(array_values(array_unique($ids)), '', LogLevel::Debug);
    }

    /** @return Result<never> */
    private static function failure(string $message, MetadataProviderFailure $reason, LogLevel $level = LogLevel::Warning): Result
    {
        return Result::invalidArgumentFailure($message, $level, $reason)->withCategory(LogCategory::forClass(self::class));
    }
}
