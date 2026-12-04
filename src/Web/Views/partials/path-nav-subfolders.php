<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The subfolder list behind a breadcrumb chevron.
 *
 * Rendered when the user clicks a chevron icon next to a breadcrumb segment.
 * Lists the direct subdirectories of the given parent path as clickable
 * navigation targets.
 *
 * Variables injected by the controller:
 *
 * @param string   $path       Parent directory path.
 * @param string[] $subfolders Sorted list of subdirectory names. An empty list
 *                             renders the "No subfolders" placeholder.
 */

$path = Cast::toString($path ?? '');
/** @var string[] $subfolders */
$subfolders = (array) ($subfolders ?? []);

// Defines $showPath(), the user's chosen path form, for visible text and tooltips
// only. Every data-* path attribute below stays in server form.
require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */
?>
<?php if (empty($subfolders)): ?>
    <?= EmptyState::line('No subfolders') ?>
<?php else: ?>
    <?php foreach ($subfolders as $folder): ?>
        <?php /** @var string $folder */ ?>
        <?php $fullPath = rtrim($path, '/') . '/' . $folder; ?>
        <button type="button"
                class="menu-item"
                data-action="path-nav-go"
                data-path="<?= ViewEscape::path($fullPath) ?>"
               <?= ValueTitle::attribute($showPath($fullPath)) ?>>
            <i class="fa-solid fa-folder jump-list-icon" aria-hidden="true"></i>
            <span class="menu-item-label"><?= ViewEscape::escape($folder) ?></span>
        </button>
    <?php endforeach; ?>
<?php endif; ?>