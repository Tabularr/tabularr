<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpIndex;

/**
 * The section list of the help's page list, in the shape `_shell.php` reads: Start Here, then one
 * section per help group.
 *
 * @var HelpIndex $sectionsIndex The index whose groups become sections.
 */

/** @var array<string, array{title: string, icon: Icon|string, description: string, tag?: string, group?: string}> $shellSections */
$shellSections = [];
if ($sectionsIndex->startPages() !== []) {
    $shellSections['start-here'] = ['title' => 'Start Here', 'icon' => Icon::HelpStartHere, 'description' => 'The pages a new install needs first.'];
}
foreach ($sectionsIndex->sections as $section) {
    foreach ($section->groups as $group) {
        $shellSections[$section->slug . '-' . $group->slug] = [
            'title'       => $group->title,
            'icon'        => $group->icon,
            'description' => $group->description,
            'tag'         => $section->title,
        ];
    }
}
require __DIR__ . '/../settings/_shell.php';
