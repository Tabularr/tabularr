<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * The kind of item whose monitored flag a media manager keeps, named by the product that
 * keeps it. Sonarr monitors episodes, Radarr movies and Lidarr albums.
 *
 * The adapter of each media manager decides its kind. The value is what
 * `media_file_unmonitored_items.target` stores.
 */
enum MonitorTarget: string
{
    case Episode = 'episode';
    case Movie = 'movie';
    case Album = 'album';
}
