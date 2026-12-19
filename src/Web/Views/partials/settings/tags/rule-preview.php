<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Models\TitleTagRulePreview;
use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * The dry run of one Auto Tagging rule: the counts, with how many of the unknown titles wait for a
 * value Tabularr is working out again, the sentence its conditions read as, and a
 * sample of the titles it matches. Preview Matches shows it under the rule dialog's conditions,
 * with a Close of its own, and `rule-preview-dialog.php` shows a saved rule's in a dialog of its
 * own, which closes it, so there it has no Close and its sample is open.
 *
 * @param TitleTagRulePreview $preview
 * @param bool $ownDialog whether the dry run fills a dialog of its own
 */

/** @var TitleTagRulePreview $preview */
$ownDialog = isset($ownDialog) && $ownDialog === true;
$matches = count($preview->matchingTitleIds);
$waiting = count($preview->waitingTitleIds);
?>
<div class="ttag-preview">
    <div class="ttag-preview-head">
        <i class="<?= Icon::Preview->classes() ?>"></i>
        <strong><?= ViewEscape::escape(CountFormatter::withNoun($matches, 'title', 'titles')) ?> match</strong>
        <span class="ttag-preview-counts">
            +<?= ViewEscape::escape(CountFormatter::format(count($preview->assignmentTitleIdsToAdd))) ?> to add,
            −<?= ViewEscape::escape(CountFormatter::format(count($preview->assignmentTitleIdsToRemove))) ?> to remove,
            <?= ViewEscape::escape(CountFormatter::format(count($preview->unknownTitleIds))) ?> unknown<?php if ($waiting > 0): ?>
                (<?= ViewEscape::escape(CountFormatter::format($waiting)) ?> <?= $waiting === 1 ? 'waits' : 'wait' ?> for a value Tabularr is working out again)<?php endif; ?>,
            <?= ViewEscape::escape(CountFormatter::format(count($preview->excludedTitleIds))) ?> excluded
        </span>
        <?php if (!$ownDialog): ?>
            <button type="button" class="btn btn--ghost btn--sm ttag-preview-close" data-ttag-preview-close>
                <i class="<?= Icon::Close->classes() ?>"></i>
            </button>
        <?php endif; ?>
    </div>
    <p class="ttag-preview-explanation"><?= ViewEscape::escape($preview->explanation) ?></p>
    <?php if ($preview->unknownReasons !== []): ?>
        <p class="ttag-preview-note">
            Unknown titles are preserved, never assigned or removed:
            <?= ViewEscape::escape(implode('; ', $preview->unknownReasons)) ?>.
        </p>
    <?php endif; ?>
    <?php if ($preview->matchSample !== []): ?>
        <details class="ttag-preview-sample"<?= $ownDialog ? ' open' : '' ?>>
            <summary>Matching Sample (<?= ViewEscape::escape(CountFormatter::format(count($preview->matchSample))) ?>)</summary>
            <ul>
                <?php foreach ($preview->matchSample as $sample): ?>
                    <li><code>#<?= (int) $sample['id'] ?></code> <?= ViewEscape::name($sample['title']) ?></li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endif; ?>
</div>
