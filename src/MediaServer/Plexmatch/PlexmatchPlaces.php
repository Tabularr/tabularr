<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\MediaServerPause;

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
