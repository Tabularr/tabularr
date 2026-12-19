<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\Models\TitleTagUsage;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\JumpLinks;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\TitleTagChip;
use App\Web\Presenters\ViewEscape;

/**
 * Path navigation, Tags panel body.
 *
 * A jump list, not a filter builder. One click shows the files of the titles that
 * carry one tag. Multi-tag filters stay in the filter builder. Create, merge,
 * archive and workspace stay on Settings, Title Tags, which the header's Manage
 * link opens.
 *
 * Pinned tags come first, then a gap, then the rest by label. There are no Pinned
 * and All headings. The thumbtack on every row already says which group a row is
 * in, lit when pinned and dim when not.
 *
 * Every row is an `<a href>` carrying the destination, so a middle click or a
 * Ctrl-click opens a new tab natively. `ui.tags_all_libraries` picks that
 * destination, and the href names what the left click keeps from the tab, so a new
 * tab matches the left click.
 *
 * Variables injected by the controller:
 *
 * @param list<TitleTagUsage> $tags        Unarchived catalog, pinned first then by label.
 * @param list<string>        $pinnedKeys  Pinned tag keys, in pin order.
 * @param bool      $tagsAllLibraries Selecting a tag jumps to every library first.
 * @param JumpLinks $jumpLinks        Builds each row's href from the tab state.
 * @param string    $notice           One-line message shown above the list, or ''.
 */

/** @var list<TitleTagUsage> $tags */
$tags = $tags ?? [];
/** @var list<string> $pinnedKeys */
$pinnedKeys = $pinnedKeys ?? [];
$tagsAllLibraries = (bool) ($tagsAllLibraries ?? true);
$jumpLinks = ($jumpLinks ?? null) instanceof JumpLinks ? $jumpLinks : new JumpLinks([], true, false, false);
$notice = Cast::toString($notice ?? '');

// A tag replaces the temporary filter, after a jump to every library or inside the places.
$tagHref = static function (TitleTag $tag) use ($tagsAllLibraries, $jumpLinks): string {
    $lens = ['temp_filters' => TitleTag::filterRulesJson($tag->tagKey)];

    return $tagsAllLibraries ? $jumpLinks->toAllLibraries($lens) : $jumpLinks->withinPlaces($lens);
};

$pinnedLookup = array_fill_keys($pinnedKeys, true);
$hasPinned = false;
foreach ($tags as $usage) {
    if (isset($pinnedLookup[$usage->tag->tagKey])) {
        $hasPinned = true;
        break;
    }
}
$groupStartTaken = false;
?>
<div data-jump-list>
<div class="jump-list-header">
    <span><?= Icon::TitleTags->html(); ?>Tags</span>
    <div class="jump-list-header-actions">
        <a class="jump-list-header-btn" href="<?= ViewEscape::escape(AppLink::url(SettingsDestination::Tags)) ?>"
           data-tooltip="Create, merge, and archive tags">Manage</a>
    </div>
</div>
<?php
$searchLabel = 'Search tags';
require __DIR__ . '/_jump-list-search.php';
?>
<?php if ($notice !== ''): ?>
    <div class="jump-list-notice"><?= OptionName::marked($notice) ?></div>
<?php endif; ?>
<div class="jump-list-body" id="path-nav-tags-body" data-jump-list-body>
    <?php if ($tags === []): ?>
        <?php /* An empty catalog and a search that matched nothing are different facts. */ ?>
        <?= EmptyState::line('No tags yet.') ?>
    <?php else: ?>
        <?php foreach ($tags as $usage): ?>
            <?php
            $tag = $usage->tag;
            $isPinned = isset($pinnedLookup[$tag->tagKey]);
            // The divider appears only when both tag groups have visible rows.
            $startsGroup = !$isPinned && $hasPinned && !$groupStartTaken;
            if ($startsGroup) {
                $groupStartTaken = true;
            }
            $count = $usage->effectiveTitleCount;
            // The count is the whole library's, while with the setting off the click
            // narrows to the current folder and preset, so the number and the table
            // that opens disagree. The tooltip says which of the two the number is.
            $countTitle = CountFormatter::withNoun($count, 'title in the library carries this tag', 'titles in the library carry this tag');
            ?>
            <div class="menu-row path-nav-tag-row<?= $isPinned ? ' is-pinned' : '' ?><?= $startsGroup ? ' path-nav-tag-row--group-start' : '' ?>"
                 data-pinned="<?= $isPinned ? '1' : '0' ?>"
                 data-jump-list-search-text="<?= ViewEscape::escape(mb_strtolower($tag->label . ' ' . $tag->tagKey)) ?>">
                <a class="menu-item path-nav-tag-item" data-jump-list-link
                   href="<?= ViewEscape::escape($tagHref($tag)) ?>"
                   data-action="path-nav-tag-go"
                   data-tag-key="<?= ViewEscape::escape($tag->tagKey) ?>"
                   data-tooltip="<?= ViewEscape::escape($countTitle) ?>">
                    <?= TitleTagChip::render($tag) ?>
                    <span class="path-nav-tag-count<?= $count === 0 ? ' is-empty' : '' ?>"><?= ViewEscape::escape(CountFormatter::format($count)) ?></span>
                </a>
                <button type="button"
                        class="btn btn--xs btn--quiet btn--icon path-nav-tag-pin-btn<?= $isPinned ? ' is-pinned' : '' ?>"
                        data-action="path-nav-toggle-tag-pin"
                        data-tag-key="<?= ViewEscape::escape($tag->tagKey) ?>"
                        aria-pressed="<?= $isPinned ? 'true' : 'false' ?>"
                        data-tooltip="<?= $isPinned ? 'Unpin' : 'Pin' ?> <?= ViewEscape::escape($tag->label) ?>"
                        aria-label="<?= $isPinned ? 'Unpin' : 'Pin' ?> <?= ViewEscape::escape($tag->label) ?>">
                    <i class="<?= Icon::Pin->classes() ?>" aria-hidden="true"></i>
                </button>
            </div>
        <?php endforeach; ?>
        <?= EmptyState::line('No tags match.', attributes: ['data-jump-list-no-match' => true, 'hidden' => true]) ?>
    <?php endif; ?>
</div>
</div>
