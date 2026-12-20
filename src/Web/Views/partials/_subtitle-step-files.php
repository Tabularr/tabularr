<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\FileIcon;
use App\Web\Presenters\FileNameText;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\SubtitleManager\SubtitleAction;

/**
 * The panel of step 2 for Extract, Embed into the video and Move to Trash: the preset menu
 * and the run options when the task has any, and what the Apply does to each subtitle and
 * each video.
 *
 * Included by partials/subtitle-step.php. The options are drawn by `app/subtitle-step-options`
 * from the schema block, as the Clean panel draws them. See docs/SUBTITLE_MANAGER.md "Front
 * end".
 *
 * @var array<string, mixed> $panel From `SubtitleFileActionStep::panel()`.
 * @var string|null $cspNonce
 * @var SubtitleAction|null $stepAction
 * @var string $headingIconHtml The action's icon, from `SubtitleAction::iconHtml()`.
 */

/** @var array{action: string, heading: string, description: string, options: array{fields: list<array<string, mixed>>, values: array<string, mixed>, presets: list<array{id: int, name: string, task: string, options: array<string, mixed>, menu: array<string, string>}>, preset: string, changed: bool}|null, groups: list<array{videoName: string, title: string, lines: list<array{external: bool, name: string, number: string, about: string, result: string, resultIsFile: bool, resultNote: string, warn: bool}>, notes: list<array{text: string, warn: bool}>}>} $panel */
$options = $panel['options'];
$headingIconHtml = $stepAction?->iconHtml() ?? '';
$optionsLabel = $panel['action'] === 'embed' ? 'Embed Options' : 'Extract Options';
$outcomeLabel = $panel['action'] === 'extract' ? 'Saved as' : ($panel['action'] === 'embed' ? 'Becomes' : 'Result');
?>
<div class="sm-act-head<?= $stepAction?->isDestructive() === true ? ' sm-act-head--danger' : '' ?>">
    <h3><?= $headingIconHtml ?> <?= ViewEscape::escape($panel['heading']) ?></h3>
    <span class="sm-act-desc"><?= OptionName::marked($panel['description']) ?></span>
    <?php if ($options !== null): ?>
        <span class="sm-spacer"></span>
        <?php if ($options['presets'] !== []): ?>
            <?php include __DIR__ . '/_subtitle-step-preset.php'; ?>
        <?php endif; ?>
        <button type="button" class="btn btn--xs btn--ghost" data-action="subtitles.diff-options" aria-expanded="false" aria-controls="sm-file-options"><?= Icon::Options->html() ?> <?= ViewEscape::escape($optionsLabel) ?><?php if ($options['changed']): ?> <?= StateDot::html(StateDotTone::Accent, 'Changed from the defaults') ?><?php endif; ?></button>
    <?php endif; ?>
</div>
<div class="sm-options-layout sm-file-layout">
<div class="sm-options-main">
<div class="sm-step-scroll">
    <?php if ($panel['groups'] === []): ?>
        <?= EmptyState::open(small: true, tag: 'p') ?>Nothing can be <?= ViewEscape::escape($stepAction?->pastParticiple() ?? 'changed') ?>. Check a subtitle on the left<?= $options !== null ? ', or change the options' : '' ?>.<?= EmptyState::close('p') ?>
    <?php else: ?>
        <table class="data-table data-table--sm data-table--sticky data-table--top">
            <thead>
            <tr><th class="sm-col-video">Video</th><th>Subtitle</th><th aria-hidden="true"></th><th><?= ViewEscape::escape($outcomeLabel) ?></th></tr>
            </thead>
            <tbody>
            <?php foreach ($panel['groups'] as $group): ?>
                <?php foreach ($group['lines'] as $index => $line): ?>
                    <tr class="<?= $line['warn'] ? 'is-warning' : '' ?>">
                        <td class="sm-ep" data-tooltip="<?= ViewEscape::escape($group['title']) ?>"><?= $index === 0 ? ViewEscape::name($group['videoName']) : '' ?></td>
                        <td>
                            <span class="sm-origin<?= $line['external'] ? '' : ' sm-origin--embedded' ?>"><?= $line['external'] ? FileIcon::forFile($line['name']) : Icon::SubtitleEmbedded->html() ?></span>
                            <span class="<?= $line['external'] ? 'sm-fn' : '' ?>"><?= $line['external'] ? FileNameText::name($line['name']) : ViewEscape::name($line['name']) ?></span><?php if ($line['number'] !== ''): ?> <span class="sm-muted"><?= ViewEscape::escape($line['number']) ?></span><?php endif; ?>
                            <?php if ($line['about'] !== ''): ?><div class="sm-row-note"><?= ViewEscape::escape($line['about']) ?></div><?php endif; ?>
                        </td>
                        <td class="sm-arrow" aria-hidden="true"><?= Icon::Forward->html() ?></td>
                        <td>
                            <span class="<?= $line['resultIsFile'] ? 'sm-fn' : '' ?>"><?= $line['resultIsFile'] ? FileNameText::name($line['result']) : ViewEscape::escape($line['result']) ?></span>
                            <?php if ($line['resultNote'] !== ''): ?><div class="<?= $line['warn'] ? 'sm-warn-line' : 'sm-row-note' ?>"><?= OptionName::marked($line['resultNote']) ?></div><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php foreach ($group['notes'] as $note): ?>
                    <tr class="sm-ftable-note<?= $note['warn'] ? ' is-warning' : '' ?>">
                        <td></td>
                        <td colspan="3"><?= $note['warn'] ? Icon::StatusWarning->html() : Icon::StatusInfo->html() ?> <?= OptionName::marked($note['text']) ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
    </div>
    <?php if ($options !== null): ?>
        <aside class="sm-options-panel sm-step-options" id="sm-file-options" aria-label="<?= ViewEscape::escape($optionsLabel) ?>" data-step-options hidden>
            <h4><?= ViewEscape::escape($optionsLabel) ?></h4>
            <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" data-step-options-schema><?= ViewEscape::jsonElement(['fields' => $options['fields'], 'values' => $options['values']]) ?></script>
            <div class="sm-step-options-fields" data-step-options-fields data-step-keep="options-fields"></div>
        </aside>
    <?php endif; ?>
</div>
