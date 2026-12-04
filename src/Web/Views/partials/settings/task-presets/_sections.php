<?php
declare(strict_types=1);

use App\Web\Config\Icon;

/**
 * The section list of the Task Presets settings page, in the shape `_shell.php` reads.
 *
 * The list partial requires it, because every refresh renders the section again with its
 * header.
 */

/** @var array<string, array{title: string, icon: Icon|string, description: string, tag?: string, dev?: bool}> $shellSections */
$shellSections = [
    'task-presets' => ['title' => 'Presets', 'icon' => Icon::TaskPresetsPage, 'description' => 'Every saved preset, grouped by the task it runs.'],
];
require __DIR__ . '/../_shell.php';
