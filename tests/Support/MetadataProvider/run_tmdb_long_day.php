<?php

declare(strict_types=1);

/**
 * Runs {@see \Tests\Support\MetadataProvider\TmdbLongDayFactory::read()} and prints what it read and the peak
 * heap as JSON, for a test that holds the read of a long day to the memory of a task worker.
 *
 * Usage: php -d memory_limit=<limit> run_tmdb_long_day.php <pages> <megabytes held beside the read>
 */

use Tests\Support\MetadataProvider\TmdbLongDayFactory;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

echo json_encode(TmdbLongDayFactory::read((int) ($argv[1] ?? 0), (int) ($argv[2] ?? 0))), "\n";
