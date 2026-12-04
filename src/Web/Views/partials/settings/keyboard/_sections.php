<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Config\KeyboardShortcutGroup;

/**
 * The section list of the Keyboard settings page, one section per command group, in the shape
 * `_shell.php` reads.
 *
 * The list partial requires it, because every save renders the sections again with their headers.
 */

/** @var array<string, array{title: string, icon: Icon|string, description: string}> $shellSections */
$shellSections = [];
foreach (KeyboardShortcutGroup::cases() as $group) {
    $shellSections[$group->value] = ['title' => $group->label(), 'icon' => $group->icon(), 'description' => $group->description()];
}
require __DIR__ . '/../_shell.php';
