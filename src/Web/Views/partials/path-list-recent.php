<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Web\Config\Icon;
use App\Web\Controllers\PathListMode;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\JumpLinks;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/** Renders Recent with searchable path rows and favorite actions. */

$history = $history ?? [];
/** @var array<int, array{path: string}> $history */
$mode = $mode ?? PathListMode::Navigate;
/** @var string $notice */
$notice = $notice ?? '';
$navigate = $mode === PathListMode::Navigate;
/** @var array<string, string> $favoriteIds Favorite id by normalized path. */
$favoriteIds = (array) ($favoriteIds ?? []);

// Defines $showPath(), the user's chosen path form, for visible text and tooltips
// only. Every data-* path attribute below stays in server form.
require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */
// Each row's href, the shareable URL a new tab opens. A surface that sends no tab state
// gets the settings' defaults.
$jumpLinks = ($jumpLinks ?? null) instanceof JumpLinks ? $jumpLinks : new JumpLinks([], true, false, false);
?>
<div data-jump-list data-path-list="recent">
<div class="jump-list-header">
    <span><i class="<?= Icon::RecentItems->classes() ?>" aria-hidden="true"></i>Recent Paths</span>
    <div class="jump-list-header-actions">
        <button type="button" class="jump-list-header-btn"
                data-path-list-action="clear"
                data-tooltip="Clear recent paths">Clear
        </button>
    </div>
</div>
<?php if ($notice !== ''): ?>
    <div class="jump-list-notice"><?= EmptyState::line($notice, error: true) ?></div>
<?php endif; ?>
<?php
$searchLabel = 'Search recent paths';
require __DIR__ . '/_jump-list-search.php';
?>
<div class="jump-list-body" data-jump-list-body>
    <?php if (empty($history)): ?>
        <?= EmptyState::line('No recent paths yet.') ?>
    <?php else: ?>
        <?php foreach ($history as $entry): ?>
            <?php $path = (string) ($entry['path'] ?? ''); ?>
            <?php /* Searched against what the row shows, not the stored form: the user
                     filters the text in front of them. */ ?>
            <div class="menu-row jump-list-row"
                 data-path="<?= ViewEscape::path($path) ?>" data-jump-list-search-text="<?= ViewEscape::escape(mb_strtolower($showPath($path))) ?>">
                <<?= $navigate ? 'a' : 'button' ?> class="menu-item jump-list-link"
                   <?= $navigate ? 'href="' . ViewEscape::escape($jumpLinks->toPath($path)) . '"' : 'type="button"' ?>
                   data-jump-list-link data-path-list-choose
                  <?= ValueTitle::attribute($showPath($path)) ?>>
                    <i class="<?= Icon::Time->classes() ?> jump-list-icon" aria-hidden="true"></i>
                    <span class="jump-list-path"><?= ViewEscape::shownPath($showPath($path)) ?></span>
                </<?= $navigate ? 'a' : 'button' ?>>
                <?php /* A favorite's filled star stays visible, so the list shows which paths
                         are saved without a hover. */ ?>
                <?php $favoriteId = Cast::toString($favoriteIds[PathNormalizer::normalize($path)] ?? ''); ?>
                <div class="jump-list-actions<?= $favoriteId !== '' ? ' jump-list-actions--shown' : '' ?>">
                    <?php if ($favoriteId !== ''): ?>
                        <button type="button" class="btn btn--xs btn--quiet btn--icon"
                                data-path-list-action="edit-favorite"
                                data-id="<?= ViewEscape::escape($favoriteId) ?>"
                                data-tooltip="Edit favorite"
                                aria-label="Edit favorite">
                            <i class="<?= Icon::FavoriteSelected->classes() ?>" aria-hidden="true"></i>
                        </button>
                    <?php else: ?>
                        <button type="button" class="btn btn--xs btn--quiet btn--icon"
                                data-path-list-action="favorite"
                                data-path="<?= ViewEscape::path($path) ?>"
                                data-tooltip="Add to favorites"
                                aria-label="Add to favorites">
                            <i class="<?= Icon::Favorite->classes() ?>" aria-hidden="true"></i>
                        </button>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <?= EmptyState::line('No paths match.', attributes: ['data-jump-list-no-match' => true, 'hidden' => true]) ?>
    <?php endif; ?>
</div>

</div>
