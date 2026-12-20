<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\StagedChangesPresenter;
use App\Web\Presenters\ViewEscape;

/**
 * What changed between an original and its output, a row per change, as
 * {@see StagedChangesPresenter::summary()} builds the rows. A removed thing is a red chip and
 * a changed value reads old, arrow, new. Included with `$changeRows`, and `$changeListClass`
 * names a variant such as `change-list--strip`, the compare's summary on one wrapping line.
 *
 * @var list<array{label: string, removed: list<string>, added: list<string>, plain: list<string>, from: string, to: string, note: string}> $changeRows
 */

$changeListClass = isset($changeListClass) && is_string($changeListClass) ? $changeListClass : '';
?>
<dl class="change-list<?= $changeListClass !== '' ? ' ' . ViewEscape::escape($changeListClass) : '' ?>">
    <?php foreach ($changeRows as $line): ?>
        <div class="change-list__item">
        <dt><?= ViewEscape::escape($line['label']) ?></dt>
        <dd>
            <?php foreach ($line['removed'] as $item): ?>
                <span class="change-list__removed"><i class="fa-solid fa-minus" aria-hidden="true"></i> <?= ViewEscape::escape($item) ?></span>
            <?php endforeach; ?>
            <?php foreach ($line['added'] as $item): ?>
                <span class="change-list__added"><i class="<?= Icon::AddedItem->classes() ?>" aria-hidden="true"></i> <?= ViewEscape::escape($item) ?></span>
            <?php endforeach; ?>
            <?php foreach ($line['plain'] as $item): ?>
                <?= Badge::html($item) ?>
            <?php endforeach; ?>
            <?php if ($line['from'] !== '' || $line['to'] !== ''): ?>
                <span class="change-list__from"><?= ViewEscape::escape($line['from']) ?></span>
                <i class="<?= Icon::ChangedTo->classes() ?> change-list__arrow" aria-label="to"></i>
                <span class="change-list__to"><?= ViewEscape::escape($line['to']) ?></span>
            <?php endif; ?>
            <?php if ($line['note'] !== ''): ?>
                <span class="change-list__note"><?= OptionName::marked($line['note']) ?></span>
            <?php endif; ?>
        </dd>
        </div>
    <?php endforeach; ?>
</dl>
