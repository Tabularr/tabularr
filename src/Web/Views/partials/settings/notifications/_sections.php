<?php
declare(strict_types=1);

use App\Web\Config\Icon;

/**
 * The section list of the Notifications settings page, in the shape `_shell.php` reads.
 *
 * The list partial requires it, because every refresh renders the section again with its
 * header.
 */

/** @var array<string, array{title: string, icon: Icon|string, description: string, tag?: string, dev?: bool}> $shellSections */
$shellSections = [
    'targets' => ['title' => 'Targets', 'icon' => Icon::NotificationsPage, 'description' => 'Each target receives the events it subscribes to, narrowed by their conditions.'],
];
require __DIR__ . '/../_shell.php';
