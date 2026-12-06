<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Controllers\PathListMode;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\FavoritePathLabel;
use App\Web\Presenters\JumpLinks;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/** Renders grouped Favorites and its optional editor on either surface. */

/** @var array<int, array{id?: string, path?: string, label?: string, icon?: string, group?: string}> $favorites */
$favorites = $favorites ?? [];
$mode = $mode ?? PathListMode::Navigate;
/** @var array{path: string, label: string, group: string, icon: string, editId: string}|null $form */
$form = $form ?? null;
/** @var string $notice */
$notice = $notice ?? '';
$navigate = $mode === PathListMode::Navigate;

// Defines $showPath(), the user's chosen path form, for visible text and tooltips
// only. Every data-* path attribute below stays in server form.
require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */
// Each row's href, the shareable URL a new tab opens. A surface that sends no tab state
// gets the settings' defaults.
$jumpLinks = ($jumpLinks ?? null) instanceof JumpLinks ? $jumpLinks : new JumpLinks([], true, false, false);

/** Uses a saved label or a folder label with its show's context. */
$displayLabel = static function (string $path, string $label): string {
    if ($label !== '') {
        return $label;
    }
    return FavoritePathLabel::suggest($path);
};

// Favorites, grouped.
$groups = [];
$groupOrder = [];
foreach ($favorites as $fav) {
    $g = (string) ($fav['group'] ?? '');
    if (!isset($groups[$g])) {
        $groups[$g] = [];
        $groupOrder[] = $g;
    }
    $groups[$g][] = $fav;
}

// The header names what an open form does, so Add is not offered while one is open.
$formTitle = match (true) {
    $form === null => 'Favorites',
    $form['editId'] !== '' => 'Edit favorite',
    default => 'Add favorite',
};

$favJson = ViewEscape::jsonAttribute(array_column($favorites, 'path'));
?>
<div data-jump-list data-path-list="favorites" data-path-list-favorites="<?= $favJson ?>">
<div class="jump-list-header">
    <span><i class="<?= Icon::FavoriteSelected->classes() ?>" aria-hidden="true"></i><?= $formTitle ?></span>
    <?php if ($form === null): ?>
        <div class="jump-list-header-actions">
            <button type="button" class="jump-list-header-btn"
                    data-path-list-action="add"
                    data-tooltip="<?= $navigate ? 'Add the current folder' : 'Add the destination folder' ?>">
                <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> Add
            </button>
        </div>
    <?php endif; ?>
</div>
<?php if ($notice !== ''): ?>
    <div class="jump-list-notice"><?= EmptyState::line($notice, error: true) ?></div>
<?php endif; ?>
<?php if ($form !== null): ?>
    <?php
    $path = $form['path'];
    $label = $form['label'];
    $group = $form['group'];
    $icon = $form['icon'];
    $editId = $form['editId'];
    require __DIR__ . '/path-list-favorite-form.php';
    ?>
<?php else: ?>
<div class="jump-list-body" data-jump-list-body>
    <?php if (empty($favorites)): ?>
        <?= EmptyState::line('No favorites yet.') ?>
    <?php else: ?>
        <?php foreach ($groupOrder as $groupName): ?>
            <?php if ($groupName !== ''): ?>
                <div class="jump-list-group">
                    <i class="<?= Icon::FolderOpen->classes() ?>" aria-hidden="true"></i>
                    <?= ViewEscape::escape($groupName) ?>
                </div>
            <?php endif; ?>
            <?php foreach ($groups[$groupName] as $fav): ?>
                <?php
                $favPath = (string) ($fav['path'] ?? '');
                $favLabel = (string) ($fav['label'] ?? '');
                $favIcon = (string) ($fav['icon'] ?? '') ?: 'fa-folder';
                $favId = (string) ($fav['id'] ?? '');
                $display = $displayLabel($favPath, $favLabel);
                ?>
                <?php /* Edit and Remove are siblings because a link cannot contain buttons. */ ?>
                <div data-path="<?= ViewEscape::path($favPath) ?>" data-jump-list-search-text="<?= ViewEscape::escape(mb_strtolower($showPath($favPath))) ?>" class="menu-row jump-list-row<?= $groupName !== '' ? ' jump-list-row--grouped' : '' ?>">
                    <<?= $navigate ? 'a' : 'button' ?> class="menu-item jump-list-link"
                       <?= $navigate ? 'href="' . ViewEscape::escape($jumpLinks->toPath($favPath)) . '"' : 'type="button"' ?>
                       data-jump-list-link data-path-list-choose
                      <?= ValueTitle::attribute($showPath($favPath)) ?>>
                        <i class="fa-solid <?= ViewEscape::escape($favIcon) ?> jump-list-icon" aria-hidden="true"></i>
                        <span class="jump-list-text">
                            <span class="jump-list-label"><?= ViewEscape::escape($display) ?></span>
                            <?php if (!$navigate): ?><span class="jump-list-sub"><?= ViewEscape::shownPath($showPath($favPath)) ?></span><?php endif; ?>
                        </span>
                    </<?= $navigate ? 'a' : 'button' ?>>
                    <div class="jump-list-actions">
                        <button type="button" class="btn btn--xs btn--quiet btn--icon" data-tooltip="Edit" aria-label="Edit"
                                data-path-list-action="edit"
                                data-id="<?= ViewEscape::escape($favId) ?>">
                            <i class="fa-solid fa-pencil" aria-hidden="true"></i>
                        </button>
                        <button type="button" class="btn btn--xs btn--quiet btn--icon btn--danger-quiet" data-tooltip="Remove"
                                data-path-list-action="delete"
                                data-id="<?= ViewEscape::escape($favId) ?>">
                            <i class="<?= Icon::DeleteItem->classes() ?>" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
<?php endif; ?>
</div>
