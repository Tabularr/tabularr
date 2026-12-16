<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Connections\Registry\Connection;
use App\Connections\Servarr\Clients\SonarrSeriesTypeClient;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\MediaManager\MediaManagerSeriesTypeSource;

/** Reads the type Sonarr gives a series, for one title folder or for every series of a connection. */
final readonly class SonarrSeriesTypes implements MediaManagerSeriesTypeSource
{
    public function __construct(
        private ServarrProcessor $processor,
        private ServarrConnectionContextFactory $contexts,
        private SonarrSeriesTypeClient $client,
    ) {}

    public function types(): array
    {
        return ['sonarr'];
    }

    public function typeOfSeries(string $titlePath): Result
    {
        return $this->processor->seriesType($titlePath);
    }

    public function typesOfAllSeries(Connection $connection): Result
    {
        $context = $this->contexts->fromConnection($connection);

        return $context === null
            ? Result::dependencyFailure(LogText::name($connection->name) . ' has no address to read its series from.')
            : $this->client->fetchAll($context);
    }
}
