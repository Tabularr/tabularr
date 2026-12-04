<?php

declare(strict_types=1);

use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TrackEditor\TrackCustomRuleFormMapper;

/**
 * One custom rule as a card: when it runs, its checkbox, the IF rows of its conditions and
 * the THEN rows of its actions.
 *
 * Conditions joined by AND form a group, and OR starts the next, so a group after an OR is
 * striped apart. Changing when the rule runs redraws the section, because an After rule
 * offers fewer actions and warns about one it cannot take. A rule the rows cannot show posts
 * its stored JSON and saves as it was.
 *
 * @var int $ruleIndex
 * @var array{id: string, enabled: bool, timing: string, conditions: list<array{join: string, source: string, field: string, operator: string, value: string}>, actions: list<array{type: string, value: string, flag: string, state: string, pattern: string, replacement: string, flags: string}>, kept: array<string, mixed>|string|null} $rule
 * @var callable(array<string, string>): string $customEditHtml The htmx attributes of a structural edit, escaped by _custom-rules.php.
 * @var callable(string): string $customAutofocus
 */

$ruleBase = "custom_rules[$ruleIndex]";
$ruleKey = "tpb-rule-$ruleIndex";
$ruleNumber = $ruleIndex + 1;
$conditions = $rule['conditions'];
$actions = $rule['actions'];
$hasOr = in_array('or', array_column(array_slice($conditions, 1), 'join'), true);
$rowState = $rule['enabled'] ? '' : 'is-disabled';
$ruleEnabled = $rule['enabled'];
$ruleTiming = $rule['timing'];
$timingOptions = ['before' => 'Before Standard Rules', 'after' => 'After Standard Rules'];
$refusedAfter = $ruleTiming === 'after'
    && array_filter($actions, static fn(array $action): bool => TrackCustomRuleFormMapper::isRefusedAfter($action)) !== [];
// The id names the rule rather than its place, so focus follows the rule a move takes.
$ruleHandleId = 'tpb-rule-' . ($rule['id'] !== '' ? $rule['id'] : (string) $ruleIndex) . '-handle';
?>
<div class="tpb-crule" role="listitem" aria-label="Rule <?= (int) $ruleNumber ?>" data-tpb-rank-item>
    <input type="hidden" name="<?= ViewEscape::escape($ruleBase) ?>[id]" value="<?= ViewEscape::escape($rule['id']) ?>">
    <?php if ($rule['kept'] !== null): ?>
        <?php $keptJson = is_string($rule['kept']) ? ViewEscape::escape($rule['kept']) : ViewEscape::jsonAttribute($rule['kept']); ?>
        <input type="hidden" name="<?= ViewEscape::escape($ruleBase) ?>[kept]" value="<?= $keptJson ?>">
        <div class="shared-builder-rows tpb-crule-rows">
            <div class="shared-builder-row tpb-crule-row <?= ViewEscape::escape($rowState) ?>">
                <?php $ctlPart = 'enabled'; require __DIR__ . '/_custom-rule-ctl.php'; ?>
                <span class="tpb-crule-lead">IF</span>
                <span class="tpb-crule-text">This rule uses conditions the builder cannot show, so saving keeps it as it is.</span>
                <span class="shared-builder-row-actions"><?php $ctlPart = 'remove'; require __DIR__ . '/_custom-rule-ctl.php'; ?></span>
            </div>
        </div>
    <?php else: ?>
        <div class="segmented-control segmented-control--sm tpb-crule-timing" role="radiogroup" aria-label="When rule <?= (int) $ruleNumber ?> runs">
            <?php foreach ($timingOptions as $timingValue => $timingLabel): ?>
                <?php $timingId = "$ruleKey-timing-$timingValue"; ?>
                <input type="radio" class="segmented-control__input" id="<?= ViewEscape::escape($timingId) ?>" name="<?= ViewEscape::escape($ruleBase) ?>[timing]" value="<?= ViewEscape::escape($timingValue) ?>"<?= $timingValue === $ruleTiming ? ' checked' : '' ?>
                       hx-trigger="change consume"<?= $customEditHtml(['_focus' => $timingId]) ?><?= $customAutofocus($timingId) ?>><label class="segmented-control__item" for="<?= ViewEscape::escape($timingId) ?>"><?= ViewEscape::escape($timingLabel) ?></label>
            <?php endforeach; ?>
        </div>
        <div class="shared-builder-rows<?= $hasOr ? ' shared-builder-rows--grouped' : '' ?> tpb-crule-rows">
            <?php if ($conditions === []): ?>
                <div class="shared-builder-row tpb-crule-row <?= ViewEscape::escape($rowState) ?>">
                    <?php $ctlPart = 'enabled'; require __DIR__ . '/_custom-rule-ctl.php'; ?>
                    <span class="tpb-crule-lead">IF</span>
                    <span class="tpb-crule-text">Every track</span>
                    <span class="shared-builder-row-actions">
                        <button type="button" id="<?= ViewEscape::escape("$ruleKey-cond-0-add") ?>" class="shared-builder-row-action shared-builder-row-add"
                                aria-label="Add a condition to rule <?= (int) $ruleNumber ?>"
                                <?= $customEditHtml(['_edit' => 'add', '_target' => "custom_rules.$ruleIndex.conditions", '_index' => '-1', '_focus' => "$ruleKey-cond-0-source"]) ?><?= $customAutofocus("$ruleKey-cond-0-add") ?>>+</button>
                    </span>
                </div>
            <?php endif; ?>
            <?php $conditionGroup = 0; ?>
            <?php foreach ($conditions as $conditionIndex => $condition): ?>
                <?php
                if ($conditionIndex > 0 && $condition['join'] === 'or') {
                    $conditionGroup++;
                }
                require __DIR__ . '/_custom-condition.php';
                ?>
            <?php endforeach; ?>
            <?php if ($actions === []): ?>
                <div class="shared-builder-row tpb-crule-row <?= ViewEscape::escape($rowState) ?>">
                    <?php $ctlPart = 'remove'; require __DIR__ . '/_custom-rule-ctl.php'; ?>
                    <span class="tpb-crule-lead">THEN</span>
                    <span class="tpb-crule-text">Nothing changes.</span>
                    <span class="shared-builder-row-actions">
                        <button type="button" id="<?= ViewEscape::escape("$ruleKey-act-0-add") ?>" class="shared-builder-row-action shared-builder-row-add"
                                aria-label="Add an action to rule <?= (int) $ruleNumber ?>"
                                <?= $customEditHtml(['_edit' => 'add', '_target' => "custom_rules.$ruleIndex.actions", '_index' => '-1', '_focus' => "$ruleKey-act-0-type"]) ?><?= $customAutofocus("$ruleKey-act-0-add") ?>>+</button>
                    </span>
                </div>
            <?php endif; ?>
            <?php foreach ($actions as $actionIndex => $action): ?>
                <?php require __DIR__ . '/_custom-action.php'; ?>
            <?php endforeach; ?>
        </div>
        <?php if ($hasOr): ?>
            <span class="field-help">Conditions joined by AND form a group, and OR starts the next. A track matches when it meets one whole group.</span>
        <?php endif; ?>
        <?php if ($refusedAfter): ?>
            <?= Callout::open(CalloutTone::Warning, small: true, attributes: ['role' => 'note']) ?>After the standard rules, a rule cannot remove or keep a track, set its language, or set the default or forced flag. Change those actions or run the rule before the standard rules.<?= Callout::close() ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
