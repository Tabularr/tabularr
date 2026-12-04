<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TrackEditor\TrackPresetLabels;

/**
 * The Custom Rules section: a card per rule, each with IF rows of conditions and THEN rows
 * of actions.
 *
 * Changing a condition's source, field or operator, an action's type or flag, or a rule's
 * checkbox redraws the section, because the row's controls change with it. Every control
 * carries an id, so htmx returns focus to it after the swap. A rule's handle moves it by
 * dragging or by Alt and an arrow key, because the rule above wins.
 *
 * @var array{custom_rules: list<array{id: string, enabled: bool, timing: string, conditions: list<array{join: string, source: string, field: string, operator: string, value: string}>, actions: list<array{type: string, value: string, flag: string, state: string, pattern: string, replacement: string, flags: string}>, kept: array<string, mixed>|string|null}>} $state
 * @var array<string, string> $languageNames
 * @var string $focus
 * @var array<string, list<string>> $warnings TrackPresetWarnings, by place
 */

$customRules = $state['custom_rules'];
$customFocus = (string) ($focus ?? '');
$customEditHtml = static fn(array $vals): string => ' hx-post="/partials/ctx-dialog/edit-tracks/preset-builder/form"'
    . ' hx-target="#tpb-section-custom" hx-swap="outerHTML" hx-sync="#track-preset-form:queue all"'
    . ' hx-vals="' . ViewEscape::jsonAttribute(['_section' => 'custom'] + $vals) . '"';
$customAutofocus = static fn(string $id): string => $id === $customFocus ? ' autofocus' : '';
$sourceLabels = TrackPresetLabels::RULE_SOURCES;
$fieldLabels = TrackPresetLabels::RULE_FIELDS;
$operatorLabels = TrackPresetLabels::RULE_OPERATORS;
$actionLabels = TrackPresetLabels::RULE_ACTIONS;
$flagLabels = TrackPresetLabels::FLAGS;
$addRuleId = 'tpb-custom-add';
?>
<section class="tpb-section" id="tpb-section-custom" data-kind="custom" aria-labelledby="tpb-section-custom-title">
    <div class="tpb-section-head">
        <h3 class="tpb-section-title" id="tpb-section-custom-title">Custom Rules</h3>
        <?php if (HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::TrackPresetCustomRules)): ?>
            <?= Callout::open(CalloutTone::Guide, Icon::Guide, small: true, tip: HelpTip::TrackPresetCustomRules) ?><span>A rule before the standard rules reads the file as it is and wins over them. A rule after them reads their result.</span><?= Callout::close() ?>
        <?php endif; ?>
    </div>
    <?php if ($customRules === []): ?>
        <?= EmptyState::line('No custom rules. Use one when the standard rules cannot say what you need.') ?>
    <?php else: ?>
        <div class="tpb-crules" role="list" aria-label="Custom Rules" data-tpb-rank-list>
            <?php foreach ($customRules as $ruleIndex => $rule): ?>
                <?php require __DIR__ . '/_custom-rule.php'; ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php
    $warningsKey = 'custom';
    require __DIR__ . '/_warnings.php';
    ?>
    <div class="tpb-crules-foot">
        <button type="button" id="<?= $addRuleId ?>" class="btn btn--sm"
                <?= $customEditHtml(['_edit' => 'add', '_target' => 'custom_rules', '_focus' => 'tpb-rule-' . count($customRules) . '-cond-0-source']) ?><?= $customAutofocus($addRuleId) ?>>Add Rule</button>
        <?php if (count($customRules) > 1): ?>
            <span class="field-help">Where two rules change the same thing, the rule above wins.</span>
        <?php endif; ?>
    </div>
</section>
