<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\ListWords;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\MetadataProvider\NextEpisode\NextEpisode;
use App\MetadataProvider\NextEpisode\NextEpisodeFit;
use App\MetadataProvider\NextEpisode\NextEpisodeRepository;
use App\MetadataProvider\NextEpisode\NextEpisodeUpkeep;
use DateTimeImmutable;

/**
 * What a series' Order tab says of its next episode, where a media server will not match it by
 * its number. It says so from 30 days before the episode airs.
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
        $today ??= new DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $next = $this->repository->toWarnOf(
            $titleId,
            $this->upkeep->service(),
            $today->format('Y-m-d'),
            $today->modify('+' . SettingsRegistry::NEXT_EPISODE_WARNING_DAYS . ' days')->format('Y-m-d'),
        );
        if ($next->isFailure()) {
            return $next;
        }
        $episode = $next->getValue();
        if (!$episode instanceof NextEpisode) {
            return Result::successWithString('', 'Nothing to warn of.', LogLevel::Debug);
        }
        $servers = $this->series->serversOf([$titleId]);
        if ($servers->isFailure()) {
            return $servers;
        }

        return Result::successWithString(self::sentence($episode, $dates, array_map(
            static fn(string $type): string => ConnectionTypes::find($type)->label ?? $type,
            $servers->getValue()[$titleId] ?? [],
        )), 'Warning read.', LogLevel::Debug);
    }

    /** @return Result<int> */
    public function hide(int $titleId): Result
    {
        return $this->repository->hide($titleId, $this->upkeep->service());
    }

    /** @param list<string> $servers */
    private static function sentence(NextEpisode $episode, DateFormatter $dates, array $servers): string
    {
        $airs = sprintf('The next episode airs %s as %s.', $dates->onDay($episode->date), $episode->number);
        $there = $episode->fit === NextEpisodeFit::Missing
            ? $episode->order . ' does not list it'
            : sprintf('%s has it at %s', $episode->order, $episode->place);

        return $airs . ' ' . $there . ($servers === [] ? '.' : sprintf(', so %s will not match it by that number.', ListWords::joined($servers)));
    }
}
