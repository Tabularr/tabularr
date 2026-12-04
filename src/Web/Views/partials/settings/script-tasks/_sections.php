<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpSubject;

/**
 * The section list of the Script Tasks settings page, in the shape `_shell.php` reads.
 *
 * The list partial requires it, because every refresh renders the section again with its
 * header.
 */

/** @var array<string, array{title: string, icon: Icon|string, description: string, tag?: string, dev?: bool, help?: string}> $shellSections */
$shellSections = [
    'script-tasks' => ['title' => 'Script Tasks', 'icon' => Icon::ScriptTasksPage, 'description' => 'Each PHP file in the tasks folder, with what its check found.', 'help' => HelpSubject::ScriptTaskStates->topic()],
];
// An empty list has no states to explain, and its own line opens the guide that writes a script.
if (($rows ?? []) === []) {
    unset($shellSections['script-tasks']['help']);
}
require __DIR__ . '/../_shell.php';
