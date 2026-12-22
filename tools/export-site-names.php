<?php

declare(strict_types=1);

/**
 * Writes site/data/app-names.json, the app's names a website page references by id.
 *
 * A page writes `{setting:library_read_only}`, `{task:180b9ff0}` or `{page:Settings.General}`,
 * and the site renders the name this file holds, with the app's icon for a page or a task. A
 * page's `help` header names a page by its id in the file's `help_pages`, a dialog in `dialogs`
 * and a subject in `subjects`. Run this after renaming a setting, a task, a page, a button or a
 * menu item, and commit the result. `SiteAppNamesTest` builds the file in memory and compares
 * it, so a stale copy fails the build.
 *
 *     php tools/export-site-names.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\NameMark;
use App\Core\Utils\TitleCase;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpSubject;
use App\Web\Help\HelpTopic;
use App\Web\Presenters\CompareSide;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesViewName;
use App\Web\Services\SettingsSearchIndex;
use Site\Content\OtherControls;
use Site\Content\UiControls;

/**
 * The names file's contents: every setting a settings page shows, every task, page, dialog and subject.
 *
 * A setting carries its label, the page it is on and its description, and a task its name
 * and description, so a changed description lists the pages that cover it. A page and a task
 * carry the glyph the app draws for them. A dialog carries its title and a subject its name,
 * for the `help` header that claims it. `help_pages` lists the pages whose header draws a help
 * button, the only pages a `help` header may claim. `icons` maps each solid `Icon` case to its
 * glyph, which a menu group's `icon` header names. `buttons` and `menu_items` list the names the
 * app draws as a button and as a menu item, as `UiControls` reads them, `button_icons` the
 * glyph of each button the app draws as an icon alone, and `other_controls` the controls that
 * `OtherControls` lists, because the app's code does not hold them as a whole string.
 * `built_names` lists the names the app builds at run time from parts, as `site_built_names()`
 * says, so a page may mark them although no whole string in the code holds them.
 *
 * @return array{settings: array<string, array{label: string, page: string, description: string}>, tasks: array<string, array{label: string, description: string, icon: string}>, pages: array<string, array{label: string, icon: string}>, help_pages: array<string, array{label: string}>, dialogs: array<string, array{label: string}>, subjects: array<string, array{label: string}>, icons: array<string, string>, buttons: list<string>, button_icons: array<string, string>, menu_items: list<string>, either_buttons: list<string>, other_controls: list<string>, built_names: list<string>}
 */
function site_app_names(string $repository): array
{
    $settings = [];
    $storedLabels = [];
    foreach ((new SettingsSearchIndex($repository . '/src/Web/Views'))->entries() as $entry) {
        // A section's own entry is keyed by its element id, which several pages share.
        if ($entry->key === $entry->section && !$entry->isStored()) {
            continue;
        }
        // Only a stored setting's name tells a button apart. An action row is named after its
        // own button, and a shortcut after the command a button runs.
        if ($entry->isStored()) {
            $storedLabels[] = $entry->label;
        }
        $settings[$entry->key] ??= [
            'label'       => $entry->label,
            'page'        => HelpTopic::pageId(SettingsDestination::from($entry->page)),
            'description' => $entry->description,
        ];
    }
    ksort($settings);

    $tasks = [];
    foreach ((new TaskRegistry())->all() as $key => $definition) {
        $tasks[$key] = [
            'label'       => $definition->getLabel(),
            'description' => $definition->getDescription(),
            'icon'        => $definition->getIcon(),
        ];
    }
    ksort($tasks);

    $pages = [];
    foreach (SettingsDestination::cases() as $destination) {
        $pages[HelpTopic::pageId($destination)] = [
            'label' => $destination === SettingsDestination::Index ? 'Settings' : 'Settings → ' . $destination->label(),
            'icon'  => $destination->icon()->glyph(),
        ];
    }
    foreach (AppDestination::cases() as $destination) {
        $pages[HelpTopic::pageId($destination)] = ['label' => $destination->label(), 'icon' => $destination->icon()->glyph()];
    }
    $pages[HelpTopic::MEDIA_TABLE] = ['label' => HelpTopic::MEDIA_TABLE_LABEL, 'icon' => HelpTopic::MEDIA_TABLE_ICON->glyph()];
    ksort($pages);

    $dialogs = [];
    foreach (HelpDialog::cases() as $dialog) {
        $dialogs[$dialog->value] = ['label' => $dialog->title()];
    }
    ksort($dialogs);

    $helpPages = [];
    foreach (HelpTopic::buttonPages() as $id => $label) {
        $helpPages[$id] = ['label' => $label];
    }
    ksort($helpPages);

    $subjects = [];
    foreach (HelpSubject::cases() as $subject) {
        $subjects[$subject->value] = ['label' => $subject->title()];
    }
    ksort($subjects);

    $icons = [];
    foreach (Icon::cases() as $icon) {
        if ($icon->style() === 'fa-solid') {
            $icons[$icon->value] = $icon->glyph();
        }
    }
    ksort($icons);

    // A view names an icon by its case and a script by its key in app/icons, so the reader
    // finds the glyph by either.
    $glyphs = [];
    foreach (Icon::cases() as $icon) {
        if ($icon->style() === 'fa-solid') {
            $glyphs[$icon->name] = $icon->glyph();
            $glyphs[$icon->value] = $icon->glyph();
        }
    }
    $controls = UiControls::fromRepository($repository, $storedLabels, $glyphs, array_map(static fn(array $page): string => $page['label'], array_values($pages)));

    return [
        'settings'   => $settings,
        'tasks'      => $tasks,
        'pages'      => $pages,
        'help_pages' => $helpPages,
        'dialogs'    => $dialogs,
        'subjects'   => $subjects,
        'icons'      => $icons,
        'buttons'      => $controls->buttons,
        'button_icons' => $controls->iconButtons,
        'menu_items'   => $controls->menuItems,
        'either_buttons' => $controls->eitherButtons,
        'other_controls' => array_keys(OtherControls::NAMES),
        'built_names'    => site_built_names(),
    ];
}

/**
 * The names the app builds at run time from parts, so the code holds no whole string a page could
 * match. Each connection role's name and its plural, such as Media managers, which names a card of
 * the trigger wizard and a group of Settings → Connections, are built that way, in sentence case and
 * in the title case a heading gives them. The tag sync dialog's Read Tags Now button names each
 * app's own noun for a tag, so Plex's reads Read Labels Now. Outside its own list a view of
 * Metadata Matches is named with its area's short name, such as Title: Missing TVDB, a half of a No
 * Match page with its page first, such as Episode: No Match (Wrong Order), and the button that opens
 * it says Open before that name, so each view's name is built from its area, its term, and a
 * provider or a side. The buttons of a timeline dialog, such as Add Cut, name the mark of the task
 * that declares the timeline, so each is built from that word, and Keep This on the Changes panel
 * names the item of a task that declares Choose Items, such as Keep This Track.
 *
 * @return list<string>
 */
function site_built_names(): array
{
    $names = [];
    foreach ((new TaskRegistry())->all() as $definition) {
        foreach ($definition->stagedAdjustments() as $adjustment) {
            if ($adjustment->kind === StagedAdjustmentKind::Timeline) {
                $mark = ucfirst($adjustment->text('mark'));
                array_push($names, 'Go to the ' . $mark, 'Move the ' . $mark . ' Here', 'Add ' . $mark, 'Remove ' . $mark);
            }
            if ($adjustment->kind === StagedAdjustmentKind::ChooseItems) {
                $names[] = 'Keep This ' . ucfirst($adjustment->text('item'));
            }
        }
    }
    foreach (ConnectionRole::cases() as $role) {
        foreach ([$role->label(), $role->pluralLabel()] as $name) {
            $names[] = $name;
            $names[] = TitleCase::apply($name);
        }
    }
    foreach (ConnectionTypes::all() as $descriptor) {
        $names[] = 'Read ' . ucfirst($descriptor->tagNoun) . 's Now';
    }
    foreach (MatchesArea::cases() as $area) {
        foreach (MatchesViewName::legend($area) as $entry) {
            $terms = match ($entry['term']) {
                'Missing', 'Matched' => $area !== MatchesArea::Titles ? [$entry['term']] : [$entry['term'], ...array_map(static fn(string $provider): string => $entry['term'] . ' ' . $provider, site_provider_labels())],
                'Only on' => array_map(static fn(CompareSide $side): string => 'Only on ' . $side->hasLabel(), CompareSide::cases()),
                default => [$entry['term']],
            };
            $half = $area === MatchesArea::Episodes || $area === MatchesArea::Servers
                ? array_find([EpisodeOrderGroup::Switch, EpisodeOrderGroup::Needs], static fn(EpisodeOrderGroup $one): bool => $one->label() === $entry['term'])
                : null;
            foreach ($half !== null ? [MatchesViewName::half($area, $half)] : array_map(static fn(string $term): string => $area->shortName() . ': ' . $term, $terms) as $name) {
                $names[] = $name;
                $names[] = 'Open ' . $name;
            }
        }
    }

    return array_values(array_unique($names));
}

/**
 * The names of the metadata providers, such as TMDB and TVDB, which end the names of the Missing
 * and Matched views of Title Matching.
 *
 * @return list<string>
 */
function site_provider_labels(): array
{
    $labels = [];
    foreach (ConnectionTypes::all() as $descriptor) {
        if ($descriptor->role === ConnectionRole::MetadataProvider) {
            $labels[] = $descriptor->label;
        }
    }

    return $labels;
}

/**
 * The names with each mark the app writes around a name in a description left out, because the
 * file only tells which pages a changed description covers, and a mark changes no word.
 */
function site_app_names_plain(mixed $value): mixed
{
    if (is_string($value)) {
        return NameMark::plain($value);
    }

    return is_array($value) ? array_map(site_app_names_plain(...), $value) : $value;
}

/**
 * The file's bytes: pretty JSON with LF endings and a final newline.
 */
function site_app_names_json(string $repository): string
{
    return json_encode(
        site_app_names_plain(site_app_names($repository)),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
    ) . "\n";
}

$invokedAs = $_SERVER['argv'] ?? [];
$isDirectRun = PHP_SAPI === 'cli'
    && is_array($invokedAs)
    && isset($invokedAs[0])
    && is_string($invokedAs[0])
    && realpath($invokedAs[0]) === realpath(__FILE__);

if ($isDirectRun) {
    // This script boots no container, so it installs the connection types Bootstrap would.
    ConnectionTypes::install(ConnectionsDefinitions::MODULES);
    $repository = dirname(__DIR__);
    $target     = $repository . '/site/data/app-names.json';
    if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0o777, true) && !is_dir(dirname($target))) {
        fwrite(STDERR, "Failed to create site/data\n");
        exit(1);
    }

    $names = site_app_names($repository);
    $bytes = file_put_contents($target, site_app_names_json($repository));
    if ($bytes === false) {
        fwrite(STDERR, "Failed to write {$target}\n");
        exit(1);
    }

    printf(
        "Wrote %d settings, %d tasks, %d pages, %d help pages, %d dialogs, %d subjects, %d icons, %d buttons and %d menu items to site/data/app-names.json (%d bytes)\n",
        count($names['settings']),
        count($names['tasks']),
        count($names['pages']),
        count($names['help_pages']),
        count($names['dialogs']),
        count($names['subjects']),
        count($names['icons']),
        count($names['buttons']),
        count($names['menu_items']),
        $bytes,
    );
}
