<?php

declare(strict_types=1);

namespace App\MediaManager\SeriesTypes;

use App\Config\Model\SonarrSeriesType;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionsNotRead;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaManager\MediaManagerSeriesTypeSource;
use App\MediaManager\MediaManagerSeriesTypeSources;

/**
 * The type Sonarr gives each series, which {@see SeriesTypeRepository} stores, read from Sonarr
 * where the library does not hold it yet.
 *
 * A sync of a series stores its type. The rows an update of Tabularr left without one are filled
 * by the maintenance run through {@see fillOwed()}, with one request to each Sonarr, and a rename
 * that reaches a series first reads that one series through {@see of()}, so no episode is named
 * with the wrong format while the rest wait.
 */
class SeriesTypes
{
    public function __construct(
        private readonly SeriesTypeRepository $stored,
        private readonly MediaManagerSeriesTypeSources $sources,
        private readonly MediaManagerPathRouter $router,
        private readonly ConnectionRegistry $connections,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The type of the series at a title folder, read from its Sonarr when the library does not hold
     * it. It is Standard for a folder no Sonarr manages and for one its Sonarr does not find and is not
     * recorded to hold now. A failure says why the type is not known, and nothing may be named by a
     * guess then. A series the library has a record of and its Sonarr does not find is such a
     * failure, because a wrong path mapping or a folder that just moved answers that way too.
     *
     * @return Result<SonarrSeriesType>
     */
    public function of(string $titlePath): Result
    {
        $held = $this->stored->heldAt($titlePath)->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return $held;
        }
        $series = $held->getValue();
        if ($series === null || !$series->isOwed()) {
            return Result::successWithObject($series->type ?? SonarrSeriesType::Standard, 'The type of the series is known.', LogLevel::Debug);
        }
        $source = $this->router->serviceFor($this->sources, $titlePath, 'typeOfSeries');
        if (!$source instanceof MediaManagerSeriesTypeSource) {
            return Result::dependencyFailure('No media manager covers this series.', LogLevel::Debug);
        }
        $read = $source->typeOfSeries($titlePath)->log($this->resultHandler, __METHOD__);
        if ($read->isNoOp()) {
            if ($series->recorded) {
                return Result::dependencyFailure(NameMark::fromStars('Sonarr does not find the series at this folder. Run *Scan & Update* on the folder, or check the path mappings of the Sonarr connection.'), LogLevel::Debug);
            }

            return Result::successWithObject(SonarrSeriesType::Standard, 'The media manager does not hold the series.', LogLevel::Debug);
        }
        if ($read->isFailure()) {
            return $read;
        }
        $this->stored->store($series->mediaTitleId, $series->connectionId, $read->getValue())->log($this->resultHandler, __METHOD__);

        return $read;
    }

    /**
     * Fills the type of every series that has none, with one request to each Sonarr that manages
     * such a series, and counts them. A Sonarr the connection monitor holds unavailable is left
     * out, and one that does not answer is added to `$notRead`, so neither fails the fill. One
     * the run could not read before, which `$already` holds, is not asked again.
     *
     * @return Result<int>
     */
    public function fillOwed(ConnectionReach $reach, ConnectionsNotRead $notRead, ConnectionsNotRead $already): Result
    {
        $owing = $this->stored->connectionsOwingTypes();
        if ($owing->isFailure()) {
            return $owing;
        }
        $filled = 0;
        foreach ($owing->getValue() as $key => $connectionId) {
            $connection = $this->connections->getConnection((string) $key);
            $source = $connection === null ? null : $this->sources->forType($connection->type);
            if ($connection === null || $source === null || $already->has($connection->name) || $reach->heldUnavailable($connection, $notRead)) {
                continue;
            }
            $read = $source->typesOfAllSeries($connection)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                $failure = ConnectionFailure::of($read);
                if ($failure === null) {
                    return Result::dependencyFailure(ReaderMessage::of($read))->withCause($read);
                }
                $notRead->failed($connection, $failure);
                continue;
            }
            $stored = $this->stored->fill($connectionId, $read->getValue());
            if ($stored->isFailure()) {
                return $stored;
            }
            $filled += $stored->getValue();
        }

        return Result::successWithInt($filled, 'Read the type of ' . CountFormatter::withNoun($filled, 'series', 'series') . '.', $filled > 0 ? LogLevel::Info : LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
