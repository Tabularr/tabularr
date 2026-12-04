<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The text of a `.plexmatch` or NFO file a run wrote, read only, opened over the task monitor from
 * the row's Files menu. It shows the file as it is now, and says so when the file changed after the
 * run wrote it.
 *
 * @var array{name: string, text: string|null, writtenAt: string, changedSince: bool, error: string} $written
 */

$writtenText = $written['text'];

// The controller gives the time already in the settings' timezone, and always absolute, because it
// follows the word "on". It is shown as given, because the page's date formatter reads every
// string as UTC and would move it by the timezone's offset a second time.
$writtenOn = $written['writtenAt'];
?>
<div class="modal-backdrop" id="written-file-modal" data-modal-dismiss="removeModal" data-on-mount="modal.escape">
    <div class="modal-content modal-size--wide" role="dialog" aria-modal="true" aria-labelledby="written-file-modal-title">
        <div class="modal-header">
            <div class="modal-header__main modal-header__main--icon">
                <?= ModalChrome::titleIcon(Icon::WrittenFile) ?>
                <?= ModalChrome::title('Written File', id: 'written-file-modal-title') ?>
                <?php if ($written['name'] !== ''): ?>
                    <p class="modal-header__subtitle"<?= ValueTitle::attribute($written['name']) ?>><?= ViewEscape::path($written['name']) ?></p>
                <?php endif; ?>
            </div>
            <div class="modal-header__actions">
                <?= ModalChrome::help(HelpDialog::WrittenFile, $helpTopics ?? null) ?>
                <?= ModalChrome::close('Close the written file', ['data-action' => 'modal.remove']) ?>
            </div>
        </div>
        <?php if ($writtenText === null): ?>
            <div class="modal-body">
                <?= EmptyState::html($written['error'], icon: Icon::WrittenFile, error: true) ?>
            </div>
        <?php else: ?>
            <div class="compare-files">
                <span class="compare-files__side">Now</span>
                <span class="compare-files__name"<?= ValueTitle::attribute($written['name']) ?>><?= ViewEscape::path($written['name']) ?></span>
                <span class="compare-files__meta"><?php if ($written['writtenAt'] !== ''): ?><span>Written by this run on <?= ViewEscape::escape($writtenOn) ?></span><?php endif; ?></span>
            </div>
            <div class="compare-scroll">
                <pre class="compare-text"><?= ViewEscape::escape($writtenText) ?></pre>
            </div>
            <p class="compare-foot"><?= $written['changedSince']
                ? 'Read only. The file as it is now, which changed after this run wrote it.'
                : 'Read only. The file as it is now.' ?></p>
        <?php endif; ?>
    </div>
</div>
