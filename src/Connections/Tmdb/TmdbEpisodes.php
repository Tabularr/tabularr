<?php

declare(strict_types=1);

namespace App\Connections\Tmdb;

use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MetadataProvider\MetadataProviderEpisodeIds;
use App\MetadataProvider\MetadataProviderEpisodes;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * TMDB's seasons and episodes. Aired and Absolute read the series' own seasons, up to
 * {@see TmdbEpisodeMapper::SEASON_APPEND_CAP} of them on one `/tv/{id}` request as `season/N`
 * appends. Any other order is one `/tv/episode_group/{id}` request, and its series' seasons are
 * asked too, unless only the places are wanted, because a group's episodes carry no crew.
 *
 * An episode id converts through `/find/{id}`, one request per id.
 *
 * Every request of every series in a call goes out through one {@see TmdbClient::getMany()}, so
 * a batch runs at the client's concurrency under its limiter.
 */
final readonly class TmdbEpisodes implements MetadataProviderEpisodes, MetadataProviderEpisodeIds
{
    public function __construct(private TmdbClient $client) {}

    public function types(): array
    {
        return [TmdbModule::TYPE];
    }

    public function episodes(Connection $connection, array $requests, MetadataProviderPass $pass): array
    {
        $sends = [];
        $owners = [];
        $out = [];
        foreach ($requests as $key => $request) {
            $id = trim($request['id']);
            if (preg_match('/^\d+$/', $id) !== 1) {
                $out[$key] = self::failure('TMDB holds no series under "' . $id . '".', MetadataProviderFailure::NotFound, LogLevel::Debug);
                continue;
            }
            $language = $request['locale']->language;
            if ($request['order']->id !== '') {
                $owners[] = ['key' => $key, 'group' => true];
                $sends[] = ['path' => '/tv/episode_group/' . rawurlencode($request['order']->id), 'query' => ['language' => $language]];
                if ($request['placesOnly'] ?? false) {
                    continue;
                }
            }
            foreach (array_chunk($request['seasons'], TmdbEpisodeMapper::SEASON_APPEND_CAP) as $chunk) {
                $owners[] = ['key' => $key, 'group' => false];
                $sends[] = [
                    'path'  => '/tv/' . $id,
                    'query' => [
                        'append_to_response' => implode(',', array_map(static fn(int $season): string => 'season/' . $season, $chunk)),
                        'language'           => $language,
                    ],
                ];
            }
            $out[$key] ??= null;
        }

        /** @var array<int, array<array-key, mixed>> $groups */
        $groups = [];
        /** @var array<int, list<array<array-key, mixed>>> $seasons */
        $seasons = [];
        foreach ($this->client->getMany(TmdbCredential::forConnectionKey($connection->apiKey), $sends, $pass) as $index => $answer) {
            ['key' => $key, 'group' => $group] = $owners[$index];
            if (($out[$key] ?? null) instanceof Result) {
                continue;
            }
            if ($answer->isFailure()) {
                // A group stands without its crew, unless TMDB did not answer at all.
                $crewOnly = !$group && $requests[$key]['order']->id !== '';
                if (!$crewOnly || !in_array($answer->getFailureReason(), [MetadataProviderFailure::NotFound, MetadataProviderFailure::BadAnswer], true)) {
                    $out[$key] = $answer;
                }
                continue;
            }
            if ($group) {
                $groups[$key] = $answer->getValue();
            } else {
                $seasons[$key][] = $answer->getValue();
            }
        }

        foreach ($requests as $key => $request) {
            if (($out[$key] ?? null) instanceof Result) {
                continue;
            }
            $list = $request['order']->id !== ''
                ? TmdbEpisodeMapper::groupList($groups[$key] ?? [], $request['order'], TmdbEpisodeMapper::crewByEpisode($seasons[$key] ?? []))
                : TmdbEpisodeMapper::airedList($seasons[$key] ?? [], $request['order']);
            $out[$key] = Result::successWithObject($list, '', LogLevel::Debug);
        }
        ksort($out);

        /** @var array<int, Result<\App\MetadataProvider\Models\MetadataProviderEpisodeList>> */
        return array_filter($out, static fn(?Result $result): bool => $result !== null);
    }

    public function convertsFrom(): ExternalIdScheme
    {
        return ExternalIdScheme::Tvdb;
    }

    public function episodeIds(Connection $connection, array $requests, MetadataProviderPass $pass): array
    {
        $sends = array_map(static fn(array $request): array => [
            'path'  => '/find/' . rawurlencode($request['episodeId']),
            'query' => ['external_source' => ExternalIdScheme::Tvdb->value . '_id'],
        ], $requests);
        $out = [];
        foreach ($this->client->getMany(TmdbCredential::forConnectionKey($connection->apiKey), $sends, $pass) as $key => $answer) {
            $out[$key] = $answer->isFailure()
                ? $answer
                : Result::successWithString(TmdbEpisodeMapper::foundEpisodeId($answer->getValue(), $requests[$key]['seriesId']), '', LogLevel::Debug);
        }

        return $out;
    }

    /** @return Result<never> */
    private static function failure(string $message, MetadataProviderFailure $reason, LogLevel $level = LogLevel::Warning): Result
    {
        return Result::invalidArgumentFailure($message, $level, $reason)->withCategory(LogCategory::forClass(self::class));
    }
}
