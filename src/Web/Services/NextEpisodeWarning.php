<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DateFormatter;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\MetadataProvider\NextEpisode\NextEpisode;
use App\MetadataProvider\NextEpisode\NextEpisodeRepository;
use App\MetadataProvider\NextEpisode\NextEpisodeUpkeep;
use App\Web\Presenters\NextEpisodeText;
use DateTimeImmutable;

/**
 * What a series' Order tab and its card on Episode Matching say of its next episode, where a media
 * server will not match it by its number. They say so from 30 days before the episode airs.
 */
class NextEpisodeWarning
{
    public function __construct(
        private readonly NextEpisodeRepository $repository,
        private readonly NextEpisodeUpkeep $upkeep,
        private readonly EpisodeRenameRepository $series,
    ) {}

    /**
     * The sentence, or '' where there is nothing to warn of.
     *
     * @param DateFormatter $dates The request's, so the day follows the date format of Settings.
     * @param DateTimeImmutable|null $today The date now where none is given.
     * @return Result<string>
     */
    public function for(int $titleId, DateFormatter $dates, ?DateTimeImmutable $today = null): Result
    {
        $read = $this->episodesOf([$titleId], $today);
        if ($read->isFailure()) {
            return $read;
        }
        $next = $read->getValue()[$titleId] ?? null;

        return Result::successWithString($next === null ? '' : NextEpisodeText::sentence($next['episode'], $dates, $next['servers']), 'Warning read.', LogLevel::Debug);
    }

    /**
     * The next episode to warn of of each of these series, with the names of the media server
     * types that show it, by title, a series with nothing to warn of left out. It reads the
     * episodes and the servers once for all of them, so a page of series costs two queries.
     *
     * @param list<int> $titleIds At most a few hundred.
     * @param DateTimeImmutable|null $today The date now where none is given.
     * @return Result<array<int, array{episode: NextEpisode, servers: list<string>}>>
     */
    public function episodesOf(array $titleIds, ?DateTimeImmutable $today = null): Result
    {
        $today ??= new DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $next = $this->repository->toWarnOf(
            $titleIds,
            $this->upkeep->service(),
            $today->format('Y-m-d'),
            $today->modify('+' . SettingsRegistry::NEXT_EPISODE_WARNING_DAYS . ' days')->format('Y-m-d'),
        );
        if ($next->isFailure()) {
            return $next;
        }
        $episodes = $next->getValue();
        if ($episodes === []) {
            return Result::successWithArray([], 'Nothing to warn of.', LogLevel::Debug);
        }
        $servers = $this->series->serversOf(array_keys($episodes));
        if ($servers->isFailure()) {
            return $servers;
        }
        $warned = [];
        foreach ($episodes as $titleId => $episode) {
            $warned[$titleId] = [
                'episode' => $episode,
                'servers' => array_values(array_map(static fn(string $type): string => ConnectionTypes::find($type)->label ?? $type, $servers->getValue()[$titleId] ?? [])),
            ];
        }

        return Result::successWithArray($warned, 'Warnings read.', LogLevel::Debug);
    }

    /** @return Result<int> */
    public function hide(int $titleId): Result
    {
        return $this->repository->hide($titleId, $this->upkeep->service());
    }
}
