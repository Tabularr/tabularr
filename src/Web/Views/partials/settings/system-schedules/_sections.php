<?php
declare(strict_types=1);

/**
 * The section list of the System Schedules settings page, in the shape `_shell.php` reads. The
 * page and the list partial both require it, because the list partial renders the section
 * again on every mutation.
 */

/** @var array<string, array{title: string, icon: \App\Web\Config\Icon|string, description: string, tag?: string, dev?: bool}> $shellSections */
$shellSections = [
    'system-schedules' => ['title' => 'Built-in Tasks', 'icon' => 'fa-server', 'description' => 'You can change when a built-in task runs, or pause it, from the menu at the end of its row. A built-in task cannot be renamed or deleted.'],
];
require __DIR__ . '/../_shell.php';
