<?php
declare(strict_types=1);

/**
 * The section list of the Schedules settings page, in the shape `_shell.php` reads. The page
 * and the list partial both require it, because every mutation renders the section again.
 */

/** @var array<string, array{title: string, icon: \App\Web\Config\Icon|string, description: string, tag?: string, dev?: bool}> $shellSections */
$shellSections = [
    'user-schedules' => ['title' => 'Your Schedules', 'icon' => 'fa-user-gear', 'description' => 'Each runs one task with the presets and folders you saved.'],
];
require __DIR__ . '/../_shell.php';
