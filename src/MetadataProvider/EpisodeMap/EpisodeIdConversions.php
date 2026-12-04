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
 * when it changes or after the refetch age.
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
            foreach ($port->episodeIds($context->connection, $requests, $context->pass) as $index => $answer) {
                if ($answer->isSuccess()) {
                    $answers[] = ['matchId' => $due->getValue()[$index]['matchId'], 'from' => $requests[$index]['episodeId'], 'id' => $answer->getValue()];
                } elseif ($answer->getFailureReason() === MetadataProviderFailure::NotFound) {
                    $answers[] = ['matchId' => $due->getValue()[$index]['matchId'], 'from' => $requests[$index]['episodeId'], 'id' => ''];
                }
            }
            $this->repository->saveConversions($answers)->log($this->resultHandler, __METHOD__);
        }
    }
}
