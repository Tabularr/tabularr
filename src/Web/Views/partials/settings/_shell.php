<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\ExperimentalNotice;
use App\Web\Presenters\LearnMore;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * Defines the helpers a settings page on the shell renders its sections with, in the same
 * `require`-a-partial-that-defines-closures shape as `_advanced.php`. The contract is
 * docs/SETTINGS_UI.md and the numbers are the component sheet's.
 *
 * The page sets `$shellSections` before the require: an ordered map of section id to
 * `['title' => …, 'icon' => Icon::Case or 'fa-…', 'description' => …, 'tag' => …,
 * 'experimental' => bool, 'dev' => bool, 'advanced' => bool, 'group' => …, 'help' => …]`, with the last six optional.
 * `experimental` draws the Experimental badge after the title and its tag. `shellTag`
 * and `shellGroup` are what the desktop app shows in place of `tag` and `group`. One list feeds
 * both the section headers and the rail, so a section cannot be on the page and missing from
 * it. Sections that share a `group` stand under its heading in the rail. A description is plain
 * text, except a name it marks through `OptionName::html()`, which shows in semibold. `help`
 * names the help topic whose page answers what the section asks of a person, such as
 * `HelpSubject::ScriptTasksOff->topic()`, and the description ends in its Learn More link,
 * which draws only while a page claims the topic. See docs/HELP_PAGES.md.
 *
 * `$sectionHead(string $id, string $actionsHtml = ''): string` renders a section's header:
 * the icon tile, the title with its tag, the description and any actions. The partial
 * writes the `<section>` and the `.card` around it, so the rows stay
 * plain markup the view-source guards can read.
 *
 * `$shellRail(): string` renders the "On this page" rail with one link per section. The Show
 * advanced switch sits in the page header, from `_advanced.php`.
 */

/** @var array<string, array{title: string, icon: \App\Web\Config\Icon|string, description: string, tag?: string, shellTag?: string, experimental?: bool, dev?: bool, advanced?: bool, group?: string, shellGroup?: string, help?: string}> $shellSections */
$shellSections = $shellSections ?? [];


/**
 * @param string $id          The section's key in `$shellSections`, which is also its element id.
 * @param string $actionsHtml Pre-built markup for the header's action slot, escaped by the caller.
 */
$shellHelpTopics = $helpTopics ?? null;
$sectionHead = static function (string $id, string $actionsHtml = '') use ($shellSections, $shellHelpTopics): string {
    $section = $shellSections[$id] ?? ['title' => $id, 'icon' => 'fa-circle', 'description' => ''];
    // A catalog icon renders through its own classes; a glyph the catalog does not own is a
    // bare FontAwesome name.
    $iconClasses = ViewEscape::escape($section['icon'] instanceof Icon
        ? $section['icon']->classes()
        : 'fa-solid ' . $section['icon']);
    $tag = '';
    if (($section['tag'] ?? '') !== '') {
        $tone = ($section['dev'] ?? false) ? BadgeTone::Warning : BadgeTone::Neutral;
        $tag = ' ' . Badge::html($section['tag'], $tone, small: true);
        if (isset($section['shellTag'])) {
            $tag = ' <span class="settings-in-browser">' . Badge::html($section['tag'], $tone, small: true) . '</span>'
                . '<span class="settings-in-desktop">' . Badge::html($section['shellTag'], $tone, small: true) . '</span>';
        }
    }
    if ($section['experimental'] ?? false) {
        $tag .= ExperimentalNotice::badge();
    }
    $learnMore = ($section['help'] ?? '') !== '' ? LearnMore::html($section['help'], $shellHelpTopics) : '';
    $description = $section['description'] !== ''
        ? '<p>' . OptionName::keepMarks($section['description']) . ($learnMore !== '' ? ' ' . $learnMore : '') . '</p>'
        : '';
    $actions = $actionsHtml !== '' ? '<div class="settings-section-actions">' . $actionsHtml . '</div>' : '';

    return '<header class="settings-section-head">'
        . '<span class="icon-tile icon-tile--sm' . (($section['dev'] ?? false) ? ' icon-tile--warning' : '') . '"><i class="' . $iconClasses . '" aria-hidden="true"></i></span>'
        . '<div class="settings-section-text"><h2>' . ViewEscape::escape($section['title']) . $tag . '</h2>' . $description . '</div>'
        . $actions
        . '</header>';
};

$shellRail = static function () use ($shellSections): string {
    $links = '';
    $group = '';
    foreach ($shellSections as $id => $section) {
        // A run of sections that share a group goes under its heading, and a section after
        // the run that has none follows a rule.
        $sectionGroup = $section['group'] ?? '';
        if ($sectionGroup !== $group) {
            $heading = ViewEscape::escape($sectionGroup);
            if (isset($section['shellGroup'])) {
                $heading = '<span class="settings-in-browser">' . ViewEscape::escape($sectionGroup) . '</span>'
                    . '<span class="settings-in-desktop">' . ViewEscape::escape($section['shellGroup']) . '</span>';
            }
            $links .= $sectionGroup !== ''
                ? '<div class="settings-rail-group">' . $heading . '</div>'
                : '<div class="section-nav-sep" role="presentation"></div>';
            $group = $sectionGroup;
        }
        $dev = ($section['dev'] ?? false) ? ' ' . Badge::html('Dev', BadgeTone::Warning, small: true) : '';
        $advanced = ($section['advanced'] ?? false) ? ' data-advanced' : '';
        $links .= '<a class="section-nav-item section-nav-item--sm section-nav-item--strip-narrow settings-rail-link" href="#' . ViewEscape::escape($id) . '"' . $advanced . '>' . ViewEscape::escape($section['title']) . $dev . '</a>';
    }
    return '<nav class="settings-rail" aria-label="On this page" data-settings-rail>'
        . '<div class="settings-rail-title">On this page</div>'
        . $links
        . '</nav>';
};
