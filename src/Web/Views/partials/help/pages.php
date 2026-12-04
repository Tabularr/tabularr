<?php
declare(strict_types=1);

use App\Core\Utils\SettingsPath;
use App\Web\Config\Icon;
use App\Web\Config\KeyboardShortcut;
use App\Web\Help\HelpIndex;
use App\Web\Help\HelpPageEntry;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\KeyCaps;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\KeyboardShortcuts\KeyboardShortcutBindings;

/**
 * The list of every help page: the note on the Open Help keys, Start Here, and one card per group
 * with its icon, its line and its pages. The Help page shows it, and so does the help panel when
 * nothing in view has a help page.
 *
 * @var HelpIndex $index Every page.
 */

$sectionsIndex = $index;
require __DIR__ . '/_sections.php';
/** @var callable(string, string=): string $sectionHead */

// A group of more than four pages shows its first three and a button for the rest, as option
// lines fold.
$foldAbove = 4;
$shownFolded = 3;
$startPages = $index->startPages();

// A Start here page shows the icon of the group it belongs to.
$groupIcons = [];
foreach ($index->sections as $section) {
    foreach ($section->groups as $group) {
        foreach ($group->pages as $page) {
            $groupIcons[$page->path] = $group->icon;
        }
    }
}
$openHelpKeys = ($keyboardShortcutBindings ?? null) instanceof KeyboardShortcutBindings
    ? $keyboardShortcutBindings->effective()[KeyboardShortcut::OpenHelp->value] ?? []
    : KeyboardShortcut::OpenHelp->defaultChords();

/** One page as a row: its title as the link and its description after it, indented under its parent. */
$pageRow = static fn(HelpPageEntry $page, bool $hidden): string => '<li' . ($hidden ? ' hidden' : '') . '>'
    . '<a class="help-list-item' . ($page->parent === '' ? '' : ' help-list-item--child') . '" href="' . ViewEscape::escape($page->url()) . '">'
    . '<span class="help-list-title">' . ViewEscape::escape($page->title) . '</span>'
    . '<span class="help-list-desc">' . ViewEscape::escape($page->description) . '</span>'
    . '</a></li>';
?>
<div class="help-index">
    <?php if ($index->sections === []): ?>
        <?= EmptyState::line('No help pages are written yet.') ?>
    <?php else: ?>
        <?php if (HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::HelpPageButtons)): ?>
        <?= Callout::open(CalloutTone::Guide, Icon::Guide, extra: 'help-index-note', tip: HelpTip::HelpPageButtons) ?>
            <?php if ($openHelpKeys === []): ?>
                <span>The <?= Icon::Help->html('help-index-note-glyph') ?> button of a dialog opens its help, and the one at the top right opens the page's. <?= OptionName::html('Open Help') ?> has no key on <?= OptionName::html(SettingsPath::Keyboard->value) ?>.</span>
            <?php else: ?>
                <span><?= KeyCaps::html($openHelpKeys) ?> opens the help of the dialog in front, or of the page when that dialog has none. The <?= Icon::Help->html('help-index-note-glyph') ?> button opens the same help.</span>
            <?php endif; ?>
        <?= Callout::close() ?>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($startPages !== []): ?>
        <section class="settings-section" id="start-here">
            <?= $sectionHead('start-here') ?>
            <div class="card card--flush">
                <ul class="help-start">
                    <?php foreach ($startPages as $page): ?>
                        <li>
                            <a class="help-start-item" href="<?= ViewEscape::escape($page->url()) ?>">
                                <span class="icon-tile icon-tile--sm" aria-hidden="true"><i class="<?= ViewEscape::escape(($groupIcons[$page->path] ?? Icon::Help)->classes()) ?>"></i></span>
                                <span class="help-start-text">
                                    <span class="help-list-title"><?= ViewEscape::escape($page->title) ?></span>
                                    <span class="help-list-desc"><?= ViewEscape::escape($page->description) ?></span>
                                </span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </section>
    <?php endif; ?>

    <?php foreach ($index->sections as $section): ?>
        <?php foreach ($section->groups as $group): ?>
            <?php $folds = count($group->pages) > $foldAbove; ?>
            <?php $groupId = $section->slug . '-' . $group->slug; ?>
            <section class="settings-section help-index-group" id="<?= ViewEscape::escape($groupId) ?>">
                <?= $sectionHead($groupId) ?>
                <div class="card card--flush" data-help-list>
                    <?php if ($group->overview !== null): ?>
                        <a class="help-list-overview" href="<?= ViewEscape::escape($group->overview->url()) ?>">All of <?= ViewEscape::escape($group->title) ?><?= Icon::GroupPage->html('help-list-overview-icon') ?></a>
                    <?php endif; ?>
                    <ul class="help-list">
                        <?php foreach ($group->pages as $position => $page): ?>
                            <?= $pageRow($page, $folds && $position >= $shownFolded) ?>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($folds): ?>
                        <?php $more = count($group->pages) - $shownFolded; ?>
                        <div class="help-list-more" data-help-list-more>
                            <button type="button" class="btn btn--link" data-action="help.more"
                                    aria-label="Show <?= $more ?> more pages"><?= $more ?> More<i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        <?php endforeach; ?>
    <?php endforeach; ?>
</div>
