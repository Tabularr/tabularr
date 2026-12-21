<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Config\Model\PathMapper;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\MediaServerPause;
use App\MediaServer\Notify\RescanConnections;

/**
 * Asks every Plex server that holds a series how it shows it now.
 *
 * One run uses one of these, because it keeps what the libraries said.
 */
final class PlexmatchPlaces
{
    /** @var array<string, array<array-key, PlexmatchLibrary>> by connection */
    private array $libraries = [];

    public function __construct(
        private readonly PlexmatchReaders $readers,
        private readonly ConnectionRegistry $connections,
        private readonly PlexmatchSeriesRepository $series,
        private readonly PlexmatchPlaceFactory $factory,
        private readonly ResultHandler $resultHandler,
        private readonly MediaServerPause $pause,
        private readonly RescanConnections $rescanConnections,
    ) {}

    /**
     * The series wherever a server still holds it, and whether every server that held it said it
     * does no more. A server that does not answer is a failure, because the file holds one numbering
     * and has to fit every one of them.
     *
     * @return Result<array{places: list<PlexmatchPlace>, gone: bool}>
     */
    public function of(int $titleId): Result
    {
        $items = $this->series->items($titleId);
        if ($items->isFailure()) {
            return $items;
        }
        $places = [];
        $asked = 0;
        foreach ($items->getValue() as $item) {
            $connection = $this->connections->getConnection($item['connection']);
            $reader = $connection === null ? null : $this->readers->forType($connection->type);
            if ($connection === null || $reader === null || !$connection->isUsable()) {
                continue;
            }
            // A paused server's stored ids name the earlier server's series.
            $paused = $this->pause->reasonForKey($connection->id, $connection->name);
            if ($paused !== '') {
                return Result::dependencyFailure($paused, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $baseUrl = $this->connections->buildConnectionBaseUrl($connection);
            $libraries = $this->librariesOf($connection, $baseUrl, $reader);
            $show = $libraries->isFailure() ? $libraries : $reader->show($connection, $baseUrl, $item['remote_id'])->log($this->resultHandler, __METHOD__);
            if ($show->isFailure()) {
                return Result::dependencyFailure(LogText::name($connection->name) . ' did not answer.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->withCause($show);
            }
            $asked++;
            $found = $show->getValue();
            $library = $found instanceof PlexmatchShow ? $libraries->getValue()[$found->libraryKey] ?? null : null;
            if ($found instanceof PlexmatchShow && $library !== null) {
                $places[] = $this->factory->create($connection, $baseUrl, $reader, $library, $found);
            }
        }

        return Result::successWithArray(['places' => $places, 'gone' => $places === [] && $asked > 0], '', LogLevel::Debug);
    }

    /**
     * The Plex libraries whose own folder holds the folder of a series that no Plex server lists yet,
     * each with the order it gives a series it adds, because Plex adds the series in that order at
     * its first library scan of the folder and reads the series' `.plexmatch` in the same scan. Only
     * the media servers the series' library path names are asked, and none whose last sync found the
     * series matched to another work, because Plex lists it there already. Only a library a sync has
     * read in full counts, because the series is not stored as one of its items only when the
     * library did not list it then, and a series Plex lists has a watch history to keep. A server
     * that does not answer is a failure, as in {@see of()}.
     *
     * @return Result<list<PlexmatchPlace>>
     */
    public function covering(int $titleId, string $titlePath): Result
    {
        $elsewhere = $this->series->matchedToAnotherWork($titleId);
        if ($elsewhere->isFailure()) {
            return $elsewhere;
        }
        $places = [];
        foreach ($this->rescanConnections->covering([$titlePath], mediaManagers: false) as $connection) {
            $reader = $this->readers->forType($connection->type);
            if ($reader === null || in_array($connection->id, $elsewhere->getValue(), true)) {
                continue;
            }
            $paused = $this->pause->reasonForKey($connection->id, $connection->name);
            if ($paused !== '') {
                return Result::dependencyFailure($paused, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $read = $this->series->readLibraries($connection->id);
            if ($read->isFailure()) {
                return $read;
            }
            if ($read->getValue() === []) {
                continue;
            }
            $baseUrl = $this->connections->buildConnectionBaseUrl($connection);
            $libraries = $this->librariesOf($connection, $baseUrl, $reader);
            if ($libraries->isFailure()) {
                return Result::dependencyFailure(LogText::name($connection->name) . ' did not answer.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->withCause($libraries);
            }
            $folders = (new PathMapper($connection->pathMappings))->toRemoteCandidates($titlePath);
            foreach ($libraries->getValue() as $library) {
                if (in_array((string) $library->key, $read->getValue(), true) && $library->holdsFolder($folders) !== null) {
                    $places[] = $this->factory->create($connection, $baseUrl, $reader, $library, PlexmatchShow::notListed($library->key));
                }
            }
        }

        return Result::successWithArray($places, '', LogLevel::Debug);
    }

    /** @return Result<array<array-key, PlexmatchLibrary>> */
    private function librariesOf(Connection $connection, string $baseUrl, PlexmatchReader $reader): Result
    {
        if (!isset($this->libraries[$connection->id])) {
            $read = $reader->libraries($connection, $baseUrl)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return $read;
            }
            $this->libraries[$connection->id] = $read->getValue();
        }

        return Result::successWithArray($this->libraries[$connection->id], '', LogLevel::Debug);
    }
}
