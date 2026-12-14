<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Config\TitleTagViews;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagPageSummary;

/**
 * The left nav of the Title Tags page, an HTMX island.
 *
 * Each item loads its pane into `#ttag-pane` and replaces the page URL with its view, so a
 * reload lands on the same pane. The counts refresh with the island after any tag, group,
 * link or sync change. `settings-title-tags-page.js` marks the item of the pane on show,
 * because the island does not know which pane is open when it refreshes.
 *
 * Each item carries `$iconHtml`, its glyph, and `$countHtml`, its count or badge, both built
 * in this file from Icon, ServiceMark, a group color and numbers. The label of a connection or a
 * group is a name a person chose, so `$named` lists those views and their labels keep their own
 * direction, while every other label is a fixed word of the page.
 *
 * @param TagPageSummary $summary
 * @param string $activeView the view whose item starts marked, on the page's first render
 * @param bool $outOfBand swap the island out of band, in the answer to an action on the pane
 */

/** @var TagPageSummary $summary */
$activeView = is_string($activeView ?? null) ? $activeView : '';
$outOfBand = (bool) ($outOfBand ?? false);
$count = static fn(int $n): string => '<span class="ttag-nav-count">' . CountFormatter::format($n) . '</span>';
$icon = static fn(string $classes): string => '<i class="' . $classes . ' section-nav-item__icon" aria-hidden="true"></i>';
$dot = static fn(?string $color): string => $color === null
    ? '<span class="ttag-group-dot ttag-group-dot--none" aria-hidden="true"></span>'
    : '<span class="ttag-group-dot" style="--ttag-group-color:' . ViewEscape::escape($color) . '" aria-hidden="true"></span>';
$reviewCount = $summary->reviewCount();

$apps = [];
$named = [];
if ($summary->connections !== []) {
    foreach ($summary->connections as $card) {
        $off = $card->mode === TagSyncMode::Off;
        $named['app:' . $card->connectionId] = true;
        // An Off connection still syncs its linked tags, so it shows its links like any other,
        // and the muted dot its sync card shows marks it off.
        $apps[] = ['app:' . $card->connectionId, ServiceMark::html($card->type, 'sm'), $card->name,
            ($off ? StateDot::html(StateDotTone::forTagSync('off'), 'Sync off') : '') . $count($card->linkCount), $off ? ' is-off' : ''];
    }
    usort($apps, static fn(array $a, array $b): int => strnatcasecmp($a[2], $b[2]));
    $apps[] = ['review', $icon('fa-solid fa-inbox'), 'To review', $reviewCount > 0
        ? Badge::html(CountFormatter::format($reviewCount), BadgeTone::Info, small: true, attributes: ['data-tooltip' => CountFormatter::format($reviewCount) . ' connection tags wait for review'])
        : $count(0), ''];
    $apps[] = ['unlinked', $icon(Icon::UnlinkAppTag->classes()), 'Unlinked', $count($summary->unlinkedCount), ''];
}
$groups = [];
foreach ($summary->groups as $group) {
    $groupColor = $group->colorCssValue();
    $groupIcon = $group->icon === null ? $dot($groupColor)
        : '<i class="fa-solid ' . ViewEscape::escape($group->icon) . ' section-nav-item__icon"'
        . ($groupColor === null ? '' : ' style="color:' . ViewEscape::escape($groupColor) . '"') . ' aria-hidden="true"></i>';
    $named['group:' . $group->id] = true;
    $groups[] = ['group:' . $group->id, $groupIcon, $group->name, $count($summary->groupTagCount($group->id)), ''];
}
usort($groups, static fn(array $a, array $b): int => strnatcasecmp($a[2], $b[2]));
$groups[] = ['ungrouped', $dot(null), 'Ungrouped', $count($summary->ungroupedCount), ''];
$sections = [
    '' => [
        ['all', $icon(Icon::Tag->classes()), 'All tags', $count($summary->tagCount), ''],
        ['local', $icon(Icon::EditItem->classes()), 'Local only', $count($summary->localCount), ''],
        ['archived', $icon(Icon::Archive->classes()), 'Archived', $count($summary->archivedCount), ''],
    ],
    'Connections' => $apps,
    'Groups' => $groups,
    'Media Panel' => [
        ['panel:shown', $icon(Icon::PanelTagShown->classes()), 'Shown', $count($summary->panelShownCount), ''],
        ['panel:hidden', $icon(Icon::PanelTagHidden->classes()), 'Hidden', $count($summary->panelHiddenCount), ''],
    ],
    'Automation' => [
        ['rules', $icon(Icon::AutomaticRule->classes()), TitleTagViews::SEARCHED['rules']['label'], $count($summary->ruleCount), ''],
        ['sets', $icon(Icon::BuilderTemplate->classes()), TitleTagViews::SEARCHED['sets']['label'], '', ''],
        ['policies', $icon(Icon::Security->classes()), 'Safety policies', $count($summary->policyCount), ''],
    ],
];
$sections = array_filter($sections, static fn(array $items): bool => $items !== []);
?>
<nav id="ttag-nav" class="ttag-nav" aria-label="Tag views"<?= $outOfBand ? ' hx-swap-oob="true"' : '' ?>
     hx-get="/partials/tags/nav"
     hx-target="this" hx-disinherit="hx-target" hx-trigger="ttag-sync-changed from:body, ttag-tags-changed from:body, titleTagsChanged from:body delay:500ms, title-tags-refresh from:body, live-updates-opened from:body"
     hx-swap="outerHTML" data-live-morph>
    <?php foreach ($sections as $heading => $items): ?>
        <?php if ($heading === 'Groups'): ?>
            <div class="ttag-nav-heading ttag-nav-heading--action"><?= ViewEscape::escape($heading) ?>
                <button type="button" class="btn btn--icon btn--xs btn--quiet ttag-nav-add" data-tooltip="New Group" aria-label="New Group"
                        hx-get="/partials/tags/group-editor" hx-target="#ctx-dialog-anchor" hx-swap="innerHTML"><?= Icon::AddItem->html() ?></button>
            </div>
        <?php elseif ($heading !== ''): ?>
            <div class="ttag-nav-heading"><?= ViewEscape::escape($heading) ?></div>
        <?php endif; ?>
        <?php foreach ($items as [$view, $iconHtml, $label, $countHtml, $extraClass]): ?>
            <?php
            $url = AppLink::url(SettingsDestination::Tags, query: ['view' => $view]);
            $active = $view === $activeView;
            // A settings search lands on the views it finds, and marks the item.
            $settingKey = TitleTagViews::SEARCHED[$view]['key'] ?? '';
            // The id keys the item by its view, so a refresh that adds or removes a group patches
            // each item into its own node and moves no focus or state to another group.
            $itemId = 'ttag-nav-' . (string) preg_replace('/[^A-Za-z0-9_-]/', '-', $view);
            ?>
            <a id="<?= ViewEscape::escape($itemId) ?>" class="section-nav-item ttag-nav-item<?= ViewEscape::escape($extraClass) ?><?= $active ? ' is-active' : '' ?>" href="<?= ViewEscape::escape($url) ?>" data-view="<?= ViewEscape::escape($view) ?>"<?= $settingKey === '' ? '' : ' data-setting-key="' . ViewEscape::escape($settingKey) . '"' ?><?= str_starts_with($view, 'group:') || $view === 'ungrouped' ? ' data-ttag-drop-group="' . ($view === 'ungrouped' ? '0' : (int) substr($view, 6)) . '"' : '' ?><?= $active ? ' aria-current="page"' : '' ?>
               hx-get="/partials/tags/view?view=<?= ViewEscape::escape(rawurlencode($view)) ?>" hx-target="#ttag-pane" hx-swap="outerHTML"
               hx-replace-url="<?= ViewEscape::escape($url) ?>"><?= $iconHtml ?><span class="ttag-nav-label"><?= isset($named[$view]) ? ViewEscape::name($label) : ViewEscape::escape($label) ?></span><?= $countHtml ?></a>
        <?php endforeach; ?>
    <?php endforeach; ?>
</nav>
