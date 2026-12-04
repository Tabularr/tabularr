<?php

declare(strict_types=1);

namespace App\Connections\Tvdb;

use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MetadataProvider\MetadataProviderEpisodes;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderLocale;

/**
 * TheTVDB's seasons and episodes: one season type's episodes in the requested language, from
 * `/series/{id}/episodes/{type}/{language}`, {@see TvdbEpisodeMapper::PAGE_SIZE} a page.
 *
 * Every series' first page goes out in one batch, and the further pages a first page announces
 * in a second, so a batch runs at the client's concurrency under its limiter. A named alternate
 * that lists no episode is answered as not found, so the caller falls back to Aired.
 *
 * A season's plot is a `/seasons/{id}/translations/{language}` request of its own, sent for the
 * listed seasons whose record names the language, and the season's name in that language rides
 * the same answer, so a season with no plot in the language keeps no name either. An episode's crew is on its own record alone, one
 * request per episode, so it is not asked.
 */
final readonly class TvdbEpisodes implements MetadataProviderEpisodes
{
    /**
     * The most pages of one list a first page may announce, 100,000 episodes, several times the
     * longest series TheTVDB holds. A first page that announces more is a broken answer, and
     * believing it would send a request for each page it names.
     */
    public const int PAGE_CAP = 200;

    public function __construct(
        private TvdbClient $client,
        private TvdbLocale $locale,
    ) {}

    public function types(): array
    {
        return [TvdbModule::TYPE];
    }

    public function episodes(Connection $connection, array $requests, MetadataProviderPass $pass): array
    {
        $credential = TvdbCredential::forConnectionKey($connection->apiKey);
        $out = [];
        $paths = [];
        foreach ($requests as $key => $request) {
            $id = trim($request['id']);
            if (preg_match('/^[1-9]\d*$/', $id) !== 1) {
                $out[$key] = self::failure('TVDB holds no series under "' . $id . '".', MetadataProviderFailure::NotFound, LogLevel::Debug);
                continue;
            }
            $paths[$key] = '/series/' . $id . '/episodes/' . rawurlencode(TvdbEpisodeMapper::seasonType($request['order'])) . '/' . rawurlencode($this->locale->language($request['locale']));
        }

        /** @var array<int, list<array<array-key, mixed>>> $pages */
        $pages = [];
        $firsts = $this->client->getMany($credential, array_map(static fn(string $path): array => ['path' => $path, 'query' => ['page' => '0']], $paths), $pass);
        $rest = [];
        $owners = [];
        foreach ($firsts as $key => $answer) {
            if ($answer->isFailure()) {
                $out[$key] = $answer;
                continue;
            }
            $pageCount = TvdbEpisodeMapper::pageCount($answer->getValue());
            if ($pageCount > self::PAGE_CAP) {
                $out[$key] = self::failure(sprintf('TVDB announced %d pages of episodes at %s, past the %d Tabularr reads.', $pageCount, $paths[$key], self::PAGE_CAP), MetadataProviderFailure::BadAnswer);
                continue;
            }
            $pages[$key] = [$answer->getValue()];
            for ($page = 1; $page < $pageCount; $page++) {
                $owners[] = $key;
                $rest[] = ['path' => $paths[$key], 'query' => ['page' => (string) $page]];
            }
        }
        foreach ($this->client->getMany($credential, $rest, $pass) as $index => $answer) {
            $key = $owners[$index];
            if (isset($out[$key])) {
                continue;
            }
            if ($answer->isFailure()) {
                $out[$key] = $answer;
                continue;
            }
            $pages[$key][] = $answer->getValue();
        }

        $pages = array_diff_key($pages, $out);
        ['plots' => $plots, 'names' => $names, 'failures' => $failures] = $this->seasonPlots($credential, $requests, $pages, $pass);
        foreach ($pages as $key => $answers) {
            if (isset($failures[$key])) {
                $out[$key] = $failures[$key];
                continue;
            }
            $order = $requests[$key]['order'];
            $list = TvdbEpisodeMapper::list($answers, $order, $plots[$key] ?? [], $names[$key] ?? []);
            $out[$key] = $list->episodes === [] && $order->id !== ''
                ? self::failure('TVDB lists no episode in ' . $order->name . ' for series ' . trim($requests[$key]['id']) . '.', MetadataProviderFailure::NotFound, LogLevel::Debug)
                : Result::successWithObject($list, '', LogLevel::Debug);
        }
        ksort($out);

        /** @var array<int, Result<MetadataProviderEpisodeList>> */
        return $out;
    }

    /**
     * The plot and the name of each listed season that has a plot in the requested language, by
     * request and season number. A season TheTVDB answers with an error keeps neither. A series
     * whose season TheTVDB did not answer fails whole, so its stored list stays until the next fetch.
     *
     * @param array<int, array{id: string, order: MetadataProviderEpisodeOrder, seasons: list<int>, locale: MetadataProviderLocale, placesOnly?: bool}> $requests
     * @param array<int, list<array<array-key, mixed>>> $pages
     * @return array{plots: array<int, array<int, string>>, names: array<int, array<int, string>>, failures: array<int, Result<array<array-key, mixed>>>}
     */
    private function seasonPlots(TvdbCredential $credential, array $requests, array $pages, MetadataProviderPass $pass): array
    {
        $sends = [];
        $owners = [];
        foreach ($pages as $key => $answers) {
            if ($requests[$key]['placesOnly'] ?? false) {
                continue;
            }
            $language = $this->locale->language($requests[$key]['locale']);
            foreach (TvdbEpisodeMapper::seasonPlotIds($answers, $requests[$key]['order'], $language) as $season => $seasonId) {
                $owners[] = ['key' => $key, 'season' => $season];
                $sends[] = ['path' => '/seasons/' . rawurlencode($seasonId) . '/translations/' . rawurlencode($language), 'query' => []];
            }
        }

        $plots = [];
        $names = [];
        $failures = [];
        foreach ($this->client->getMany($credential, $sends, $pass) as $index => $answer) {
            ['key' => $key, 'season' => $season] = $owners[$index];
            if ($answer->isSuccess()) {
                $translation = Cast::toStringKeyedArray($answer->getValue()['data'] ?? null);
                $plots[$key][$season] = trim(Cast::toString($translation['overview'] ?? null));
                $names[$key][$season] = trim(Cast::toString($translation['name'] ?? null));
            } elseif (!in_array($answer->getFailureReason(), [MetadataProviderFailure::NotFound, MetadataProviderFailure::BadAnswer], true)) {
                $failures[$key] = $answer;
            }
        }

        return ['plots' => $plots, 'names' => $names, 'failures' => $failures];
    }

    /** @return Result<never> */
    private static function failure(string $message, MetadataProviderFailure $reason, LogLevel $level = LogLevel::Warning): Result
    {
        return Result::invalidArgumentFailure($message, $level, $reason)->withCategory(LogCategory::forClass(self::class));
    }
}
