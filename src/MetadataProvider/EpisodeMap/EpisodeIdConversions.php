<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

use App\Config\SettingsRegistry;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\MetadataProviderEpisodeIdsRegistry;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderSyncContext;
use App\MetadataProvider\MetadataProviderTitlesRegistry;

/**
 * Asks a provider which of its episodes another provider's id names, for the files the episode map
 * leaves without one of its episodes. See docs/METADATA_PROVIDERS.md "The episode map".
 *
 * It runs in a pass, over the series whose episodes that pass wrote, so it is part of a title's
 * first fill or of a refetch. An answer is kept on the map's row, and an id is asked again only
 * when it changes or after the refetch age. Each daily refresh also asks the ids of the series
 * whose ids were never asked, {@see askMissing()}, so a series that came before the conversions
 * were asked does not wait for its next refetch.
 */
class EpisodeIdConversions
{
    public function __construct(
        private readonly MetadataProviderEpisodeIdsRegistry $ports,
        private readonly MetadataProviderTitlesRegistry $titles,
        private readonly EpisodeMapBuilder $builder,
        private readonly EpisodeMapRepository $repository,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Asks the ids of the series a pass never asked any of, with a file Sonarr manages, the oldest
     * series first, until the refresh asked {@see SettingsRegistry::EPISODE_ID_CONVERSIONS_PER_REFRESH}
     * of them or the pass is over. Each series is asked at most
     * {@see SettingsRegistry::EPISODE_ID_CONVERSIONS_PER_TITLE} ids, as in any pass, and a series
     * whose ids the provider answered is never picked again, so the next refresh goes on with the rest.
     */
    public function askMissing(MetadataProviderSyncContext $context): void
    {
        if ($this->ports->forType($context->connection->type) === null) {
            return;
        }
        $titleIds = $this->repository->titlesNeverConverted($context->connection->type, $context->connectionId)->log($this->resultHandler, __METHOD__);
        if ($titleIds->isFailure()) {
            return;
        }
        $before = $context->stats->requests;
        foreach (array_chunk($titleIds->getValue(), SettingsRegistry::EPISODE_MAP_TITLE_CHUNK) as $chunk) {
            if ($context->pass->isOver() || $context->stats->requests - $before >= SettingsRegistry::EPISODE_ID_CONVERSIONS_PER_REFRESH) {
                return;
            }
            $this->ask($context, $chunk);
        }
    }

    /** @param list<int> $titleIds The series whose episodes the pass wrote. */
    public function ask(MetadataProviderSyncContext $context, array $titleIds): void
    {
        $port = $this->ports->forType($context->connection->type);
        if ($port === null || $titleIds === []) {
            return;
        }
        // The map decides what is left to ask, so it reads the episodes just written first.
        if ($this->builder->rebuild($titleIds)->log($this->resultHandler, __METHOD__)->isFailure()) {
            return;
        }
        $from = [];
        foreach ($this->titles->types() as $type) {
            if ($this->titles->forType($type)?->idScheme() === $port->convertsFrom()) {
                $from[] = $type;
            }
        }
        $askedBefore = DbClock::fromTimestamp((int) DbClock::parse(DbClock::now()) - SettingsRegistry::METADATA_PROVIDER_REFETCH_AGE_DAYS * 86400);
        foreach (array_chunk($titleIds, SettingsRegistry::EPISODE_MAP_TITLE_CHUNK) as $chunk) {
            if ($context->pass->isOver()) {
                return;
            }
            $due = $this->repository->conversionsDue(array_values($chunk), $context->connection->type, $context->connectionId, $from, $askedBefore)->log($this->resultHandler, __METHOD__);
            if ($due->isFailure() || $due->getValue() === []) {
                continue;
            }
            $requests = array_map(static fn(array $row): array => ['seriesId' => $row['seriesId'], 'episodeId' => $row['episodeId']], $due->getValue());
            $context->stats->requests += count($requests);
            $answers = [];
            $linked = [];
            foreach ($port->episodeIds($context->connection, $requests, $context->pass) as $index => $answer) {
                if ($answer->isSuccess()) {
                    $linked[] = $due->getValue()[$index]['titleId'];
                    $answers[] = ['matchId' => $due->getValue()[$index]['matchId'], 'from' => $requests[$index]['episodeId'], 'id' => $answer->getValue()];
                } elseif ($answer->getFailureReason() === MetadataProviderFailure::NotFound) {
                    $answers[] = ['matchId' => $due->getValue()[$index]['matchId'], 'from' => $requests[$index]['episodeId'], 'id' => ''];
                }
            }
            if ($this->repository->saveConversions($answers)->log($this->resultHandler, __METHOD__)->isSuccess()) {
                // The links match a series' files only once its map is built with them, which the scan's merge of these series does.
                $context->stats->noteWritten(array_values(array_unique($linked)));
            }
        }
    }
}
