<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Models\TitleTagRulePreview;
use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * Dry-run result for one Auto Tagging rule. Swapped into the rule row's own
 * `#title-tag-rule-preview-{id}` slot, so it reads directly under the rule it
 * describes. A box with a tone is a `.callout`.
 *
 * @param TitleTagRulePreview $preview
 */

/** @var TitleTagRulePreview $preview */
$matches = count($preview->matchingTitleIds);
?>
<div class="ttag-preview">
    <div class="ttag-preview-head">
        <i class="<?= Icon::Preview->classes() ?>"></i>
        <strong><?= ViewEscape::escape(CountFormatter::withNoun($matches, 'title', 'titles')) ?> match</strong>
        <span class="ttag-preview-counts">
            +<?= ViewEscape::escape(CountFormatter::format(count($preview->assignmentTitleIdsToAdd))) ?> to add,
            −<?= ViewEscape::escape(CountFormatter::format(count($preview->assignmentTitleIdsToRemove))) ?> to remove,
            <?= ViewEscape::escape(CountFormatter::format(count($preview->unknownTitleIds))) ?> unknown,
            <?= ViewEscape::escape(CountFormatter::format(count($preview->excludedTitleIds))) ?> excluded
        </span>
        <button type="button" class="btn btn--ghost btn--sm ttag-preview-close" data-ttag-preview-close>
            <i class="<?= Icon::Close->classes() ?>"></i>
        </button>
    </div>
    <p class="ttag-preview-explanation"><?= ViewEscape::escape($preview->explanation) ?></p>
    <?php if ($preview->unknownReasons !== []): ?>
        <p class="ttag-preview-note">
            Unknown titles are preserved, never assigned or removed:
            <?= ViewEscape::escape(implode('; ', $preview->unknownReasons)) ?>.
        </p>
    <?php endif; ?>
    <?php if ($preview->matchSample !== []): ?>
        <details class="ttag-preview-sample">
            <summary>Matching Sample (<?= ViewEscape::escape(CountFormatter::format(count($preview->matchSample))) ?>)</summary>
            <ul>
                <?php foreach ($preview->matchSample as $sample): ?>
                    <li><code>#<?= (int) $sample['id'] ?></code> <?= ViewEscape::escape($sample['title']) ?></li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endif; ?>
</div>
