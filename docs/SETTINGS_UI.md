---
covers:
  - src/Web/Views/pages/settings
  - src/Web/Views/partials/settings
  - src/Web/Config/SettingsPage.php
  - src/Web/Config/SettingsDestination.php
  - src/Web/Config/SettingsSidebarGroup.php
  - src/Web/Config/SettingsNavigation.php
  - src/Web/Config/SettingsMoves.php
  - src/Web/Presenters/SettingsNavLink.php
  - src/Web/Presenters/SettingsPageBaseline.php
  - src/Web/Presenters/SettingsUnitChip.php
  - src/Web/Presenters/SettingsDefaultHint.php
  - src/Web/Services/SettingsSearchIndex.php
  - src/Web/Controllers/SettingsSearchController.php
  - src/Web/Models/SettingsSearchEntry.php
  - web/assets/css/app/settings-shell.css
  - web/assets/css/app/settings.css
  - web/assets/js/app/settings-form.js
  - web/assets/js/app/settings-header-lines.js
  - web/assets/js/app/settings-defaults.js
  - web/assets/js/app/settings-advanced.js
  - web/assets/js/app/settings-rail.js
  - web/assets/js/app/settings-search.js
  - web/assets/js/app/settings-navigation.js
  - web/assets/js/app/settings-page-catalog.js
  - web/assets/js/app/icon-names.js
  - web/assets/js/app/settings-moves.js
---

# The Settings Shell Contract

Every settings page is built to this contract. It states the page shapes, the numbers, the
markup a page renders, the JavaScript hooks that markup keeps, the sidebar, which page owns
which setting, the Show Advanced switch, the width gates, and the tests that hold all of it. A
settings page that needs something this document does not name gets the document changed
first and the page second.

How a setting is declared, stored, read, and saved is [SETTINGS.md](SETTINGS.md).

## Contents

- [Page shapes](#page-shapes)
- [Two kinds of page](#two-kinds-of-page)
- [The numbers](#the-numbers)
- [The vocabulary](#the-vocabulary)
- [Page template](#page-template)
- [The scalar page](#the-scalar-page)
- [Row recipes](#row-recipes)
- [What JavaScript reads](#what-javascript-reads)
- [The sidebar](#the-sidebar)
- [Page ownership](#page-ownership)
- [Show Advanced](#show-advanced)
- [The global search](#the-global-search)
- [The modal shell](#the-modal-shell)
- [Width gates](#width-gates)
- [The guards](#the-guards)
- [A new settings page](#a-new-settings-page)
- [Page status](#page-status)

## Page shapes

Every settings page is a `.settings-page` with a fixed-height header. What sits under the
header depends on what the page edits.

| Shape | Pages | What it has |
|---|---|---|
| Scalar page | General, Media Table, Scanning, Tasks, Subtitles, File Naming, Media Tools, Database, Backups, Logs, Security | One page form, Reset, and Save in the header, titled section cards, Show Advanced first in the header when the page has advanced rows, and an "On this page" rail. Media Table is the reference implementation. |
| Wide page with a form | Events, Trash, Metadata | Settings sections, with the page's table or lists, inside one form with Reset and Save in the header, no rail, and Show Advanced first in the header when the page has advanced rows. |
| Record page | Libraries, Connections, Title Tags, Task Presets, Script Tasks, Schedules, System Schedules, Triggers, Notifications | No form, no Reset, and no Save. A master and detail or a table takes the whole width, and the header carries the page's own actions. |
| Read-only page | Status | No form. Facts, tiles, and tables, with Refresh in the header. |
| Client page | Desktop, Keyboard | No page form. Desktop reads and writes the desktop shell over the Tauri bridge, except Default Apps, whose rules save through their own endpoints, and Keyboard saves each change through its own endpoint. |
| Inventory | Developer | A read-only list of every registered setting and every piece of internal state, under `development_mode` alone. |

## Two kinds of page

A page either holds settings or holds things a person adds, and never both.

- A page of settings, such as General, Scanning, Media Table, Tasks, Media Tools, Trash,
  Security, Database, Backups, Events, Logs, File Naming, or Metadata, waits for Save in its
  header. Until then the header says the page has unsaved changes, and leaving the page asks
  first. Save writes every section at once.
- A page of things added, such as Connections, Libraries, Schedules, Triggers, Script Tasks,
  Task Presets, Title Tags, Keyboard, or Notifications, has an Add button and dialogs that save
  each thing, and it holds no setting of its own and no Save button. A setting that sat on such
  a page moves to the page of settings it belongs to, and `SettingsMoves` sends its old address
  there.

A filter on a list acts at once on either kind, because it changes what is shown and stores
nothing. A control on a page of settings that changes something outside the page as soon as it
is chosen, such as the Tabularr Metadata Provider on Metadata, which makes or ends the address Plex asks, acts at
once too, stays out of the page form with `data-settings-form-exclude`, and says beside it that
it acts without Save. `SettingsPagesSaveRuleTest` holds the rule. It finds every registered key
a settings view renders, refuses one on a page with no Save button or on a row that saves
itself, and lists each control that acts at once with its reason, so a new one is a reasoned
change to that list.

## The numbers

Every settings page is built from the pieces below and nothing else.

| Piece | Number |
|---|---|
| Page title | `--text-title`, weight 700, letter-spacing -0.01em. The subtitle is `--text-sm` secondary and holds two lines at every width, which every page's description fits, so a page that needs more says it in a section rather than losing words to the clamp. |
| Section title | `--text-heading`, weight 700, with a 28 by 28 icon tile, `icon-tile--sm`, at `--radius-md` on `--accent-bg` |
| Section description | `--text-label`, secondary, absent when the fields say it |
| Row label | `--text-sm`, weight 600 |
| Row description | `--text-label`, secondary, line-height 1.45, max-width 640px |
| Row grid | `minmax(0, 1fr) 250px`, gap `--space-10`, padding `--space-7` top and bottom, divider `--border-muted` |
| Standard control | `--ctl-height`, radius `--ctl-radius` for a field and `--radius-lg` for a button |
| Compact control | `--ctl-height-sm`. A row action button is 24px. |
| Toggle | 36 by 20 with a 14px knob |
| Section card | `--bg-elevated`, 1px `--border`, `--radius-xl`, never a card inside a card |
| Section rail | 190px wide, 160px below 1200px, a strip of pill links above the sections below 960px |
| Sections column | The page body less the nav and the rail, with no cap of its own |
| Tag | Advanced on the neutral tone, `badge--sm`. A Mac window adds Windows and Linux only after a row label it disables, neutral and `badge--sm`. |
| Unit inside a number field | `--text-micro` uppercase, `--text-muted`, no chip chrome |
| Gaps | Section to section `--space-11`, which a master and detail frame keeps to the section after it, header to card `--space-5`, actions `--space-4`, icon to label `--space-3` |
| Breakpoints | Below 1200px the rail narrows. Below 960px the sidebar is an icon rail, the section rail is a strip, and every row stacks. 720px is the floor. |
| Selects | Every one is the combobox script, a yes or no list included |

`--text-title` and `--text-heading` live in `tokens.css` beside the type scale.

## The vocabulary

The shell is `web/assets/css/app/settings-shell.css`, in the settings ownership family.
`settings.css` keeps the pieces the shell shares with the dialogs and the loaded islands, and
the Show Advanced rule. A piece shared across the app is a component of
[STYLE_GUIDELINES.md](STYLE_GUIDELINES.md), and a settings page uses it rather than a copy.

| Class | What it is |
|---|---|
| `.settings-page` | The page wrapper. A grid of the header across both columns, the sections column, and the rail. |
| `.settings-page--wide` | A page whose content is a table, a master and detail, or read-only facts. It renders no rail, so the sections column spans the grid. |
| `.settings-action-bar` | The sticky page header: the title on the left, the page actions on the right, and the description across the bar under both. `expectStickyActionBar` in the visual suite holds it. |
| `.settings-header-text`, `.settings-action-bar-title`, `.settings-header-sub` | The title and the description. The wrapper has no box, so both are items of the header's grid. The `<h1>` holds one line, and the `<p>` takes the header's whole width and reserves two lines whether it fills them or not, which holds every header to one height. The header keeps `--space-6`, 12px, under those lines, so a description of two lines stands clear of the first section. |
| `.settings-action-bar-actions` | Reset Defaults as `.btn.btn--ghost`, then Save as `.btn.btn--primary`. At most one primary button, and it is the last button. The page's help is the top bar's question mark. |
| `.settings-page-main` | The sections column. |
| `.settings-section` | One section, with an `id` the rail points at. |
| `.settings-section-head`, `.settings-section-text`, `.settings-section-actions` | The header `$sectionHead()` renders: an `icon-tile icon-tile--sm`, the `<h2>` with its tag and the `<p>`, and the section's buttons. The buttons and a save message take at most half the head and wrap there, so neither squeezes the title nor runs over the rail. Below 960px they take a line of their own under the description, lined up with its text after the icon tile. |
| `.card`, `.card--flush` | The card holding the rows, the shared [Card](STYLE_GUIDELINES.md#card). A flush card holds a table. |
| `.settings-section-rows` | Ordinary rows inside a flush card, above a table or a loaded island. |
| `.settings-row`, `.settings-row-key`, `.settings-row-desc`, `.settings-row-value` | One row: label and description on the left, the control on the right. A name in the text, an `option-name`, keeps one line where it fits, and one wider than the column wraps inside it, so it never covers the control. |
| `.settings-row--block` | A row that is one wide block, such as the path mapping editor. Its value sits under its key. |
| `.settings-stack` | A card in a column too narrow for a row's two tracks, such as Status' Updates. Each row's control sits under its text at every width. |
| `.settings-row--align-start` | A row whose control is taller than its text, aligned to the top. |
| `.settings-row-extra` | A link, a button, or a disclosure under the row's description. |
| `.settings-row-value--stack` | A value column that stacks its control over a status line. A field fills the column, and a lone action button keeps its own width at the column's end, as in a plain value column. |
| `.settings-action-status` | The status line under a lone action button in a stacked value column, such as Show Hidden Tips Again's. It lines up with the button's end and takes no room while it is empty. |
| `.settings-row-desc--warn` | A description line that carries a warning, in the warning color. |
| `.caveat-icon` | The warning icon before one sentence of a description. `base.css` owns it, and a task option's `warning` draws it too. |
| `.settings-rail`, `.settings-rail-title` | The rail `$shellRail()` renders. Each link is a `section-nav-item`, and `app/settings-rail` marks the active one, the first shown section whose bottom is still under the reading line just below the header, so the mark follows the scroll into the next section as soon as the one above has scrolled away, the last section and those Show Advanced shows included. |
| `.settings-rail-group` | A small heading over the rail links whose section entry sets the same `group`. A `section-nav-sep` ends the run when an entry with no group follows. |
| `.settings-in-browser`, `.settings-in-desktop` | What a section's tag or rail heading reads in a browser, and in the desktop app. `$sectionHead()` and `$shellRail()` render both when the section's entry sets `shellTag` or `shellGroup`. |
| `.settings-advanced-toggle` | The Show Advanced switch, first in `.settings-action-bar-actions` on every page that has one. |
| `.control`, `.control--mono`, `.control--sm` | The text field from `forms.css`, on every text, number, and password input and every textarea on a row. `control--mono` sets a path or an identifier in monospace. `control--sm` is the compact field of a builder's header panel, such as an Auto Tagging rule's Name. |
| `.settings-input-path` | A path or an identifier that fills its column, beside `control control--mono`. |
| `.control-affix` | A number field with its unit inside, from `SettingsUnitChip::html()`. |
| `.settings-readonly` | The read-only field: a `control-affix control-affix--readonly` holding a nameless `<input readonly>` and the lock glyph in a `control-affix__lock`, the part forms.css gives every read-only field, which the Edit Title dialog's path uses too. General's data directory, Database's database directory, and Logs' log directory. |
| `.dir-status-wrap` | A directory field with its picker button and its validation line. |
| `.settings-check` | A checkbox beside a value, such as the Automatic checkbox of a naming format on the File Naming page. |
| `.settings-list` | A list of rows outside a section card, in the dialogs and the loaded islands. |
| `.settings-col-wide`, `.settings-col-standard`, `.settings-col-depth` | A table column that leaves below 1200px, below 960px, or while the master list is beside the detail. |
| `.settings-master-detail`, `.settings-master`, `.settings-master-head`, `.settings-master-item` | The master and detail: a 300px list card and the chosen entry's detail. `--strip`, for three entries or fewer, draws the list as one row of chips above the detail with no card, and its Add button at the row's far end. When the frame around the list and the detail, `.settings-master-frame`, is narrower than 1180px, which is about 1450px of window with the sidebar open, a longer list draws the same chips inside its card, because six stat tiles beside the list then have too little room to show a count of files past a million. Libraries. |
| `.settings-detail`, `.settings-detail-head`, `.settings-detail-title`, `.settings-detail-caption`, `.settings-detail-actions` | The detail: a head with the entry's tile, name, and actions, then its cards. A card there is a flush card with a `card__head`, because the detail has no section headers. |
| `.settings-stat-tiles`, `.settings-stat-tiles--four` | A grid of [stat tiles](STYLE_GUIDELINES.md#stat-tile), six across or four with the modifier. Libraries' detail and Status' storage. |
| `.settings-facts`, `.settings-fact`, `.settings-fact-key`, `.settings-fact-value`, `.settings-fact-caption` | A `<dl>` of read-only key and value rows, denser than a settings row because nothing in it is a control. Status' Version and Runtime facts. |
| `.settings-mark` | A service's logo at 28px, `--sm` at 20px, or `--letter` for a letter tile. NFO files, which are no service, show an icon. `ServiceMark::html()` renders a connection's, and `NotificationTargetMark::html()` a notification target type's. |
| `.settings-search-box`, `.settings-search-panel`, `.settings-search-results`, `.settings-search-group`, `.settings-search-row`, `.settings-search-foot` | The global search trigger, its popover, and the grouped hits. See [The global search](#the-global-search). |
| `.is-search-target` | The wash on the row a search result opened, removed once the reader has had time to find it. |

A table that lists things on a settings page is a `data-table data-table--lg data-table--inset`
inside a flush card, whose rows have one height on every page. Events and Logs are a
`data-table--log` instead, because both are long logs. It is the shared
[Data table](STYLE_GUIDELINES.md#data-table), with its `data-table-caption` and
`data-table-foot`. Filters over it are a [List toolbar](STYLE_GUIDELINES.md#list-toolbar). A
status word is a [Badge](STYLE_GUIDELINES.md#badge), and two or three names as one field is a
[Segmented control](STYLE_GUIDELINES.md#segmented-control).

A new piece lands in `settings-shell.css` when the settings pages share it and in the page's
own module when they do not.

## Page template

A scalar page is one form. The header, the sections column, and the rail are the form's
children, and the form is `display: contents`, so the three are the page grid's items. Copy
this and replace the slug, the sections, and the rows.

```php
<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Config\SettingsPage;
use App\Web\Presenters\SettingsPageBaseline;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

$values = $values ?? [];
$defaults = $defaults ?? [];
$csrfEsc = ViewEscape::escape(Cast::toString($_SESSION['_csrf_token'] ?? ''));

$val = static fn(string $k) => $values[$k] ?? null;
$isBool = static fn(mixed $raw): bool => in_array(strtolower(trim(Cast::toString($raw))), ['1', 'true', 'yes', 'on'], true);
$toggle = static fn(string $name, bool $checked): string => ToggleSwitch::setting($name, $checked);

require __DIR__ . '/../../partials/settings/_advanced.php';
$showAdvancedSettings = (bool) ($showAdvancedSettings ?? false);

$shellSections = [
    'defaults' => ['title' => 'Defaults', 'icon' => 'fa-sliders', 'description' => 'What the page opens with.'],
    'performance' => ['title' => 'Performance', 'icon' => Icon::Performance->glyph(), 'description' => 'Load order.', 'tag' => 'Advanced'],
];
require __DIR__ . '/../../partials/settings/_shell.php';

$baseline = SettingsPageBaseline::build(SettingsPage::PageName->keys(), $values);
$pageDefaultsJson = ViewEscape::jsonAttribute($baseline['defaults']);
?>
<div class="settings-page"<?= $showAdvancedSettings ? '' : ' data-hide-advanced' ?>>
    <form id="settings-PAGENAME-form" class="js-settings-form"
          hx-post="/settings/PAGENAME/save" hx-target="#settings-save-status" hx-swap="innerHTML"
          data-defaults="<?= $pageDefaultsJson ?>"
          data-settings-form-post="changed">
        <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

        <header class="settings-action-bar">
            <div class="settings-header-text">
                <h1 class="settings-action-bar-title">Page name</h1>
                <p class="settings-header-sub">What the page configures.</p>
            </div>
            <div class="settings-action-bar-actions">
                <?= $advancedToggle(SettingsPage::PageName, $showAdvancedSettings) ?>
                <button id="settings-reset-btn" type="button" class="btn btn--ghost"
                        data-action-enter="settings.preview-defaults" data-action-leave="settings.restore-defaults"
                        data-action="settings.commit-defaults"<?= $baseline['allAtDefaults'] ? ' disabled' : '' ?>>
                    <i class="<?= Icon::Reset->classes() ?>" aria-hidden="true"></i> Reset Defaults
                </button>
                <button id="settings-save-btn" type="submit" class="btn btn--primary" disabled>
                    <i class="<?= Icon::Save->classes() ?>" aria-hidden="true"></i> Save
                </button>
                <span id="settings-save-status" class="settings-save-status" role="status" aria-live="polite"></span>
            </div>
        </header>

        <div class="settings-page-main">
            <?php include __DIR__ . '/../../partials/settings/PAGENAME/section-defaults.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/PAGENAME/section-performance.php'; ?>
        </div>

        <?= $shellRail() ?>
    </form>
</div>
```

The save's answer is an `InlineStatus`. A success swaps into `#settings-save-status` and fades. It
stands at the right end of the description's second line, which the header keeps for it, so nothing
in the header moves as it comes and goes. `app/settings-header-lines` measures the room there,
because the description can end on that line and a second line of buttons can reach it. A message
longer than the room is cut with an ellipsis. Where large text leaves less room than "Settings
saved." needs, the message covers the end of the description until it fades.

A refusal often takes a sentence of reasons, so `app/settings-form` swaps it instead into
`.settings-save-error`, a danger callout it adds as a row of its own across the bottom of the
header. The row sits in the header's flow, so the header grows by the message and covers nothing at
any width. It stays until the next save, which empties it on success. A page keeps the markup above,
and the row needs nothing of its own.

A section partial is the `<section>`, its header from `$sectionHead()`, and the card.

```php
<section class="settings-section" id="file-checks">
    <?= $sectionHead('file-checks') ?>
    <div class="card">
        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Bulk Rename Confirmation Threshold</strong>
                <span class="settings-row-desc">Bulk renaming a folder asks first when the folder and its subfolders hold more than this many files.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="ui.bulk_rename_confirm_threshold" min="1" max="10000" value="<?= ViewEscape::escape($val('ui.bulk_rename_confirm_threshold')) ?>">
                    <?= \App\Web\Presenters\SettingsUnitChip::html('files') ?>
                </div>
            </div>
        </div>
    </div>
</section>
```

The section list has one owner. The rail is built from `$shellSections`, and each partial
renders its header from the same entry, so a section cannot be on the page and missing from
the rail. A section that renders only under a condition, such as one only development mode
shows, joins the list under the same condition. An entry carrying
`'advanced' => true` marks its rail link, so the link hides with the section, and the entry of
every section that carries `data-advanced` sets it, which `BasicSettingsPagesOnTheShellTest`
holds. `app/settings-rail` also hides the link of any section Show Advanced hides, so the rail
never names a section a click cannot reach.

A section's `description` is plain text that the shell escapes, except a name it marks with
`OptionName::html()`, such as `'on the ' . OptionName::html('Libraries') . ' page.'`, which
`OptionName::keepMarks()` lets through in semibold. The search index reads the marked name as
its words, and `UiNamesAreMarkedTest` holds the description to the rule for marking names that
holds a row's description, so a short description marks each name and a long one only the names a
person must find or type.

The save side is one `SettingsSaveController::saveScalarPage()` call per page, with the key
list from `SettingsPage::keys()`. A page that needs a check of its own adds it to
`pageValidationProblem()`, and markup after the status line goes in `saveSuffixHtml()`.
[SETTINGS.md](SETTINGS.md#page-saves-and-single-key-saves) describes the save.

Security has no `SettingsPage` case, because `SecurityController` validates its policy and
session fields as one unit. Its header carries Show Advanced, from `$advancedToggleHtml()`, and
Save alone, with `form="security-auth-form"` as the association `settingsSaveButton()`
resolves, and its form posts every field. Desktop has no form, so its header, sections column, and
rail are the grid's items directly.

Libraries opens on All Libraries, whose head is a library's own: a tile, a caption, its actions, and
the stat tiles, which sum every library. One table holds every library's paths in a row group each,
and the page header keeps only the link to Scanning Settings. Picking a library shows its head, its
danger card, and its row group in that same table.

A record page renders its dialogs from partials beside its section partials. Every endpoint
that changes a record answers with the whole master and detail or table again, and
`app/settings-libraries` reopens the library that was open before the swap. Task Presets
writes through the preset JSON endpoints Run Task shares, Triggers through
`/ui/settings/triggers*`, and Notifications through `/ui/settings/notifications*`, and each
then asks for its table again.

Schedules and System Schedules render one list partial, each with its own schedules, and every
change answers with the list of the page that posted it. The two settings every schedule follows,
Minimum Interval and Run Missed Schedules After Startup, are in the Scheduler section of Tasks,
whose Save stores them, because a page of things added holds no setting, and the old address of
the section on either schedule page leads there. Backups shows the backup schedule as a
read-only summary with a link to System Schedules, and both read the one row.

Script Tasks is a wide page while script tasks are on. While they are off it is a plain page with
no rail, whose one section holds the warning's steps as a numbered list, described in
[SCRIPT_TASKS.md](SCRIPT_TASKS.md#the-master-switch).

Status is read-only. Its Health island swaps its whole section, because the header's
sentence counts the items and a dismiss changes the count, and its section list lives in
`partials/settings/status/_sections.php`. Storage is stat tiles over the directory table in
one flush card, with Measure Now in the section header.

## The scalar page

Every page on the shell is written out: one view, one partial per section, every row in the
row recipes. There is no data-driven page renderer. `SettingsViewsUseTheSharedControlsTest`
and `SettingsPageTest` read the view source of a page and its section partials, so a section
built by a renderer from a field array would be invisible to them. The row recipes are also
markup a reader can compare against this contract, and a page's copy is read against
CODING_STANDARDS ["Prose — text the user reads"](CODING_STANDARDS.md#prose--text-the-user-reads)
where it is written.

## Row recipes

A key is always spelled as a literal in the view, `name="ui.x"`, `$toggle('ui.x', …)`, or
`"name" => "ui.x"`, because `SettingsPageTest` reads the sources for those spellings and the
search index reads them for its catalog.

| Row | Markup in `.settings-row-value` |
|---|---|
| Select | `<div data-combo="<?= SettingsDropdown::attribute([...]) ?>"></div>`, which adds the setting's default from SettingsRegistry, so the open menu shows Default on that option, and on each option of a multi-select's default list. A field whose `name` is not the key passes the key as the second argument. Every choice, a yes or no list included. `SettingsDropdownsNameTheirDefaultTest` holds every dropdown of a Settings row to it, except the two it lists, which stand for no setting. |
| Number with unit | `<div class="control-affix"><input type="number" class="control" …><?= SettingsUnitChip::html('rows') ?></div>`. The unit sits inside the field. A field whose 0 means something of its own, such as a time limit, uses `SettingsUnitChip::withZeroLabel('seconds', MasterOptions::UNLIMITED_LABEL, $value)`, whose chip says No Limit while the field holds 0. |
| Number with a default hint | The same, with `SettingsDefaultHint::of()` supplying the wrapper and input attributes and `->hintHtml`. |
| Text or path | `<input type="text" class="control control--mono settings-input-path" …>`. A directory adds the picker button and the status line inside `.dir-status-wrap`. |
| Toggle | `<?= $toggle('ui.x', $isBool(…)) ?>` and nothing beside it. The switch says its own state. The row's title is `<strong id="setting-title-ui-x">`, the ID `ToggleSwitch::titleId('ui.x')` returns, because the switch names itself by pointing `aria-labelledby` at it. |
| Row with a follow-up | A `.settings-row-extra` under the description, holding a link, a `.btn.btn--sm`, or a `<details>`. |
| Action | A `.btn` alone in the value column. A destructive action is `.btn.btn--danger`, never accent. |
| Advanced | `<div class="settings-row"<?= $adv('ui.x') ?>>`. A section whose every row is advanced carries the marker on its `<section>`, and its `$shellSections` entry carries `'tag' => 'Advanced'`. |
| Development | The page includes the section only under `$developmentMode`, and it is drawn as any other section, with no mark on its head, its rows, or its link in the rail. |
| Wide block | `<div class="settings-row settings-row--block">` for an editor that is one block, such as the path mappings or a filename layout. |
| Read only | `<div class="control-affix control-affix--readonly settings-readonly" data-tooltip="Read only">` around `<input type="text" class="control control--mono settings-input-path" value="…" readonly aria-label="…">` and a `<span class="control-affix__lock">` holding the lock glyph. No name, so it never posts. |
| Checkbox beside a value | `<label class="settings-check"><input type="checkbox" …><span>Automatic</span></label>` beside the field it governs. `partials/_automatic-number-field.php` renders it for an Automatic number, with the derivation under both. |
| Segmented | `<div class="segmented-control" role="radiogroup" aria-label="…">` holding a `segmented-control__input` radio and a `segmented-control__item` label per choice. Two or three names, at most four words each. |
| Choice with its effect | `<?= SettingsChoice::html('key', 'Label', $current, [['value' => …, 'label' => …, 'effect' => …], …]) ?>` in a `.settings-row-value--stack`, on a row that carries `data-setting-key` and `data-choice`. A large segmented control of radios that post the key, with the sentence for each choice under it, and the row's `data-choice` shows the checked one's. The Safety section on General uses it. |
| Status word | `<?= Badge::html('Active', BadgeTone::Accent, dot: true) ?>`, or `BadgeTone::Muted` for a word that no longer applies. |
| Things listed | `<span class="settings-row-desc"><?= OptionLines::listHtml('Lead:', ['first thing', 'second thing'], 'What follows.') ?></span>` when a description names several things that are each longer than a few words. The arguments are literals, as for the options below, and the global search reads the list as one sentence. |
| Options explained | A dropdown explains its options in its open menu, each option's `"description" => '…'` under its name, and on every option or on none, because a menu where some options have text and some do not breaks the pattern the eye reads. A dropdown whose options say enough by their names has none, and one whose list holds the person's own presets or libraries keeps what its built-in options do in the row's description. An Automatic option says what it picks on this computer and why. The row keeps a description of what the setting decides. Each description is a single-quoted literal or `AppVersion::NAME` or `INITIALS`, joined with `.`, because the global search reads it from the view source after the option's name. A dropdown whose descriptions name the connection's type, as Scan Requests and Details Kept do in the connection dialog, gets one list of options per type from `ScanRequestsWords::optionsByType()` and `DetailsKeptWords::optionsByType()`, and `settings-connections.js` puts the type's list in the menu. A choice that is no dropdown, such as a segmented control, explains its options with `<span class="settings-row-desc"><?= OptionLines::html('Lead.', ['Name' => 'effect.']) ?></span>`, whose arguments are literals the same way. |
| A name in a description | `<?= OptionName::html('Quick Select Mode') ?>` or `<?= OptionName::html(SettingsPath::MediaTable->value) ?>` for each option, control, page, and dialog the description names, with a single-quoted literal or a `SettingsPath` case, because the global search reads the call from the view source. |
| A number from the code | `<?= SettingsRegistry::SCHEDULE_MISSED_CATCHUP_DELAY_MINUTES ?>`, a `SettingsRegistry` constant echoed on its own, for a figure such as a delay or a limit that a constant holds. The global search and the website's names file read the constant's value in place of the tag, so a description never holds a figure a constant could change under it, and a constant in minutes beside one in seconds keeps both in step. |
| Explanation | A small [callout](STYLE_GUIDELINES.md#callout) inside `.settings-row-extra` when the row needs more than its description. A short status line under the control stacks in `.settings-row-value--stack` instead. |
| Loaded over HTMX | The section header renders on the page, and the card is the swap target: `<div id="…" class="card card--flush" hx-get="…" hx-trigger="load" hx-target="this" hx-swap="outerHTML">`. The answering partial renders that card and nothing above it. A card that other markup targets swaps `innerHTML` instead. A section whose header actions or counts belong to the rows it loads swaps the whole `<section>`, and its `$shellSections` entry lives in `partials/settings/<slug>/_sections.php`, which the page and the island both require. |
| Table | `<table class="data-table data-table--lg data-table--inset">` inside a `.card--flush`, with `data-table--log` in place of `--lg` for a long log. A table of four or more columns with a `data-table__fill` column adds `data-table--share`, so its columns share its spare width, and STYLE_GUIDELINES "Data table" says which tables keep their natural widths. Every row has a cell per column and no `colspan`, because a column leaves at a width by hiding its cells. A `data-table__group` row and a hidden detail row are the two exceptions. A `data-table-foot` under it carries the count and the pager, and the empty and loading states are a `data-table-caption`. |
| Table filters | A `list-toolbar list-toolbar--inset list-toolbar--pinned` as the first child of a `card--flush card--clip` card, so the row sticks under `.settings-action-bar` and the table's `data-table--sticky` headings stick under the row (see the List toolbar section of STYLE_GUIDELINES). Each filter carries its own `hx-get`, `hx-target`, and `hx-include`, so the table reloads on change. The card is the `hx-include` container, with an ID and `data-settings-form-exclude`, so the filters never join the page form's baseline. Events and Trash, and Logs pins the toolbar of its log files the same way. |
| Rows above a table | `.settings-section-rows` as the first child of the flush card, holding ordinary `.settings-row`s, and the table after it. |
| Section actions | `$sectionHead('history', $historyActionsHtml)` with each button a `.btn.btn--sm`, at most one of them `.btn--primary`. A section whose changes save at once puts a small inline status before them. A task the section starts, such as Create Backup, lives here rather than in the page header. |
| Fact | `<div class="settings-fact"><dt class="settings-fact-key">PHP</dt><dd class="settings-fact-value"><code>8.5.10</code> <span class="settings-fact-caption">frankenphp</span></dd></div>` inside a `<dl class="settings-facts">`. A value that is never a control. |
| Tiles over a table | `.settings-stat-tiles` as the first child of the flush card, each tile a `stat-tile`, and the table after it. |
| A second card | A second `.card` in the same section, which `.settings-section > .card + .card` sets `--space-5` below the first. |
| A section that may be empty | A section that has nothing to show at times, such as Set-Aside Files on the Backups page, enters `$shellSections` only while it has something, so its heading and its link under On This Page come and go together, and its partial draws nothing while it is out of the list. |
| Declared key | `<div class="settings-row" data-setting-key="plex_provider.enabled">` on a row whose control posts something other than the key, such as a row that acts at once through its own endpoint. A section that is one control carries the attribute on its `<section>`, and a partial rendered into a section of its page adds `data-setting-section="…"`. The global search reads these, and nothing else does. |
| Loop-rendered | The Media Tools executables are rendered from `ExternalTool` rather than literal keys. `SettingsPage::externalToolKeys()` derives the same set, which `SettingsPageTest` and the search index read. |

## What JavaScript reads

These are the names the settings modules query. A page that renames one breaks a feature with
nothing in the console.

| Name | Read by |
|---|---|
| `form.js-settings-form`, `#settings-save-btn`, `#settings-save-status`, `data-defaults` | `app/settings-form` and `app/settings-defaults`: the dirty tracker, Save, the status strip, and Reset. |
| `.settings-action-bar` | `app/settings-header-lines`: the room the description has beside a second line of buttons, and where Save's status stands. |
| `.settings-action-bar` inside the form | `app/settings-form`: the header a refused save's `.settings-save-error` row goes into. |
| `data-settings-form-post="changed"` | `app/settings-form`: a save leaves out every setting whose value equals the last saved one, unless a Reset loaded it. Security alone omits it, because its save needs every field. |
| `#settings-reset-btn` with its three `data-action*` attributes | `app/settings-defaults`: preview on hover, restore on leave, commit on click. |
| `.settings-row`, `.settings-row-value`, `.switch` | `app/settings-form` and `app/settings-defaults`: a toggle's hidden field. |
| `data-inverted="1"` on a switch | `app/settings-form` and `app/settings-defaults`: the switch is on while its stored value is off, for a setting whose name says the opposite of its key, and its hidden field still holds the stored value. `ToggleSwitch::setting(..., inverted: true)` writes it. |
| `.is-changed`, `.has-changed` | `app/settings-defaults` marks a control and its row while Reset previews, and the shell draws the accent bar from them. |
| `[data-settings-form-exclude]` | `app/settings-defaults`: a block inside the form that saves itself and stays out of the baseline. |
| `.settings-page`, `data-hide-advanced`, `#show-advanced-toggle` | `app/settings-advanced` and `settings.css`: the Show Advanced switch. |
| `[data-settings-rail]`, `a[href^="#"]` in it, `.settings-action-bar` | `app/settings-rail`: the active link and the header clearance it writes as `--settings-header-clearance`. A link whose section is not in the page, or is hidden by Show Advanced, is hidden, and so is a `.settings-rail-group` with no shown link under it. The section the address names is aligned once it shows, and again whenever content loading above it moves it, until the reader first scrolls, clicks, or types. |
| `[data-settings-search-open]`, `#settings-search-popover`, `#settings-search-input`, `#settings-search-results`, `.settings-search-row`, `.is-highlighted` | `app/settings-search`: the trigger, the popover, the field, the swap target, and the row the arrows stand on. |
| `data-setting-key`, `?setting=<key>` | `app/settings-search`: the row a search result opened, which it marks with `.is-search-target`. |
| `.settings-nav[data-nav-storage-key]`, `details[data-settings-nav-group]`, `data-active-group` | `app/settings-navigation` and the snippet in `layout.php`: the sidebar groups. |

`app/settings-page-catalog` registers the initializers. It binds `initAdvancedSettingsToggle`,
`initSettingsRail`, `initAutomaticSettingFields`, and `initSettingsSearch` for every ID in
`window.mediaUiBootstrap.settingsPageIds`, which `layout.php` publishes from
`SettingsDestination::pageIds()`. Each initializer leaves a page without its elements
unchanged. `initSettingsForms` keeps an explicit page list there, because it installs document
listeners even without a form, so a page that carries a settings form is added to that list.
`SettingsFormsAreBoundOnEveryPageTest` checks every scalar page's registration and its active
sidebar link.

## The sidebar

The settings sidebar is Setup, four groups, and About. A group is a native `<details>` with
its pages as links. `SettingsDestination` owns each page's `activeNav` ID, icon, label, group,
and visibility, in sidebar order, and `SettingsSidebarGroup` owns the four headings and which
group is open by default.

| Group | Pages |
|---|---|
| Media & Library | Media Table, Libraries, Scanning, Connections, Metadata, Title Tags, File Naming, Trash |
| Tasks & Automation | Tasks, Task Presets, Script Tasks, Schedules, Triggers |
| System | General, Keyboard, Desktop, Security, Notifications, Media Tools, Database, Backups, System Schedules |
| Status & Logs | Status, Events, Logs, Developer |
| None | About, the last link |

- The group holding the current page renders open and carries `data-active-group`, and
  stored state never closes it, so the page in view cannot be hidden by a stale preference.
- Status & Logs renders open by default, so Status, Events, and Logs are reachable from every
  settings page.
- Every other group's open state is remembered in the browser's `localStorage` under
  `SettingsNavigation::STORAGE_KEY`. Navigation chrome is not an application setting, so it
  never becomes an `app_settings` key.
- A parser-blocking snippet in `layout.php` applies the stored state before first paint. The
  deferred module would otherwise correct the server's guess a frame later, and a group would
  open and snap shut on every navigation.
- More than one group may be open at a time.
- The sidebar keeps its place from one Settings page to the next, because each page is a whole
  page load that would otherwise draw it at its top. `app/settings-navigation` keeps how far it
  is scrolled in the tab's `sessionStorage` under `SettingsNavigation::PLACE_KEY` as a page is
  left, with the entry chosen and where it stood when the page is left by a click on one, and
  the snippet in `layout.php` puts it back before first paint. The chosen entry stands where it
  stood, as near as the list's length allows when a group closes, and the page in view is
  brought into the sidebar's view when its entry is above or below it, such as after a link from
  elsewhere.
- Below 960px the menu shows only icons. Every group is open and no heading shows, a line tells
  one group from the next, the search stays at the top, and nothing is stored. The page in view
  is scrolled into the menu's view. `app/icon-names` gives each link its name as a tooltip on
  hover and keyboard focus, and each group is a `role="group"` with its name at every width.
- Two pages never share a glyph, and no page has the search's, because the icons stand alone there.
- An address of a section or a setting that moved to another page is in `SettingsMoves`, which
  `app/settings-moves` follows. A setting that moved to another section of the same page has no
  entry, because the module finds a setting by its page and key, so the move would open the page
  it is on again and again.
- The Desktop link renders and shows in a browser tab and in the desktop app alike. The
  `/settings/desktop` route shows every section to a browser, disabled at the defaults, under a
  callout that says where the settings are changed.
- The Developer link renders only under `development_mode`, and its route answers 404 when the
  mode is off.
- `/settings` redirects to `/settings/general`. The topbar gear remembers the last settings
  page in `localStorage` and opens it.

The `activeNav` IDs are historical slugs that do not all match their routes, such as
`media-table-settings` for Media Table and `task-config` for Tasks.
`SettingsDestination::pageId()` maps them, and group membership is keyed on those IDs.

## Page ownership

Every scalar setting has exactly one editable home, the `SettingsPage` case whose `keys()`
lists it. The case value is also the view filename, `pages/settings/<value>.php`, and the
partial folder, `partials/settings/<value>/`, which is how `SettingsPageTest` finds the files
it scans.

A page's key list is read in three places, and each omission fails without an error.

| Consumer | A key missing from it |
|---|---|
| The page render, which loads stored values | The control always shows its default and the next save overwrites the stored value. |
| The page save, which is the allowlist | The response says "Settings saved." and the value is dropped. |
| `SettingsPageBaseline::build()`, the Reset map | Reset skips the field and the dirty tracker cannot see it change. |

One list feeds all three, and `SettingsPageTest` checks the remaining direction, a control
rendered on a page that does not declare its key.

A control moves between pages by moving its key between cases, in the same change that moves
its row. Two editable copies of one setting save through different routes and drift.

Two settings belong to no case on purpose.

| Setting | Where it is edited |
|---|---|
| `ui.show_advanced_settings` | The Show Advanced switch, which must stay out of every save allowlist, dirty baseline, and Reset map. |
| The Security policy and session fields | `SecurityController::save()`, which validates them together. |

The topbar memory widget posts the `memory.*` keys to `/settings/general/save`, because General
owns them. A move of those keys repoints the widget in the same change.

## Show Advanced

One persisted switch hides every setting flagged `advanced => true` in `SettingsRegistry`, so
the default view of each settings page holds only rows that are safe to change. It is a
visibility hint and nothing else. An advanced row renders, posts, saves, and resets exactly as
any other row does.

Advanced marks a control that exposes implementation tuning, infrastructure topology, or a
low-level performance tradeoff. It is not a synonym for rare, dangerous, or important. A safety
control, required first-run setup, and a destructive action stay visible, and a destructive
action stays protected by its warning and confirmation instead.

- The curation is the registry flag. `SettingsPage::advancedKeys()` derives each page's set
  from it, and a page with an empty set renders no switch.
- A view marks a row with `$adv('the.key')` from `partials/settings/_advanced.php`, spelling the
  key as a literal. `$adv()` returns nothing for a row that mixes an advanced key with a plain
  one, and `SettingsPageTest` fails the build on that mix rather than the row half-hiding.
- The hiding is one CSS rule in `settings.css`, `.settings-page[data-hide-advanced] [data-advanced]`.
  A section whose every row is advanced carries the marker on its `<section>`, so its heading
  hides with its rows.
- The hiding is CSS alone. A row removed from the DOM would drop out of the save payload, the
  dirty tracker, and Reset, and a save would then lose or keep a hidden value with nothing on
  screen saying so.
- The switch is one global boolean, `ui.show_advanced_settings`, so turning it on one page
  carries to the others.
- The checkbox has no `name`, because a named input in the page form would join the save
  payload and make Save light up for looking at settings. It carries no `hx-*` attributes
  either. `app/settings-advanced` flips the attribute at once and persists the key through
  `POST /settings/save`, and on a failed save it puts the switch and the attribute back and
  says so in a toast.
- Every page that has advanced rows or sections shows the switch first in its header, with or
  without a rail. Security and Metadata render it through `$advancedToggleHtml()`, because
  neither has a `SettingsPage` case to ask. Metadata's advanced sections include Metadata
  Priority and Field Order, which hold no registry setting, so each `<section>` carries
  `data-advanced` itself and its `$shellSections` entry the Advanced tag.
- A search result that opens a hidden row shows the advanced rows for that visit and leaves the
  stored preference alone.

## The global search

The settings sidebar's header ends with a magnifier that searches every registered setting.
Typing narrows the hits, the hits are grouped under the page they live on, and Enter opens
that page scrolled to the setting's row with the row marked.

| Piece | What it is |
|---|---|
| `App\Web\Services\SettingsSearchIndex` | The catalog. It reads the page, the section, the label, and the description of every section, row, and declared button out of the settings view sources, so the index cannot disagree with the pages. A description drawn by `OptionLines::html()` reads as its lead, then each name and its effect, folded lines included, and the descriptions a dropdown's menu gives its options read after the row's description, each after its option's name, as in "Brackets writes [TBv1]." A name a description marks with `OptionName::html()` reads as the name, when the call holds a single-quoted literal or a `SettingsPath` case. It memoizes the result, because a view cannot change while the process runs. It asks for more once a query is shorter than `MIN_QUERY_LENGTH`. |
| `App\Web\Config\SettingsSearchKeywords` | The other words a reader types for an entry, by page and key: another name, the name Sonarr, Radarr, Plex, Jellyfin, or Emby gives it, or a common misspelling. |
| `App\Web\Models\SettingsSearchEntry` | One indexed entry. `targetUrl()` is `/settings/<slug>?setting=<key>#<section>`, and `isStored()` says whether the key holds a value the result row can show. |
| `App\Web\Services\SettingsSearchScope` | Which entries this install draws. The index reads every branch of a view, so it holds what only another install shows: the Work Folders section, Reachable From, the script task list and its two buttons, and the Turn on Script Tasks section. `draws()` answers each of those from the same state its page reads, and every other entry is drawn everywhere. |
| `GET /settings/search?q=…` | `SettingsSearchController`. It answers with the result list alone, leaves out each entry `SettingsSearchScope` says this install does not draw, and reads one stored value per hit, at most `SettingsRegistry::SETTINGS_SEARCH_RESULT_LIMIT` of them. A stored value reads by the label its page shows for it, such as "Beside the File" for `beside_media`. |
| `App\Web\Services\SettingsValueLabels` | The label of each stored choice whose page builds its options in code, such as the themes, the languages, the presets, and the libraries, from the same constants and catalogs the page reads. A row whose options the view writes as a literal list, or as a list it names, gets its labels from `SettingsSearchIndex` instead, so `SettingsSearchWalkTest` holds every choice to the label its page shows. |
| `partials/settings/search-box.php` | The trigger, included once by `layout.php` at the end of `.sidebar-settings-header`. |
| `partials/settings/search-popover.php` | The popover, included once by `layout.php` beside the settings sidebar. |
| `partials/settings/search-results.php` | The grouped hits, each a real `<a>` to its setting. |
| `app/settings-search` | Opening and pinning the popover, `/` as the way in, the arrows and Enter over the list, Escape as the way out, and the arrival highlight on the opened page, which also opens a folded option list in the row. |

Every term of a query has to match one field of an entry, and the entry's score is the sum of
each term's best field.

| Field | Score |
|---|---|
| The label starts with the term | 100 |
| A word of the label starts with the term | 60 |
| A keyword starts with the term | 50 |
| A word of a keyword starts with the term | 45 |
| The key holds the term | 40 |
| A word of the page or the section title starts with the term | 25 |
| The description holds the term | 10 |
| The term is inside a word of the label, a keyword, or the place, such as "port" in "Import" | 5 |

A term that matches nothing and ends in a single `s` is tried once more without it, so
"backups" finds Backup Settings.

What the index reads, and from where:

| Entry | Key | Label |
|---|---|---|
| A section | Its element ID, or the key it declares when the section is one control | The section title |
| A row whose control posts a registered key | That key | The row's `<strong>` |
| A row, a section, or a button that stores nothing | The dotted name its `data-setting-key` declares, such as `database.optimize` | The row's `<strong>`, or the button's text |
| A Keyboard command | `KeyboardShortcut::settingKey()`, which the row declares too | `KeyboardShortcut::label()` |
| A Media Tools executable | `ExternalTool::settingKey()` | `ExternalTool::label()` |

A section's description belongs to the section's entry alone, so a row or a button is never
found by what the section says about the others. A partial drawn into a section from outside
it, such as a button built above its `<section>` tag, says where it lands with
`data-setting-section`. A partial from another page's folder is listed in
`SettingsSearchIndex::SHARED_PARTIALS`.

On arrival, `app/settings-search` marks the element that declares the key, the row whose
control posts it, or the section with that ID. When the page does not draw the row in its
present state, such as the Plex address while the provider is off, the section the link names
stands in. A row the section loads after the page opens, such as File History on Database, is
marked once it arrives, and the section keeps the mark for up to 15 seconds until then. A target
inside an advanced section shows it without saving the preference, and the scroll waits for the
page's own jump to the link's section to finish.

Three decisions each answer a specific failure.

- The trigger is a button and the field is in the popover. A settings page is one `<form>`, so
  a field in its header would post with the next save and Enter in it would submit the page.
  The popover renders outside every form.
- A key reaches the index as a literal. The row recipes already require `name="ui.x"`, and a row
  whose control posts something else declares `data-setting-key`. The Media Tools executables
  are read from `ExternalTool`, the same source the page's own loop reads. The Title Tags page's
  Auto Tagging and Tag Sets views are read from `TitleTagViews`, which its nav reads too, and a
  link to one of them opens that view.
- The opened row is found by its key rather than by an ID, because an ID on every row would be
  a second spelling of what the control already posts.

The popover opens under the trigger, as every other popover in the app does. The Developer
page keeps its own field over the raw registry, which answers a different question.

A registered key with no settings row anywhere is listed in `SettingsSearchIndexTest`'s
`KEYS_WITH_NO_ROW` with the reason, so a key that gains a row cannot stay unsearchable.

`SettingsSearchWalkTest` renders every settings page through the kernel, with the parts each
page loads on opening put in place, and fails on a section, a labeled row, or a button with a
word in it that the search cannot open where it is. It also fails on an entry the search offers
whose section the page does not draw, and on a rule of `SettingsSearchScope` that leaves out
anything other than its `NOT_OFFERED_HERE` list. A view that draws a section, a row, or a button
only on some installs therefore gains a rule there. A new row or button that stores nothing therefore needs a
`data-setting-key` before it lands. A help link, Learn More or the help button, is never an
entry, because it opens a help page and the help panel's own search finds that page. The walk
passes every `[data-action="help.open"]` by, and it renders with help pages it builds from
`site/` for each run, because every package ships them and a checkout or the merge gate may not. `SettingsSearchKeywordsTest` fails on a keyword list whose
entry is gone.

## The modal shell

Every dialog reuses `.modal-backdrop`, `.modal-content`, `.modal-header`, `.modal-body`, and
`.modal-footer` from `modals.css`. The header and footer are padded `--space-6` by
`--space-8`, the title is `--text-lg`, the close button is a ghost icon button of
`--ctl-height`, and the body scrolls between them. Widths come from the `--modal-*` tokens:
`--modal-sm` 480px, `--modal-md` 640px, `--modal-lg` 900px, and `--modal-standard` 1200px.

A confirm is 420px, its message at `--text-sm`, its Cancel a `.btn--ghost`, and its
OK a `.btn--primary-danger` when it destroys something, whether or not it comes back, or a
`.btn--primary-warning` when it warns. Its text is one left-aligned column, as STYLE_GUIDELINES
"Modals" sets out. `app/confirm` builds every confirmation, so no page draws one of its own, except a dialog that asks
before a switch turns on and holds more than a confirm can, which is a template the section's view
renders and its script opens in the section's dialog. The dialog of the Custom Metadata Provider for Plex section that turns
the Tabularr Metadata Provider on is one, with its warning callout, its Requirements and TheTVDB parts under
`.modal-form-section` headings, and Cancel and Turn On as a confirm places them, and Cancel turns the
switch off again. The Logs page's viewer puts the file, level, and filter controls in the header
beside the title, Follow and Download on its right, and the tail as the body.

## Width gates

A settings page is checked at 1440, 960, and 720px: the design width, the narrow boundary, and
the floor of STYLE_GUIDELINES. The visual suite photographs every settings page at all three,
in the `desktop-*`, `compact-light`, and `narrow-*` projects of `playwright.config.mjs`.

```bash
npm run test:visual -- --grep "settings page: media-table"
```

A page whose baseline changed is regenerated with `npm run test:visual:update -- --grep "…"`.
A narrow baseline is looked at before it is committed, because the suite cannot tell a
redesign from a regression.

| Width | Sidebar | Section rail | Rows |
|---|---|---|---|
| 1440 | 220px with labels | 190px, sticky under the header | Text left, control right |
| 960 | 220px with labels | 160px | The same |
| 720 | 56px icon rail, each link with a tooltip | A strip of pill links above the sections | The control stacks under the text, capped at 320px |

## The guards

| Test | What it refuses |
|---|---|
| `SettingsViewsUseTheSharedControlsTest` | A raw `<select>` in a settings view, an `<input>` or `<textarea>` with a class outside the shared recipes, legacy layout markup on a page on the shell, a section with no ID, and a settings view with no row in the status table. |
| `SettingsPageTest` | A key rendered but not declared, or declared but not rendered, a `$adv()` marker out of step with the registry in either direction, a marker mixing advanced and plain keys, and a scalar form without `data-settings-form-post="changed"`. |
| `AdvancedSettingsVisibilityTest` | A section left standing with every card in it hidden, a card left with every row hidden, and a page that posts a different set of fields with Show Advanced off. |
| `MediaTableSettingsViewTest`, `BasicSettingsPagesOnTheShellTest` | A page's section order, its rail, and its development tag drifting from what the page declares. |
| `SettingsDestinationTest`, `SettingsMovesTest`, `SettingsNavigationStorageKeyTest` | A destination with no icon or group, two destinations with one icon, a move that leads nowhere, a changed page ID or group order, a page ID `layout.php` does not publish, and a sidebar storage key that differs between PHP and the module. |
| `SettingsRowTextsTakeTheirStyleTest` | A sentence written straight into `.settings-row-extra` or `.settings-row-key` rather than into a `.settings-row-desc` or a callout, which would show at the page's body size and color. |
| `SettingsFormsAreBoundOnEveryPageTest` | A scalar page whose form or active sidebar link is never bound. |
| `SettingsPagesSaveRuleTest` | A setting on a page with no Save button, a row of a page of settings that saves itself, and a control acting at once that is not listed with its reason. |
| `LayoutCascadeTest`, `ImportMapCoversEveryModuleTest` | A CSS module or a JS module missing from `layout.php`. |
| `SettingsSearchIndexTest` | A registered key with a settings row the index cannot find, a settings view with no page icon, and an entry pointing at a section its page does not render. |
| `SettingsSearchControllerTest`, `GlobalSettingsSearchIsOnEveryPageTest` | The endpoint's grouping, values, empty states, and escaping, and a page or popover the search cannot reach. |
| `tests/js/settings-*.test.js` | Each module's behavior: the rail, the search keys, the sidebar groups, the Show Advanced switch, Reset, and the dirty tracker. |
| `npm run lint:css` | A raw color, a radius, or font size off the scale, a selector over 0,4,1, and a declaration block duplicated across the settings family. |
| The visual suite | A page-level horizontal scrollbar, a header that scrolls away, and pixel drift from the baselines at the three gates. |

## A new settings page

1. Add the `SettingsDestination` case in sidebar order, with its group, icon, and label, then the
   controller, the view, and the route.
2. A page with a scalar form adds a `SettingsPage` case whose value is the view's filename, and
   its save route calls `saveScalarPage()`.
3. Write the view on the template, one partial per section under `partials/settings/<slug>/`,
   with the rows in the row recipes and every key a literal.
4. Put Advanced and Development options on the section, never as a chip on a row.
5. A page with a settings form joins `initSettingsForms`'s list in `app/settings-page-catalog`.
6. Add the page's row to the status table below.
7. Run the mirror test of every changed file, the full PHP suite, `npm test`,
   `npm run lint:css` and `npx eslint .`.
8. Photograph the page at the three gates, look at all three, and regenerate its baselines.

## Page status

The view is the file under `src/Web/Views/pages/settings/`, and the status is one of
`On the shell`, `Old layout`, and `Not a settings form`.
`SettingsViewsUseTheSharedControlsTest` parses this table, and a view with no row fails it.

| Page | View | Status |
|---|---|---|
| Media Table | `media-table.php` | On the shell |
| Tasks | `tasks.php` | On the shell |
| Subtitles | `subtitles.php` | On the shell |
| Scanning | `scanning.php` | On the shell |
| File Naming | `file-naming.php` | On the shell |
| General | `general.php` | On the shell |
| Media Tools | `tools.php` | On the shell |
| Security | `security.php` | On the shell |
| Database | `database.php` | On the shell |
| Backups | `backups.php` | On the shell |
| Events | `events.php` | On the shell |
| Logs | `logs.php` | On the shell |
| Trash | `trash.php` | On the shell |
| Libraries | `libraries.php` | On the shell |
| Connections | `connections.php` | On the shell |
| Metadata | `metadata.php` | On the shell |
| Title Tags | `tags.php` | On the shell |
| Schedules | `schedules.php` | On the shell |
| System Schedules | `system-schedules.php` | On the shell |
| Task Presets | `task-presets.php` | On the shell |
| Script Tasks | `script-tasks.php` | On the shell |
| Triggers | `triggers.php` | On the shell |
| Notifications | `notifications.php` | On the shell |
| Status | `status.php` | On the shell |
| Keyboard | `keyboard.php` | On the shell |
| Desktop | `desktop.php` | On the shell |
| About | `about.php` | On the shell |
| Developer | `developer.php` | Not a settings form |
