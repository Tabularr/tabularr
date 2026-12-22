<?php

declare(strict_types=1);

namespace App\Connections\Tvdb;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatter;
use App\MetadataProvider\Matching\MatchQueryForm;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderLocale;

/**
 * TheTVDB's titles: one extended record per title, `/search/remoteid` for another scheme's id,
 * `/search` by name and year in batches, and the `/updates` feed one day at a time.
 *
 * A bare number matches any source's id at `/search/remoteid`, so a TMDB id converts only when the
 * answer names one title of the asked kind, and the pass keeps the anchor only when the fetched
 * record links that TMDB id. The feed answers changes since a time, 500 records a page in time
 * order, and keeps 90 days.
 */
final readonly class TvdbTitles implements MetadataProviderTitles
{
    /** The days back the updates feed answers. TheTVDB refuses a `since` older than 90 days. */
    public const int UPDATES_WINDOW_DAYS = 89;

    /** The most pages one day of one entity may take, far past the 24 a day of episodes took. */
    public const int UPDATES_PAGE_CAP = 200;

    /** The update entities each kind reads, and whether a record names its series instead. */
    private const array UPDATE_ENTITIES = [
        'series' => [['type' => 'series', 'seriesKey' => false], ['type' => 'episodes', 'seriesKey' => true]],
        'movie'  => [['type' => 'movies', 'seriesKey' => false]],
    ];

    public function __construct(
        private TvdbClient $client,
        private TvdbLocale $locale,
    ) {}

    public function types(): array
    {
        return [TvdbModule::TYPE];
    }

    public function idScheme(): ExternalIdScheme
    {
        return ExternalIdScheme::Tvdb;
    }

    public function titles(Connection $connection, array $requests, MetadataProviderPass $pass): array
    {
        $credential = TvdbCredential::forConnectionKey($connection->apiKey);
        $out = [];
        $sends = [];
        foreach ($requests as $key => $request) {
            $segment = TvdbTitleMapper::segment($request['kind']);
            $id = trim($request['id']);
            if ($segment === null || preg_match('/^[1-9]\d*$/', $id) !== 1) {
                $out[$key] = self::failure('TVDB holds no ' . $request['kind']->value . ' under "' . $id . '".', MetadataProviderFailure::NotFound, LogLevel::Debug);
                continue;
            }
            $sends[$key] = ['path' => '/' . $segment . '/' . $id . '/extended', 'query' => TvdbTitleMapper::titleQuery($request['kind'], $request['credits'] ?? false)];
        }

        foreach ($this->client->getMany($credential, $sends, $pass) as $key => $answer) {
            if ($answer->isFailure()) {
                $out[$key] = $answer;
                continue;
            }
            $request = $requests[$key];
            $title = TvdbTitleMapper::title(
                Cast::toStringKeyedArray($answer->getValue()['data'] ?? null),
                $request['kind'],
                $this->locale->language($request['locale']),
                $this->locale->certificationCountry($request['locale']),
                $request['credits'] ?? false,
                $connection->keepsDetails(),
            );
            $out[$key] = $title->providerId === ''
                ? self::failure('TVDB answered ' . $sends[$key]['path'] . ' without an ID.', MetadataProviderFailure::BadAnswer)
                : Result::successWithObject($title, '', LogLevel::Debug);
        }
        ksort($out);

        return $out;
    }

    public function convert(Connection $connection, MediaKind $kind, ExternalIdScheme $scheme, string $externalId, MetadataProviderPass $pass): Result
    {
        $id = trim($externalId);
        if ($scheme === ExternalIdScheme::Tvdb) {
            return Result::successWithString($id, '', LogLevel::Debug);
        }
        $convertible = match ($scheme) {
            ExternalIdScheme::Imdb => preg_match('/^tt\d+$/', $id) === 1,
            ExternalIdScheme::Tmdb => preg_match('/^[1-9]\d*$/', $id) === 1,
        };
        if (TvdbTitleMapper::segment($kind) === null || !$convertible) {
            return Result::successWithString('', 'TVDB converts no such ID.', LogLevel::Debug);
        }

        $found = $this->client->get(TvdbCredential::forConnectionKey($connection->apiKey), '/search/remoteid/' . rawurlencode($id), [], $pass);
        if ($found->isFailure()) {
            return $found;
        }

        return Result::successWithString(TvdbTitleMapper::remoteIdMatch($found->getValue(), $kind), '', LogLevel::Debug);
    }

    /**
     * A `/dereferrer/series/<id>` or `/dereferrer/movie/<id>` address names the id. Every other
     * title page, as `/series/black-rider`, names a slug, which `/series/slug/<slug>` or
     * `/movies/slug/<slug>` turns into the id. A slug of digits is no id: `/series/24` is
     * series 386167, and the series 24 is `/series/24-show`.
     */
    public function addressId(Connection $connection, MediaKind $kind, string $address, MetadataProviderPass $pass): Result
    {
        $segment = TvdbTitleMapper::segment($kind);
        $dereferrer = $kind === MediaKind::Series ? 'series' : 'movie';
        if ($segment === null) {
            return Result::successWithString('', 'TVDB holds no such kind.', LogLevel::Debug);
        }
        if (preg_match('~thetvdb\.com/dereferrer/' . $dereferrer . '/([1-9]\d*)~i', $address, $match) === 1) {
            return Result::successWithString($match[1], '', LogLevel::Debug);
        }
        if (preg_match('~thetvdb\.com/' . $segment . '/([a-z0-9][a-z0-9-]*)~i', $address, $match) !== 1) {
            return Result::successWithString('', 'Not a TVDB title page.', LogLevel::Debug);
        }

        $found = $this->client->get(TvdbCredential::forConnectionKey($connection->apiKey), '/' . $segment . '/slug/' . rawurlencode(strtolower($match[1])), [], $pass);
        if ($found->isFailure()) {
            return $found->getFailureReason() === MetadataProviderFailure::NotFound
                ? Result::successWithString('', 'TVDB holds no title under that address.', LogLevel::Debug)
                : $found;
        }
        $id = Cast::toInt(Cast::toStringKeyedArray($found->getValue()['data'] ?? null)['id'] ?? null);

        return Result::successWithString($id > 0 ? (string) $id : '', '', LogLevel::Debug);
    }

    /** TheTVDB's search finds nothing for a long name or a word with an apostrophe, and finds its first words. */
    public function searchRetries(): array
    {
        return [MatchQueryForm::FirstWords];
    }

    public function searches(Connection $connection, array $requests, MetadataProviderLocale $locale, MetadataProviderPass $pass): array
    {
        $language = $this->locale->language($locale);
        $out = [];
        $sends = [];
        foreach ($requests as $key => $request) {
            $name = trim($request['name']);
            if (TvdbTitleMapper::segment($request['kind']) === null || $name === '') {
                $out[$key] = Result::successWithArray([], 'Nothing to search for.', LogLevel::Debug);
                continue;
            }
            $query = ['query' => $name, 'type' => $request['kind'] === MediaKind::Series ? 'series' : 'movie'];
            if ($request['year'] !== null) {
                $query['year'] = (string) $request['year'];
            }
            $sends[$key] = ['path' => '/search', 'query' => $query];
        }

        foreach ($this->client->getMany(TvdbCredential::forConnectionKey($connection->apiKey), $sends, $pass) as $key => $answer) {
            $out[$key] = $answer->isFailure()
                ? $answer
                : Result::successWithArray(TvdbTitleMapper::candidates($answer->getValue(), $requests[$key]['kind'], $language), '', LogLevel::Debug);
        }
        ksort($out);

        return $out;
    }

    /**
     * The series ids a day of series and episode updates names, or the movie ids a day of movie
     * updates names. Each entity is read page by page from the day's start until a record
     * passes its end, because the feed counts to now rather than to the day's end.
     */
    public function changedIds(Connection $connection, MediaKind $kind, string $day, MetadataProviderPass $pass): Result
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
        $entities = self::UPDATE_ENTITIES[$kind->value] ?? null;
        if ($entities === null || $start === false) {
            return self::failure('TVDB keeps no updates feed for ' . $kind->value . ' on "' . $day . '".', MetadataProviderFailure::FeedDayUnlisted, LogLevel::Debug);
        }
        $since = $start->getTimestamp();
        $end = $since + 86_400;
        $oldest = new \DateTimeImmutable('today -' . self::UPDATES_WINDOW_DAYS . ' days', new \DateTimeZone('UTC'));
        if ($start < $oldest) {
            return self::failure('TVDB keeps updates for 90 days, so ' . DateFormatter::storedDay($day) . ' cannot be read.', MetadataProviderFailure::FeedDayUnlisted);
        }

        $credential = TvdbCredential::forConnectionKey($connection->apiKey);
        $ids = [];
        foreach ($entities as $entity) {
            for ($page = 0; ; $page++) {
                if ($page >= self::UPDATES_PAGE_CAP) {
                    return self::failure(sprintf('TVDB lists more than %d pages of %s updates on %s.', self::UPDATES_PAGE_CAP, $entity['type'], DateFormatter::storedDay($day)), MetadataProviderFailure::FeedDayUnlisted);
                }
                $answer = $this->client->get($credential, '/updates', ['since' => (string) $since, 'type' => $entity['type'], 'page' => (string) $page], $pass);
                if ($answer->isFailure()) {
                    return $answer;
                }
                $records = Cast::toList($answer->getValue()['data'] ?? null);
                $passedTheDay = false;
                foreach ($records as $record) {
                    $row = Cast::toStringKeyedArray($record);
                    if (Cast::toInt($row['timeStamp'] ?? null) >= $end) {
                        $passedTheDay = true;
                        break;
                    }
                    $id = Cast::toInt($row[$entity['seriesKey'] ? 'seriesId' : 'recordId'] ?? null);
                    if ($id > 0) {
                        $ids[(string) $id] = true;
                    }
                }
                $next = Cast::toStringKeyedArray($answer->getValue()['links'] ?? null)['next'] ?? null;
                if ($passedTheDay || $records === [] || $next === null || $next === '') {
                    break;
                }
            }
        }

        return Result::successWithArray(array_map(strval(...), array_keys($ids)), '', LogLevel::Debug);
    }

    /**
     * TheTVDB keeps no change list per title, so a day its updates cannot list in full fetches
     * again every title of that kind fetched before the day ended.
     */
    public function titleChangeWindowDays(MediaKind $kind): ?int
    {
        return null;
    }

    /** TheTVDB keeps no change list per title, so every title's answer is a failure. */
    public function changedBetween(Connection $connection, MediaKind $kind, array $providerIds, string $firstDay, string $lastDay, MetadataProviderPass $pass): array
    {
        return array_map(
            static fn(string $id): Result => self::failure('TheTVDB keeps no change list for ' . $kind->value . ' "' . $id . '".', MetadataProviderFailure::NotFound, LogLevel::Debug),
            $providerIds,
        );
    }

    /** @return Result<never> */
    private static function failure(string $message, MetadataProviderFailure $reason, LogLevel $level = LogLevel::Warning): Result
    {
        return Result::invalidArgumentFailure($message, $level, $reason)->withCategory(LogCategory::forClass(self::class));
    }
}
