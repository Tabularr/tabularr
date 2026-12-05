<?php
declare(strict_types=1);

/**
 * The shell of the reusable folder-selection panel.
 *
 * A self-contained folder browser, sandboxed to server-selected roots. See
 * FolderPickerController. It embeds inside any page or modal
 * through an HTMX include (`hx-get="/partials/folder-picker?..."`) and is then
 * driven client-side by `folder-picker.js`, either through `createFolderPicker()`
 * or by auto-init from these data-* attributes.
 *
 * Variables injected by FolderPickerController::shellPartial():
 * @param bool $multi Allow selecting more than one folder.
 * @param string $name Hidden <input name="..."> to own, or '' for none.
 * @param string $target DOM id of an <input> to fill on single-select, or ''.
 * @param string $pickerId Registry id for getFolderPicker(id), or ''.
 * @param string $scope Server-selected root policy name.
 * @param bool $selectCurrent Offer the folder currently being viewed in single selection.
 * @param bool $fill Stretch down a flex column rather than stopping at 320px of rows.
 * @param bool $flush Drop the frame inside a panel that draws its own.
 * @param array<int, array{name?: string, path?: string}> $children Initial level's rows.
 * @param array<int, array{label?: string, path?: string, isCurrent?: bool}> $crumbs Initial breadcrumb.
 * @param string $parentPath Initial level's absolute path; '' is the roots list.
 * @param string $errorMessage Non-empty when no roots were resolvable.
 * @param bool $libraryLevel Offer the Libraries level above Library Paths, as Run Task does.
 * @param list<array{id: int, name: string, paths: list<string>}> $libraries Each library and
 *        its paths, which folder-picker.js reads to say which libraries are checked.
 */

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ViewEscape;

$multi = (bool) ($multi ?? false);
$name = Cast::toString($name ?? '');
$target = Cast::toString($target ?? '');
$pickerId = Cast::toString($pickerId ?? '');
$scope = Cast::toString($scope ?? 'libraries');
$selectCurrent = (bool) ($selectCurrent ?? false);
$fill = (bool) ($fill ?? false);
$flush = (bool) ($flush ?? false);
$errorMessage = Cast::toString($errorMessage ?? '');
$libraryLevel = (bool) ($libraryLevel ?? false);
$libraries = (array) ($libraries ?? []);

?>
<div class="folder-picker<?= $fill ? ' folder-picker--fill' : '' ?><?= $flush ? ' folder-picker--flush' : '' ?>"
     data-folder-picker
     data-picker-id="<?= ViewEscape::escape($pickerId) ?>"
     data-multi="<?= $multi ? '1' : '0' ?>"
     data-name="<?= ViewEscape::escape($name) ?>"
     data-target="<?= ViewEscape::escape($target) ?>"
     data-scope="<?= ViewEscape::escape($scope) ?>"
     data-select-current="<?= $selectCurrent ? '1' : '0' ?>"<?php if ($libraryLevel): ?>
     data-library-level="1" data-libraries="<?= ViewEscape::jsonAttribute(array_values($libraries)) ?>"<?php endif; ?>>
    <?php if ($errorMessage !== ''): ?>
        <?= EmptyState::line($errorMessage, Icon::ErrorAlert, error: true) ?>
    <?php else: ?>
        <div class="folder-picker__level" data-fp-level>
            <?php include __DIR__ . '/folder-picker-rows.php'; ?>
        </div>
    <?php endif; ?>
    <div class="folder-picker__footer" data-fp-footer>
        <span class="folder-picker__selection-summary">
            <span class="folder-picker__selected-count" data-fp-count></span>
            <button type="button" class="folder-picker__clear" data-fp-clear hidden>Clear</button>
        </span>
        <button type="button" class="btn btn--sm btn--ghost folder-picker__select-all" data-fp-select-all hidden>
            Select All
        </button>
        <?php if (!$multi): ?>
            <button type="button" class="btn btn--sm btn--primary folder-picker__select-current"
                    data-fp-select-current<?= $selectCurrent ? '' : ' hidden' ?>>
                Choose This Folder
            </button>
        <?php endif; ?>
    </div>
    <?php if ($name !== ''): ?>
        <input type="hidden" name="<?= ViewEscape::escape($name) ?>" data-fp-hidden value="">
    <?php endif; ?>
</div>
