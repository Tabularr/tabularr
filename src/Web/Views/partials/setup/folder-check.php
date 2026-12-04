<?php
declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\FolderCheck;
use App\Web\Setup\FolderState;

/**
 * One folder's check in a Libraries step row: the mark, then its file count or what is wrong.
 * The row places the two, so the mark leads the folder and the words close its line.
 *
 * @var FolderCheck $check
 */
[$markClass, $markIcon, $words] = match (true) {
    $check->refusal !== '' => ['is-refused', Icon::StatusError, $check->refusal],
    $check->state === FolderState::Missing => ['is-missing', Icon::StatusWarning, 'Not found on this computer'],
    $check->state === FolderState::Silent => ['is-missing', Icon::StatusWarning, 'Not answering yet'],
    default => [
        'is-ok',
        Icon::StatusSuccess,
        ($check->complete ? '' : 'More than ') . CountFormatter::withNoun($check->files, 'file', 'files'),
    ],
};
?>
<span class="setup-path__icon <?= ViewEscape::escape($markClass) ?>"><i class="<?= ViewEscape::escape($markIcon->classes()) ?>" aria-hidden="true"></i></span><span class="setup-path__meta<?= $check->refusal !== '' ? ' is-refused' : '' ?>"><?= ViewEscape::escape($words) ?></span>
