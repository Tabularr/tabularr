<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpSubject;

/**
 * The section list of the Triggers settings page, in the shape `_shell.php` reads.
 *
 * The list partial requires it, because every refresh renders the section again with its
 * header.
 */

/** @var array<string, array{title: string, icon: Icon|string, description: string, tag?: string, dev?: bool, help?: string}> $shellSections */
$shellSections = [
    'triggers' => ['title' => 'Triggers', 'icon' => Icon::TriggersPage, 'description' => 'Each trigger runs one task with its presets, fired by one app with its own token.', 'help' => HelpSubject::TriggersFromOtherApps->topic()],
];
require __DIR__ . '/../_shell.php';
