<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Config\Model\SonarrSeriesType;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Reads the type a media manager gives a series, Standard, Daily, or Anime, which decides the
 * naming format of its episodes.
 *
 * {@see MediaManagerSeriesTypeSources} holds one service per type that has series types, and
 * {@see \App\MediaManager\SeriesTypes\SeriesTypes} asks it for the series whose type the library
 * does not hold yet.
 */
interface MediaManagerSeriesTypeSource extends ConnectionPort
{
    /**
     * The type of the series at a title folder. A no-op says the media manager does not hold the
     * series, and a failure says that it did not answer or answered no type.
     *
     * @return Result<SonarrSeriesType>
     */
    public function typeOfSeries(string $titlePath): Result;

    /**
     * The type of every series of one connection, by the media manager's ID of the series, in one
     * request.
     *
     * @return Result<array<int, SonarrSeriesType>>
     */
    public function typesOfAllSeries(Connection $connection): Result;
}
