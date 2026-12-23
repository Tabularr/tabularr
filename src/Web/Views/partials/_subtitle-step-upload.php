<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\CommandKey;
use App\Web\Config\Icon;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ComboField;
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
$types = ['full' => 'Full', 'forced' => 'Forced', 'sdh' => 'SDH'];
$languageOptions = [];
foreach ($panel['languages'] as $language) {
    $languageOptions[] = ['value' => $language['code'], 'label' => $language['name']];
}
// A list for every selected row, whose hidden input's change `subtitles.step-combo` reads. Rows
// that differ show Mixed, which cannot be picked.
$stepList = static function (string $field, array $options, string $label, bool $searchable = false) use ($controls): string {
    $value = $controls[$field === 'on_conflict' ? 'conflict' : $field] ?? '';
    if ($value === 'mixed') {
        array_unshift($options, ['value' => 'mixed', 'label' => 'Mixed', 'disabled' => true]);
    }

    return ComboField::html(
        array_map(Cast::toStringKeyedArray(...), array_values($options)),
        $value,
        ['name' => 'upload_' . $field, 'ariaLabel' => $label, 'className' => 'combobox--sm', 'searchable' => $searchable, 'searchPlaceholder' => 'Search languages'],
        ['class' => 'sm-fld-select', 'data-field' => $field, 'data-action-change' => 'subtitles.step-combo'],
    );
};
?>
<div class="sm-act-head">
    <h3><?= Icon::SubtitleReceived->html() ?> Upload Files</h3>
    <span class="sm-act-desc">Each file is named after its video. Language and type come from its name and text.</span>
</div>
<?php if ($panel['rows'] !== []): ?>
<div class="sm-opts sm-upload-opts" data-step-controls>
    <span class="sm-applies" data-step-applies><?= ViewEscape::escape($panel['applies']) ?></span>
    <div class="sm-fld">
        <span class="sm-lab">Language</span>
        <?= $stepList('language', [['value' => '', 'label' => 'Choose…'], ...$languageOptions], 'Language', true) ?>
    </div>
    <div class="sm-fld">
        <span class="sm-lab">Type</span>
        <?= $stepList('type', ComboField::options($types), 'Type') ?>
    </div>
    <?php if ($panel['hasTaken']): ?>
        <div class="sm-fld">
            <span class="sm-lab">Taken Name</span>
            <?= $stepList('on_conflict', [...($controls['conflict'] === '' ? [['value' => '', 'label' => 'Decide…', 'disabled' => true]] : []), ...ComboField::options($conflicts)], 'Taken Name') ?>
        </div>
    <?php endif; ?>
    <?php if (HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::SubtitlesUploadSelect)): ?>
        <?= Callout::open(CalloutTone::Guide, Icon::Guide, small: true, extra: 'sm-upload-hint', tip: HelpTip::SubtitlesUploadSelect) ?><span><?= ViewEscape::escape(CommandKey::current()->label()) ?>+click or Shift+click selects several rows.</span><?= Callout::close() ?>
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
                <tr class="<?= $row['selected'] ? 'is-selected' : '' ?><?= $row['taken'] ? ' is-warning' : '' ?>" data-step-row="<?= ViewEscape::escape($row['key']) ?>" data-language="<?= ViewEscape::escape($row['language']) ?>">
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
                    <td><?= ComboField::html(
                        [['value' => '', 'label' => 'Choose…'], ...$languageOptions],
                        $row['language'],
                        ['ariaLabel' => 'Language for ' . $row['name'], 'className' => 'combobox--sm', 'changeEvent' => true, 'searchable' => true, 'searchPlaceholder' => 'Search languages'],
                        ['class' => 'sm-upload-row-select', 'data-action-change' => 'subtitles.upload-row-select', 'data-field' => 'language'],
                    ) ?></td>
                    <td><?= ComboField::html(
                        ComboField::options($types),
                        $row['type'],
                        ['ariaLabel' => 'Type for ' . $row['name'], 'className' => 'combobox--sm', 'changeEvent' => true],
                        ['class' => 'sm-upload-row-select', 'data-action-change' => 'subtitles.upload-row-select', 'data-field' => 'type'],
                    ) ?></td>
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
