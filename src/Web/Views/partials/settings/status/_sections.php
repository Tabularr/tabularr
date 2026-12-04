<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;

/**
 * The section list of the Status page, required by the page and by the health island,
 * so the two render the same headers and the list has one owner.
 *
 * The health island sets `$healthDescription` before requiring this file, because that
 * sentence says how many items need attention and only the island knows. The page never
 * renders the health header itself; it echoes the island the controller rendered.
 */

$healthDescription = Cast::toString($healthDescription ?? 'What needs attention right now. A dismissed item comes back if it happens again.');

$shellSections = [
    'health'  => ['title' => 'Health', 'icon' => Icon::Health, 'description' => $healthDescription],
    'storage' => ['title' => 'Storage', 'icon' => 'fa-hard-drive', 'description' => 'Where Tabularr keeps its data and how much is there. Directory sizes are the last measurement, not live values.'],
    'version' => ['title' => 'Version', 'icon' => Icon::StatusInfo, 'description' => 'What is installed, and its license.'],
    'runtime' => ['title' => 'Runtime', 'icon' => 'fa-microchip', 'description' => 'The software that this installation runs on.'],
    'updates' => ['title' => 'Updates', 'icon' => Icon::AppUpdates, 'description' => 'Whether something newer exists, and the channel this installation follows.'],
];
require __DIR__ . '/../_shell.php';
