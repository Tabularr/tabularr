<?php

declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncDirection;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Web\Config\Icon;
use App\Web\Config\TitleTagViews;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\TagFilterText;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagPageSummary;
use App\Web\Query\TagViewPage;

/**
 * The pane of the Title Tags page, the island the left nav loads into `#ttag-pane`.
 *
 * It renders the header of its view, with the button that opens the views below 960px, the search, and `#ttag-pane-results`: the outcome of
 * the last selection action, the view's body, and the pager. The search swaps the results
 * alone, so a keystroke typed while a search is out is never overwritten. The hidden
 * `#ttag-pane-state` inputs and the search carry the view, sort, search, page and page size
 * into every refresh of the pane and every selection action.
 *
 * @param string $view `all`, `local`, `archived`, `app:{id}`, `review`, `group:{id}`, `ungrouped`, `rules` or `policies`
 * @param string $kind `tags`, `app`, `review`, `definitions` or `error`
 * @param TagViewPage<mixed> $rows the page of rows, absent for `error`
 * @param TagPageSummary|null $summary the page's counts, absent for `error`
 * @param TagSyncConnection $connection the connection of an app view
 * @param string $error the reason an `error` pane could not load
 * @param array<string, string> $query the pane's state as its links carry it
 * @param string $activeSort the column the rows are sorted by
 * @param string $activeDir `asc` or `desc`
 * @param bool $sortChanged whether the rows are sorted other than the view opens
 * @param string $q
 * @param string $state an app view's Imported, Skipped or All
 * @param string $notice the outcome of the selection action this pane answers
 * @param bool $noticeIsError
 * @param bool $afterAction the pane answers a selection action that succeeded
 */

/** @var array<int, array<int|string, mixed>> $groupJoinFilters */
$groupJoinFilters = $groupJoinFilters ?? [];
$view = is_string($view ?? null) ? $view : 'all';
$kind = is_string($kind ?? null) ? $kind : 'error';
$summary = ($summary ?? null) instanceof TagPageSummary ? $summary : null;
$query = is_array($query ?? null) ? array_map(static fn(mixed $v): string => is_scalar($v) ? (string) $v : '', $query) : ['view' => $view];
$q = is_string($q ?? null) ? $q : '';
$notice = is_string($notice ?? null) ? $notice : '';
$noticeIsError = (bool) ($noticeIsError ?? false);
$afterAction = (bool) ($afterAction ?? false);
$plural = static fn(int $n, string $one, string $many): string => CountFormatter::withNoun($n, $one, $many);
$paneUrl = static fn(array $params): string => '/partials/tags/view?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

$iconHtml = '<span class="icon-tile" aria-hidden="true">' . Icon::Tag->html() . '</span>';
$title = 'All tags';
$sub = '';
$subHtml = '';
$actionsHtml = '';
$searchLabel = 'Find a tag or a connection tag';
if ($kind === 'error') {
    $title = 'Tag view';
} elseif ($view === 'all' && $summary !== null) {
    $sub = $plural($summary->tagCount, 'tag', 'tags') . ': ' . CountFormatter::format($summary->linkedCount()) . ' linked to a connection, '
        . CountFormatter::format($summary->localCount) . ' local, and ' . CountFormatter::format($summary->archivedCount) . ' archived';
} elseif ($view === 'local') {
    $iconHtml = '<span class="icon-tile" aria-hidden="true">' . Icon::EditItem->html() . '</span>';
    $title = 'Local only';
    $sub = 'Tags that no connection links to. Auto Tagging rules and people assign them.';
    $searchLabel = 'Find a tag';
} elseif ($view === 'panel:shown' || $view === 'panel:hidden') {
    $shown = $view === 'panel:shown';
    $iconHtml = '<span class="icon-tile" aria-hidden="true">' . ($shown ? Icon::PanelTagShown->html() : Icon::PanelTagHidden->html()) . '</span>';
    $title = $shown ? 'Shown in Media Panel' : 'Hidden in Media Panel';
    $sub = $shown ? 'Tags shown in the media panel.' : 'Tags hidden in the media panel remain available in filters and rules.';
    $searchLabel = 'Find a tag or a connection tag';
} elseif ($view === 'archived') {
    $iconHtml = '<span class="icon-tile" aria-hidden="true">' . Icon::Archive->html() . '</span>';
    $title = 'Archived';
    $sub = 'Archived tags stay on their titles and keep syncing, but no longer show in the tag lists and pickers.';
    $searchLabel = 'Find an archived tag';
} elseif ($view === 'ungrouped' && $summary !== null) {
    $iconHtml = '<span class="icon-tile icon-tile--empty" aria-hidden="true">' . Icon::GroupedItems->html() . '</span>';
    $title = 'Ungrouped';
    $sub = $plural($summary->ungroupedCount, 'tag', 'tags') . ' in no group';
    $searchLabel = 'Find a tag in no group';
} elseif (str_starts_with($view, 'group:') && $summary !== null) {
    $groupId = (int) substr($view, 6);
    $searchLabel = 'Find a tag in this group';
    foreach ($summary->groups as $group) {
        if ($group->id === $groupId) {
            $color = $group->colorCssValue();
            $iconHtml = '<span class="icon-tile icon-tile--tone"' . ($color === null ? '' : ' style="--icon-tile-tone:' . ViewEscape::escape($color) . '"')
                . ' aria-hidden="true">' . ($group->icon === null ? Icon::GroupedItems->html() : '<i class="fa-solid ' . ViewEscape::escape($group->icon) . '"></i>') . '</span>';
            $title = $group->name;
            $joinHtml = TagFilterText::anyHtml($groupJoinFilters[$group->id] ?? []);
            $subHtml = ViewEscape::escape($plural($summary->groupTagCount($group->id), 'tag', 'tags'))
                . ($joinHtml === '' ? '' : ', and new tags whose ' . $joinHtml . ' join this group');
        }
    }
} elseif ($kind === 'app' && ($connection ?? null) instanceof TagSyncConnection) {
    $settings = $connection->settings;
    $appName = ConnectionTypeCatalog::label($connection->type);
    $iconHtml = ServiceMark::html($connection->type);
    $title = $connection->name;
    $searchLabel = 'Find a ' . $appName . ' ' . ConnectionTypeCatalog::tagNoun($connection->type);
    $modeName = match ($settings->mode) {
        TagSyncMode::Automatic => 'Automatic',
        TagSyncMode::Review => 'Review',
        TagSyncMode::Off => 'Off',
    };
    $parts = [$modeName];
    if ($settings->mode !== TagSyncMode::Off) {
        $parts[] = $settings->direction === TagSyncDirection::Both ? 'new links sync both ways with ' . $appName : 'new links pull from ' . $appName;
    }
    $dates = ($dateFormatter ?? null) instanceof DateFormatter ? $dateFormatter : null;
    $parts[] = $settings->lastRunAt === null || $settings->lastRunAt === ''
        ? 'not synced'
        : 'synced ' . ($dates !== null ? $dates->eventHtml($settings->lastRunAt) : ViewEscape::escape($settings->lastRunAt));
    $dotState = $summary?->connection($connection->connectionId)?->state() ?? $settings->mode->value;
    $subHtml = StateDot::html(StateDotTone::forTagSync($dotState)) . ' '
        . ViewEscape::escape(array_shift($parts)) . ', ' . implode(', ', array_map(
            static fn(string $part): string => str_contains($part, '<time') ? $part : ViewEscape::escape($part),
            $parts,
        ));
    if ($settings->mode !== TagSyncMode::Off) {
        $actionsHtml = '<button type="button" class="btn btn--ghost btn--sm" hx-post="/ui/tags/sync/' . (int) $connection->connectionId . '/run"'
            . ' hx-target="#ttag-apps" hx-swap="outerHTML" hx-sync="#ttag-apps:replace">' . Icon::Rescan->html() . ' Sync Now</button>';
    }
    $actionsHtml .= '<button type="button" class="btn btn--ghost btn--sm" hx-get="/partials/tags/sync/' . (int) $connection->connectionId . '"'
        . ' hx-target="#ctx-dialog-anchor" hx-swap="innerHTML">' . Icon::Settings->html() . ' Settings</button>';
} elseif ($view === 'review') {
    $iconHtml = '<span class="icon-tile" aria-hidden="true"><i class="fa-solid fa-inbox"></i></span>';
    $title = 'To review';
    $sub = 'A connection whose sync mode is Review imports no new tag until you choose. A skipped tag stays skipped until you restore it.';
    $searchLabel = 'Find a connection tag';
} elseif ($view === 'unlinked') {
    $iconHtml = '<span class="icon-tile" aria-hidden="true">' . Icon::UnlinkAppTag->html() . '</span>';
    $title = 'Unlinked';
    $sub = 'Connection tags you unlinked, or whose tag here you deleted, stay out of future imports. Remove a block to let that connection’s sync settings decide what happens next.';
    $searchLabel = 'Find an unlinked tag or connection';
} elseif ($view === 'rules') {
    $iconHtml = '<span class="icon-tile" aria-hidden="true">' . Icon::AutomaticRule->html() . '</span>';
    $title = TitleTagViews::SEARCHED['rules']['label'];
    $sub = TitleTagViews::SEARCHED['rules']['description'];
    $searchLabel = 'Find a rule';
    $actionsHtml = '<button type="button" class="btn btn--ghost btn--sm" hx-get="/partials/tags/rules/starters" hx-target="#ctx-dialog-anchor" hx-swap="innerHTML">'
        . Icon::AutomaticRule->html() . ' Starter Rules</button>'
        . '<button type="button" class="btn btn--primary btn--sm" data-ttag-new-rule>' . Icon::AddItem->html() . ' New Rule</button>';
} elseif ($view === 'sets') {
    $iconHtml = '<span class="icon-tile" aria-hidden="true">' . Icon::BuilderTemplate->html() . '</span>';
    $title = TitleTagViews::SEARCHED['sets']['label'];
    $sub = TitleTagViews::SEARCHED['sets']['description'];
    $actionsHtml = '<button type="button" class="btn btn--ghost btn--sm" data-ttag-set-from-file>' . Icon::Import->html() . ' Import from File…</button>'
        . '<button type="button" class="btn btn--ghost btn--sm" data-ttag-set-export>' . Icon::Export->html() . ' Export Tag Set…</button>';
} elseif ($view === 'policies') {
    $iconHtml = '<span class="icon-tile" aria-hidden="true">' . Icon::Security->html() . '</span>';
    $title = 'Safety policies';
    $sub = 'A policy keeps tasks from changing the files of titles that carry its tags.';
    $searchLabel = 'Find a policy';
    $actionsHtml = '<button type="button" class="btn btn--primary btn--sm" data-ttag-new-policy>' . Icon::AddItem->html() . ' New Policy</button>';
}
if ($kind === 'tags' && str_starts_with($view, 'group:')) {
    $actionsHtml .= '<button type="button" class="btn btn--ghost btn--sm" hx-get="/partials/tags/group-editor?id=' . (int) substr($view, 6) . '"'
        . ' hx-target="#ctx-dialog-anchor" hx-swap="innerHTML">' . Icon::EditItem->html() . ' Edit Group</button>';
}
/** @var string $subHtml the header's second line: an app's status line and a group's join filters are built as markup, and the rest is text escaped here */
$subHtml = $subHtml !== '' ? $subHtml : ViewEscape::escape($sub);
/** @var string $actionsHtml the header's buttons, built above from literals */
// New Tag opens the tag editor, and a new tag made from a group's pane starts in that group.
$newTag = $kind === 'tags' && $view !== 'archived';
$newTagUrl = '/partials/tags/editor' . (str_starts_with($view, 'group:') ? '?group=' . (int) substr($view, 6) : '');
// An app view switches between Imported, Skipped and All, and To review between its apps.
// Each count is taken before the search, so the switch stays true while the results swap.
$switches = [];
if (($rows ?? null) instanceof TagViewPage && $kind === 'app') {
    $openState = $query['state'] ?? 'imported';
    foreach (['imported' => 'Imported', 'skipped' => 'Skipped', 'all' => 'All'] as $key => $label) {
        $switches[] = [$label, $rows->counts[$key] ?? null, $openState === $key, ['state' => $key === 'imported' ? null : $key]];
    }
} elseif (($rows ?? null) instanceof TagViewPage && $kind === 'review' && $rows->counts !== []) {
    $openApp = $query['app'] ?? '';
    $switches[] = ['All', $rows->counts['all'] ?? 0, $openApp === '', ['app' => null]];
    foreach ($rows->counts as $countKey => $count) {
        if (str_starts_with($countKey, 'app:')) {
            $id = substr($countKey, 4);
            $switches[] = [$summary?->connection((int) $id)->name ?? 'Connection ' . $id, $count, $openApp === $id, ['app' => $id], true];
        }
    }
    // The chosen connection keeps its switch once its last row is imported or skipped, so the
    // list's empty line speaks of that connection while the other connections' rows still wait.
    $chosen = $openApp !== '' ? $summary?->connection((int) $openApp) : null;
    if ($chosen !== null && !array_key_exists('app:' . $openApp, $rows->counts)) {
        $switches[] = [$chosen->name, 0, true, ['app' => $openApp], true];
    }
}
$switchHtml = '';
if ($switches !== []) {
    $switchHtml = '<div class="segmented-control ttag-state-switch" role="group" aria-label="' . ($kind === 'app' ? 'Which tags to show' : 'Which connection to show') . '">';
    // A connection's switch is labeled with its name, which keeps its own direction.
    foreach ($switches as $switch) {
        [$label, $count, $pressed, $change] = $switch;
        $labelHtml = ($switch[4] ?? false) ? ViewEscape::name($label) : ViewEscape::escape($label);
        $target = array_diff_key($query, ['page' => true]);
        foreach ($change as $key => $value) {
            if ($value === null) {
                unset($target[$key]);
            } else {
                $target[$key] = $value;
            }
        }
        $switchHtml .= '<button type="button" class="segmented-control__item" aria-pressed="' . ($pressed ? 'true' : 'false') . '"'
            . ' hx-get="' . ViewEscape::escape($paneUrl($target)) . '" hx-target="#ttag-pane" hx-swap="outerHTML">' . $labelHtml
            . ($count === null ? '' : ' <span class="ttag-state-count">' . CountFormatter::format($count) . '</span>') . '</button>';
    }
    $switchHtml .= '</div>';
}
/** @var string $switchHtml the view's switch, built above from escaped labels, isolated names, and numbers */
?>
<section id="ttag-pane" class="ttag-pane" data-view="<?= ViewEscape::escape($view) ?>"<?= $afterAction ? ' data-selection="clear"' : '' ?> aria-labelledby="ttag-pane-title"
         hx-get="/partials/tags/view" hx-include="#ttag-pane-state, #ttag-pane-search" hx-disinherit="hx-include hx-target"
         hx-target="this" hx-trigger="ttag-sync-changed from:body, titleTagsChanged from:body delay:500ms, title-tags-refresh from:body, live-updates-opened from:body"
         hx-swap="outerHTML" data-live-morph>
    <header class="ttag-pane-head">
        <button type="button" class="btn ttag-views" data-ttag-views aria-expanded="false" aria-controls="ttag-nav">
            <span class="ttag-views-icon" data-ttag-views-icon aria-hidden="true"></span>
            <span class="ttag-views-label"><?= ViewEscape::name($title) ?></span>
            <span class="ttag-nav-count" data-ttag-views-count></span>
            <i class="fa-solid fa-chevron-down ttag-bulk-caret" aria-hidden="true"></i>
        </button>
        <?= $iconHtml ?>
        <div class="ttag-pane-title">
            <h2 id="ttag-pane-title"><?= ViewEscape::name($title) ?></h2>
            <?php if ($subHtml !== ''): ?>
                <p class="ttag-pane-sub"><?= $subHtml ?></p>
            <?php endif; ?>
        </div>
        <?php if ($actionsHtml !== ''): ?>
            <div class="ttag-pane-actions"><?= $actionsHtml ?></div>
        <?php endif; ?>
    </header>
    <?php if ($kind === 'error'): ?>
        <?= Callout::html(OptionName::marked(is_string($error ?? null) ? $error : 'This view could not load.'), CalloutTone::Danger, Icon::StatusError, attributes: ['role' => 'alert']) ?>
    <?php elseif ($kind === 'sets'): ?>
        <div id="ttag-pane-state" hidden><input type="hidden" name="view" value="sets"></div>
        <?php require __DIR__ . '/pane-sets.php'; ?>
    <?php elseif (($rows ?? null) instanceof TagViewPage): ?>
        <div class="ttag-tool">
            <?= SearchField::open(small: true) ?>
                <input id="ttag-pane-search" class="search-field-input" type="search" name="q" value="<?= ViewEscape::escape($q) ?>" placeholder="<?= ViewEscape::escape($searchLabel) ?>"
                       aria-label="<?= ViewEscape::escape($searchLabel) ?>" autocomplete="off"
                       hx-get="/partials/tags/view" hx-include="#ttag-pane-state" hx-vals='{"page":"1"}'
                       hx-trigger="input changed delay:300ms, search" hx-sync="this:replace"
                       hx-target="#ttag-pane-results" hx-select="#ttag-pane-results" hx-swap="outerHTML">
            <?= SearchField::close() ?>
            <?= $switchHtml ?>
            <span class="ttag-tool-spacer"></span>
            <?php if ($view === 'rules' && $rows->total > 0): ?>
                <?php // Every rule the search matches, on every page, which the confirm names.?>
                <button type="button" class="btn btn--sm btn--ghost" data-ttag-rules-all="1"><?= Icon::SwitchAllOn->html() ?> Enable All</button>
                <button type="button" class="btn btn--sm btn--ghost" data-ttag-rules-all="0"><?= Icon::SwitchAllOff->html() ?> Disable All</button>
            <?php endif; ?>
            <?php if ($newTag): ?>
                <button type="button" class="btn btn--sm btn--primary" data-setting-key="tags.new" hx-get="<?= ViewEscape::escape($newTagUrl) ?>"
                        hx-target="#ctx-dialog-anchor" hx-swap="innerHTML"><?= Icon::AddItem->html() ?> New Tag</button>
            <?php endif; ?>
        </div>
        <div id="ttag-pane-results" class="ttag-pane-results">
            <div id="ttag-pane-state" hidden>
                <?php foreach (array_diff_key($query, ['q' => true]) as $key => $value): ?>
                    <input type="hidden" name="<?= ViewEscape::escape($key) ?>" value="<?= ViewEscape::escape($value) ?>">
                <?php endforeach; ?>
            </div>
            <?php if ($notice !== ''): ?>
                <?= Callout::html(
                    OptionName::marked($notice),
                    $noticeIsError ? CalloutTone::Danger : CalloutTone::Success,
                    $noticeIsError ? Icon::StatusError : Icon::StatusSuccess,
                    attributes: ['role' => 'status'],
                    extra: 'ttag-pane-notice',
                ) ?>
            <?php endif; ?>
            <?php
            match ($kind) {
                'app' => require __DIR__ . '/pane-app.php',
                'review' => require __DIR__ . '/pane-review.php',
                'unlinked' => require __DIR__ . '/pane-unlinked.php',
                'definitions' => require __DIR__ . '/pane-definitions.php',
                default => require __DIR__ . '/pane-tags.php',
            };
            ?>
            <?php
            $totalPages = max(1, (int) ceil($rows->total / max(1, $rows->per)));
            $pageSizeOptions = [];
            foreach (SettingsRegistry::TITLE_TAG_VIEW_PAGE_SIZES as $size) {
                $pageSizeOptions[] = ['value' => (string) $size, 'label' => (string) $size];
            }
            $baseQuery = array_diff_key($query, ['page' => true]);
            $pagination = [
                'id' => 'ttag-pagination',
                'ariaLabel' => 'Pages of this view',
                'page' => $rows->page,
                'perPage' => $rows->per,
                'total' => $rows->total,
                'totalPages' => $totalPages,
                'rangeStart' => min($rows->total, ($rows->page - 1) * $rows->per + 1),
                'rangeEnd' => min($rows->total, $rows->page * $rows->per),
                'itemSingular' => 'row',
                'itemPlural' => 'rows',
                'pageSizeOptions' => $pageSizeOptions,
                'pageSizeName' => 'per',
                'pageSizeComboId' => 'ttag-page-size',
                'pageSizeAttributes' => [
                    'hx-get' => $paneUrl(array_diff_key($baseQuery, ['per' => true])),
                    'hx-include' => '#ttag-page-size',
                    'hx-trigger' => 'change',
                    'hx-target' => '#ttag-pane',
                    'hx-swap' => 'outerHTML',
                ],
                'pageAttributes' => [
                    'hx-get' => $paneUrl($baseQuery) . '&page={page}',
                    'hx-target' => '#ttag-pane',
                    'hx-swap' => 'outerHTML',
                ],
            ];
            require __DIR__ . '/../../pagination.php';
            ?>
        </div>
    <?php endif; ?>
</section>
<?php if ($afterAction && $summary !== null): ?>
    <?php
    require __DIR__ . '/_header-sub.php';
    /** @var callable(TagPageSummary): string $headerSub */
    ?>
    <p id="ttag-header-sub" class="settings-header-sub" hx-swap-oob="true"><?= ViewEscape::escape($headerSub($summary)) ?></p>
<?php endif; ?>
