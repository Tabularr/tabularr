<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\FileNameText;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\OptionLines;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The Upload panel shows the names and choices the plan sends to the task. A taken name
 * starts with no choice and a Decide badge.
 */

/** @var array{rows: list<array{key: string, videoName: string, name: string, reason: string, targetName: string, shownName: array{stem: string, suffix: string}, language: string, type: string, converted: bool, taken: bool, conflict: string, selected: bool, keepBoth: string, videoId: int, lastCueMs: int, runtimeMs: int}>, languages: list<array{code: string, name: string}>, controls: array{language: string, type: string, conflict: string}, hasTaken: bool, applies: string, focus: array{key: string, videoId: int}|null} $panel */
/** @var bool $hasRefused */
$controls = $panel['controls'];
$focus = $panel['focus'];
$conflicts = ['replace' => 'Replace', 'keep_both' => 'Keep Both', 'skip' => 'Skip'];
?>
<div class="sm-act-head">
    <h3><?= Icon::SubtitleReceived->html() ?> Upload Files</h3>
    <span class="sm-act-desc">Each file is named after its video. Language and type come from its name and text.</span>
</div>
<?php if ($panel['rows'] !== []): ?>
<div class="sm-opts sm-upload-opts" data-step-controls>
    <span class="sm-applies" data-step-applies><?= ViewEscape::escape($panel['applies']) ?></span>
    <label class="sm-fld">
        <span class="sm-lab">Language</span>
        <select class="control control--sm sm-fld-select" data-field="language" data-action-change="subtitles.step-select">
            <?php if ($controls['language'] === 'mixed'): ?><option value="mixed" selected disabled>Mixed</option><?php endif; ?>
            <option value=""<?= $controls['language'] === '' ? ' selected' : '' ?>>Choose…</option>
            <?php foreach ($panel['languages'] as $language): ?>
                <option value="<?= ViewEscape::escape($language['code']) ?>"<?= $controls['language'] === $language['code'] ? ' selected' : '' ?>><?= ViewEscape::textName($language['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label class="sm-fld">
        <span class="sm-lab">Type</span>
        <select class="control control--sm sm-fld-select" data-field="type" data-action-change="subtitles.step-select">
            <?php if ($controls['type'] === 'mixed'): ?><option value="mixed" selected disabled>Mixed</option><?php endif; ?>
            <?php foreach (['full' => 'Full', 'forced' => 'Forced', 'sdh' => 'SDH'] as $value => $label): ?>
                <option value="<?= ViewEscape::escape($value) ?>"<?= $controls['type'] === $value ? ' selected' : '' ?>><?= ViewEscape::escape($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php if ($panel['hasTaken']): ?>
        <label class="sm-fld">
            <span class="sm-lab">Taken Name</span>
            <select class="control control--sm sm-fld-select" data-field="on_conflict" data-action-change="subtitles.step-select">
                <?php if ($controls['conflict'] === 'mixed'): ?><option value="mixed" selected disabled>Mixed</option><?php endif; ?>
                <?php if ($controls['conflict'] === ''): ?><option value="" selected disabled>Decide…</option><?php endif; ?>
                <?php foreach ($conflicts as $value => $label): ?>
                    <option value="<?= ViewEscape::escape($value) ?>"<?= $controls['conflict'] === $value ? ' selected' : '' ?>><?= ViewEscape::escape($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    <?php endif; ?>
    <?php if (HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::SubtitlesUploadSelect)): ?>
        <?= Callout::open(CalloutTone::Guide, Icon::Guide, small: true, extra: 'sm-upload-hint', tip: HelpTip::SubtitlesUploadSelect) ?><span>Ctrl-click or Shift-click selects several rows.</span><?= Callout::close() ?>
    <?php endif; ?>
</div>
<?php endif; ?>
<div class="sm-step-scroll">
    <?php if ($panel['rows'] === []): ?>
        <?= EmptyState::open(small: true, tag: 'p') ?><?= $hasRefused
            ? 'No received file can upload yet. Check the reasons on the left.'
            : 'No received file is ready. Choose a video in step 1 or check a file on the left.' ?><?= EmptyState::close('p') ?>
    <?php else: ?>
        <table class="data-table data-table--sm data-table--sticky data-table--top data-table--select data-table--fixed sm-upload-rows" data-step-table>
            <thead><tr><th>Video</th><th>Received File</th><th aria-hidden="true"></th><th>Saved As</th><th>Language</th><th>Type</th></tr></thead>
            <tbody>
            <?php foreach ($panel['rows'] as $row): ?>
                <tr class="<?= $row['selected'] ? 'is-selected' : '' ?><?= $row['taken'] ? ' is-warning' : '' ?>" data-step-row="<?= ViewEscape::escape($row['key']) ?>">
                    <td class="sm-ep"><?= ViewEscape::name($row['videoName']) ?></td>
                    <td><span class="sm-fn is-old"><?= FileNameText::name($row['name']) ?></span>
                        <?php if ($row['reason'] !== ''): ?><div class="sm-upload-evidence"><?= Badge::html($row['reason'], BadgeTone::Muted, small: true) ?></div><?php endif; ?>
                        <?php if ($row['converted']): ?><div class="sm-upload-evidence"><?= Badge::html('Converted to SRT', BadgeTone::Muted, small: true) ?></div><?php endif; ?>
                    </td>
                    <td class="sm-arrow" aria-hidden="true"><?= Icon::Forward->html() ?></td>
                    <td><span class="sm-fn"<?= ValueTitle::attribute($row['targetName']) ?>><bdi><?= FileNameText::html($row['shownName']['stem']) ?><wbr><span class="sm-c"><?= FileNameText::html($row['shownName']['suffix']) ?></span></bdi></span>
                        <?php if ($row['taken']): ?>
                            <div class="sm-warn-line"><?= Icon::StatusWarning->html() ?> A file with this name exists.
                                <?php if ($row['conflict'] === ''): ?><?= Badge::html('Decide', BadgeTone::Warning, small: true) ?><?php endif; ?>
                            </div>
                            <div class="segmented-control segmented-control--sm sm-decide" role="radiogroup" aria-label="Taken name">
                                <?php foreach ($conflicts as $value => $label): ?>
                                    <button type="button" role="radio" class="segmented-control__item<?= $row['conflict'] === $value ? ' is-active' : '' ?>" aria-checked="<?= $row['conflict'] === $value ? 'true' : 'false' ?>"
                                            data-action="subtitles.step-conflict" data-value="<?= ViewEscape::escape($value) ?>"><?= ViewEscape::escape($label) ?></button>
                                <?php endforeach; ?>
                            </div>
                            <div class="sm-decide-help"><?= OptionLines::html('', [
                                'Replace' => 'moves the old file to the trash.',
                                'Keep Both' => 'adds a counter before the language.',
                                'Skip' => 'leaves this file received.',
                            ]) ?></div>
                        <?php endif; ?>
                    </td>
                    <td><select class="control control--sm sm-upload-row-select" aria-label="Language for <?= ViewEscape::escape($row['name']) ?>" data-action-change="subtitles.upload-row-select" data-field="language">
                        <option value=""<?= $row['language'] === '' ? ' selected' : '' ?>>Choose…</option>
                        <?php foreach ($panel['languages'] as $language): ?>
                            <option value="<?= ViewEscape::escape($language['code']) ?>"<?= $row['language'] === $language['code'] ? ' selected' : '' ?>><?= ViewEscape::textName($language['name']) ?></option>
                        <?php endforeach; ?>
                    </select></td>
                    <td><select class="control control--sm sm-upload-row-select" aria-label="Type for <?= ViewEscape::escape($row['name']) ?>" data-action-change="subtitles.upload-row-select" data-field="type">
                        <?php foreach (['full' => 'Full', 'forced' => 'Forced', 'sdh' => 'SDH'] as $value => $label): ?>
                            <option value="<?= ViewEscape::escape($value) ?>"<?= $row['type'] === $value ? ' selected' : '' ?>><?= ViewEscape::escape($label) ?></option>
                        <?php endforeach; ?>
                    </select></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($focus !== null): ?>
            <section class="sm-upload-preview" aria-label="Received file preview">
                <div class="sm-upload-preview-head">Cues of the received file</div>
                <div data-upload-preview data-source="<?= ViewEscape::escape($focus['key']) ?>" data-video-id="<?= (int) $focus['videoId'] ?>"></div>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</div>
