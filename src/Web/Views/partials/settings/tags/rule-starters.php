<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\TitleTagChip;
use App\Web\Presenters\ViewEscape;

/**
 * The starter Auto Tagging rules, rendered into `#ctx-dialog-anchor`. Add saves one as a rule
 * that is off, and the pane then shows its preview, so nothing is tagged before a person turns
 * it on.
 *
 * @param list<array{id: string, name: string, category: string, description: string, keywords: list<string>, tag: array{label: string, color: string, icon: string}, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<array<string, mixed>>}> $starters
 * @param string $error why the list could not be read
 */

/** @var list<array{id: string, name: string, category: string, description: string, keywords: list<string>, tag: array{label: string, color: string, icon: string}, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<array<string, mixed>>}> $starters */
/** @var string $error */
$byCategory = [];
foreach ($starters as $starter) {
    $byCategory[$starter['category']][] = $starter;
}
?>
<div class="modal-backdrop" data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--md ttag-starters" role="dialog" aria-modal="true" aria-labelledby="ttag-starters-title">
        <div class="modal-header">
            <?= ModalChrome::title('Starter Rules', id: 'ttag-starters-title') ?>
            <?= ModalChrome::help(HelpDialog::TagStarters, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
        </div>
        <div class="modal-body">
            <p class="ttag-starters-lead">Each starter adds a rule that is off, with its tag, and shows the titles it would tag. Turn it on to tag them.</p>
            <?php if ($error !== ''): ?>
                <?= InlineStatus::error($error) ?>
            <?php elseif ($byCategory === []): ?>
                <?= EmptyState::line('No starter rule ships with this version.') ?>
            <?php endif; ?>
            <?php foreach ($byCategory as $category => $list): ?>
                <section class="ttag-starters-group" aria-label="<?= ViewEscape::escape($category) ?>">
                    <h3 class="ttag-starters-heading"><?= ViewEscape::escape($category) ?></h3>
                    <ul class="ttag-starters-list">
                        <?php foreach ($list as $starter): ?>
                            <li class="ttag-starter">
                                <div class="ttag-starter-text">
                                    <span class="ttag-starter-name"><?= ViewEscape::name($starter['name']) ?></span>
                                    <?= TitleTagChip::render(['label' => $starter['tag']['label'], 'color' => $starter['tag']['color'], 'icon' => $starter['tag']['icon']]) ?>
                                    <p class="ttag-starter-desc"><?= OptionName::marked($starter['description']) ?></p>
                                </div>
                                <button type="button" class="btn btn--ghost btn--sm"
                                        hx-post="/ui/tags/rules/starters/add" hx-vals="<?= ViewEscape::jsonAttribute(['id' => $starter['id']]) ?>"
                                        hx-include="#ttag-pane-state, #ttag-pane-search" hx-target="#ttag-pane" hx-swap="outerHTML"
                                        aria-label="Add <?= ViewEscape::escape($starter['name']) ?>"><?= Icon::AddItem->html() ?> Add</button>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endforeach; ?>
        </div>
    </div>
</div>
