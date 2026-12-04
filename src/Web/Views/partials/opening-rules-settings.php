<?php
declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Library\Extensions\OpeningRules\OpeningRule;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\OpeningRuleText;
use App\Web\Presenters\ViewEscape;

/**
 * The card of the Default Apps section on Settings → Desktop: the rule list, first match
 * wins, that decides what opening a file does.
 *
 * Each row is a line that says what its rule does, and Edit opens the rule in
 * `partials/opening-rule-modal.php`. `app/default-apps` reads a row's rule from
 * `data-opening-rule` and the groups from the card's `data-opening-groups`, posts every change,
 * and puts the card this view answers with in place of the old one.
 *
 * Variables injected by the controller:
 *
 * @var list<array{rule: OpeningRule, extensions: list<string>, taken: list<array{extension: string, group: string}>, group_exists: bool}> $rows
 *     Every rule, in order, with the extensions it opens after the rules above it.
 * @var list<array{name: string, title: string, extensions: list<string>, usedBy: list<string>}> $groups
 *     Every extension group, with the Scanning fields that use it too.
 */
/** @var list<array{rule: OpeningRule, extensions: list<string>, taken: list<array{extension: string, group: string}>, group_exists: bool}> $rows */
$rows = $rows ?? [];
/** @var list<array{name: string, title: string, extensions: list<string>, usedBy: list<string>}> $groups */
$groups = $groups ?? [];
?>
<div id="opening-rules-settings" class="card card--flush" data-settings-form-exclude
     data-opening-groups="<?= ViewEscape::jsonAttribute($groups) ?>" data-on-mount="default-apps.card-mounted">
    <div class="default-apps-rows" role="list" aria-label="Opening rules" data-rule-list>
        <?php foreach ($rows as $rowIndex => $row): ?>
            <?php
            $rule = $row['rule'];
            $isLast = $rule->isEverythingElse();
            $title = OpeningRuleText::groupTitle($rule->group);
            $extensionCount = count($row['extensions']);
            $files = match (true) {
                $isLast               => 'Any other file',
                $extensionCount === 0 => 'None left',
                default               => CountFormatter::withNoun($extensionCount, 'extension', 'extensions'),
            };
            $nothing = OpeningRuleText::nothingLeft($rule, $row['extensions'], $row['taken'], $row['group_exists']);
            $ruleData = [
                'id'       => $rule->id,
                'group'    => $rule->group,
                'title'    => $title,
                'kind'     => $rule->choice->kind->value,
                'browser'  => $rule->choice->browserFallback === null ? '' : $rule->choice->browserFallback->value,
                'app'      => $rule->choice->userAppName,
                'isLast'   => $isLast,
                'opensNothing' => $nothing !== '',
            ];
            $base = 'opening-rule-' . $rule->id;
            ?>
            <div class="default-apps-row<?= $isLast ? ' default-apps-row--last' : '' ?>" role="listitem" aria-label="<?= ViewEscape::escape($title) ?>"
                 data-rule-item data-rule-id="<?= ViewEscape::escape($rule->id) ?>"<?= $isLast ? ' data-rule-everything-else' : '' ?>
                 data-opening-rule="<?= ViewEscape::jsonAttribute($ruleData) ?>">
                <div class="shared-builder-row-ctl">
                    <?php if (!$isLast): ?>
                        <button type="button" class="shared-builder-drag-handle" id="<?= ViewEscape::escape($base) ?>-handle" draggable="true"
                                aria-label="Move <?= ViewEscape::escape($title) ?>" aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown"
                                data-tooltip="Drag, or press Alt and an arrow key, to move this rule.">&#x28FF;</button>
                        <span class="shared-builder-row-num" aria-hidden="true"><?= (int) $rowIndex + 1 ?></span>
                    <?php endif; ?>
                </div>
                <div class="default-apps-files">
                    <strong><?= ViewEscape::escape($title) ?></strong>
                    <span class="settings-row-desc"><?= ViewEscape::escape($files) ?></span>
                </div>
                <div class="default-apps-line">
                    <?php if ($nothing !== ''): ?>
                        <span class="default-apps-nothing"><?= ViewEscape::escape($nothing) ?></span>
                    <?php else: ?>
                        <span><?= OpeningRuleText::sentenceHtml($rule->choice) ?></span>
                    <?php endif; ?>
                    <?php // `app/default-apps` fills this in the desktop app when the rule's app is not on that computer.?>
                    <?= InlineStatus::html('', small: true, attributes: ['data-rule-missing-app' => true, 'role' => 'status']) ?>
                </div>
                <button type="button" class="btn btn--sm" id="<?= ViewEscape::escape($base) ?>-edit" data-action="opening-rule.edit"
                        aria-label="Edit the <?= ViewEscape::escape($title) ?> rule">Edit…</button>
            </div>
        <?php endforeach; ?>
    </div>
</div>
