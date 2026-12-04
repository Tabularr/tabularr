<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\NfoCompare\NfoCompareDiff;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The compare dialog of one NFO file: a row per tag, the file as it is beside the file a dry run would
 * write, read only. The unchanged tags are folded at first, as `app/diff-view` draws every diff.
 *
 * @var array{diff: NfoCompareDiff|null, name: string, theirs: bool, another?: bool, fills?: bool, found: bool, changed: string, sources: string, error: string, key: string} $compare
 */

$nfoDiff = $compare['diff'];
$scope = 'nfo-compare';
$nfoKey = $compare['key'];
?>
<div class="modal-backdrop" id="nfo-compare-modal" data-modal-dismiss="removeModal" data-on-mount="modal.escape">
    <div class="modal-content modal-size--wide modal-size--tall" role="dialog" aria-modal="true" aria-labelledby="nfo-compare-modal-title">
        <div class="modal-header">
            <div class="modal-header__main modal-header__main--icon">
                <?= ModalChrome::titleIcon(Icon::CompareVersions) ?>
                <?= ModalChrome::title('Compare NFO File', id: 'nfo-compare-modal-title') ?>
                <?php if ($compare['name'] !== ''): ?>
                    <p class="modal-header__subtitle"<?= ValueTitle::attribute($compare['name']) ?>><?= ViewEscape::path($compare['name']) ?></p>
                <?php endif; ?>
            </div>
            <div class="modal-header__actions">
                <?= ModalChrome::help(HelpDialog::CompareNfoFile, $helpTopics ?? null) ?>
                <?= ModalChrome::close('Close compare', ['data-action' => 'modal.remove']) ?>
            </div>
        </div>
        <?php if ($nfoDiff === null): ?>
            <div class="modal-body">
                <?= EmptyState::html($compare['error'], icon: Icon::CompareVersions, error: true) ?>
            </div>
        <?php else: ?>
            <div class="compare-files">
                <span class="compare-files__side">Now</span>
                <span class="compare-files__name"<?= ValueTitle::attribute($compare['name']) ?>><?= $compare['found'] ? ViewEscape::path($compare['name']) : 'No file yet' ?></span>
                <span class="compare-files__meta"><?php if ($compare['found']): ?><span><?= ($compare['another'] ?? false) ? 'Written by another Tabularr installation' : ($compare['theirs'] ? 'Written by someone else' : 'Written by Tabularr') ?></span><?php if ($compare['changed'] !== ''): ?><span><?= ViewEscape::escape($compare['changed']) ?></span><?php endif; ?><?php endif; ?></span>
                <span class="compare-files__side">After</span>
                <span class="compare-files__name"><?= ($compare['fills'] ?? false) ? 'What Fill Missing Tags would write' : ($compare['theirs'] ? 'What Replace would write' : 'What this run would write') ?></span>
                <span class="compare-files__meta"><?php if ($compare['sources'] !== ''): ?><span><?= ViewEscape::escape($compare['sources']) ?></span><?php endif; ?></span>
            </div>
            <div class="compare-diff" data-on-mount="diff-view.mount" data-diff-mount="<?= ViewEscape::escape($scope) ?>">
                <div class="compare-bar">
                    <?php $diff = $nfoDiff;
            $diffKinds = ['scope' => $scope, 'class' => 'diff-kinds--bare', 'sameTooltip' => 'Shows every tag, the unchanged ones too', 'noun' => 'tag|tags']; ?>
                    <?php include __DIR__ . '/_diff-kinds.php'; ?>
                </div>
                <div class="compare-scroll">
                    <?php include __DIR__ . '/_nfo-diff.php'; ?>
                </div>
            </div>
            <p class="compare-foot">Read only. Worked out from the values and the file as they are now. The dry run wrote nothing.</p>
        <?php endif; ?>
    </div>
</div>
