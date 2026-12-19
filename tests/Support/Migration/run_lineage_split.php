<?php

declare(strict_types=1);

/**
 * Runs {@see \Tests\Support\Migration\LineageSplits::runRolledBack()} on the database its argument
 * names and prints the counts and the peak heap as JSON, for a test that holds the split to a batch.
 *
 * Usage: php -d memory_limit=<limit> run_lineage_split.php <database> [apart]
 *
 * With `apart`, the split gives each side file a line of its own over every item, as V358SideFileLines does.
 */

use Tests\Support\Migration\LineageSplits;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$result = LineageSplits::runRolledBack($argv[1] ?? '', ($argv[2] ?? '') === 'apart');
echo json_encode($result), "\n";
exit($result['ok'] ? 0 : 1);
