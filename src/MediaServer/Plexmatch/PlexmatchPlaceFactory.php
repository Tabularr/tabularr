<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Connections\Registry\Connection;

/** Makes a place of a series from what its server said of it. */
class PlexmatchPlaceFactory
{
    public function create(Connection $connection, string $baseUrl, PlexmatchReader $reader, PlexmatchLibrary $library, PlexmatchShow $show): PlexmatchPlace
    {
        $order = $show->order !== '' ? $show->order : $library->defaultOrder;
        $listed = array_find($show->orders, static fn(array $one): bool => $one['id'] === $order);

        return new PlexmatchPlace($connection, $baseUrl, $reader, $library, $show, $order, $listed['name'] ?? $order, $reader->tmdbOrder($order));
    }
}
