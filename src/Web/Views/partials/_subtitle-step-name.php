<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\FileIcon;
use App\Web\Presenters\FileNameText;
use App\Web\Presenters\LongList;
use App\Web\Presenters\OptionLines;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\TrackFlag;
use App\Web\Presenters\ViewEscape;

/**
 * The Label panel of step 2: the bulk controls, which set the selected rows or every row,
 * and a row per subtitle showing it after the change, whose own controls set that row.
 *
 * Included by partials/subtitle-step.php. A changed value carries the modified mark, and a
 * bulk control whose rows hold different values shows Mixed. `app/subtitle-step-table`
 * owns row selection and each row's values, and every change draws the panel again. The
 * language fields and flags are the `lang-field` and `track-flag` components Edit Tracks
 * uses. Under the rows, the cues of the row a person picked, the first row until one is picked,
 * list each cue's number, start, and text, read only, so the text is read before it is labeled.
 *
 * @var array<string, mixed> $panel
 * @var string $labelHtml A Role button's label, which may lead with the flag's icon.
 * @var string|null $cspNonce
 */

/** @var array{cues?: array{focus: string, name: string, external: bool, state: string, reason: string, mercureUrl: string, videoId: int, rows: list<array{n: int, start: string, lines: list<string>, class: string}>}, rows: list<array{key: string, videoName: string, external: bool, number: string, format: string, now: string, after: array{prefix: string, changed: string, suffix: string}, language: array{code: string, name: string, changed: bool}, flags: list<array{field: string, on: bool, changed: bool}>, title: array{value: string, changed: bool}, note: string, modified: bool, taken: bool, conflict: string, keepBoth: string, selected: bool}>, languages: list<array{code: string, name: string, label: string}>, languageNames: array<string, string>, controls: array<string, string>, applies: string, hasExternal: bool, warnings: list<string>} $panel */
$controls = $panel['controls'];
$rowFlags = ['forced' => TrackFlag::Forced, 'default' => TrackFlag::Default, 'sdh' => TrackFlag::HearingImpaired, 'commentary' => TrackFlag::Commentary, 'ad' => TrackFlag::VisualImpaired, 'original' => TrackFlag::Original];
$flagIcon = static fn(TrackFlag $flag): string => '<i class="fa-solid ' . ViewEscape::escape($flag->glyph()) . '" aria-hidden="true"></i>';
// A bulk combobox lists Mixed while its rows differ, so it can show that value.
$combo = static function (string $field, array $options, string $label) use ($controls): string {
    $value = $controls[$field] ?? '';
    if ($value === 'mixed') {
        array_unshift($options, ['value' => 'mixed', 'label' => 'Mixed', 'disabled' => true]);
    }

    return ViewEscape::jsonAttribute(['name' => 'label_' . $field, 'options' => $options, 'value' => $value, 'ariaLabel' => $label, 'className' => 'combobox--sm']);
};
$languageOptions = [['value' => '', 'label' => 'Keep Current']];
foreach ($panel['languages'] as $language) {
    $languageOptions[] = ['value' => $language['code'], 'label' => $language['name']];
}
$roles = ['keep' => 'Keep', 'none' => 'None', 'forced' => $flagIcon(TrackFlag::Forced) . ' Forced', 'default' => $flagIcon(TrackFlag::Default) . ' Default'];
$flagChoices = ['keep' => 'Keep', 'on' => 'On', 'off' => 'Off'];
?>
<div class="sm-act-head">
    <h3><?= Icon::SubtitleLabel->html() ?> Label</h3>
    <span class="sm-act-desc">Each row shows the subtitle after the change. External files are renamed. Embedded tracks change as <span class="option-name">Edit Tracks</span> changes them.</span>
</div>
<div class="sm-opts" data-step-controls>
    <div class="sm-fld">
        <span class="sm-lab">Language</span>
        <div class="sm-label-control" data-field="language" data-combo="<?= $combo('language', $languageOptions, 'Language') ?>" data-action-change="subtitles.step-combo"></div>
    </div>
    <div class="sm-fld">
        <span class="sm-lab">Role</span>
        <span class="segmented-control segmented-control--sm" role="group" aria-label="Role">
            <?php foreach ($roles as $value => $labelHtml):
                $on = $controls['role'] === $value;
                ?>
                <button type="button" class="segmented-control__item<?= $on ? ' is-active' : '' ?>" aria-pressed="<?= $on ? 'true' : 'false' ?>"
                        data-action="subtitles.step-value" data-field="role" data-value="<?= ViewEscape::escape($value) ?>"><?= $labelHtml ?></button>
            <?php endforeach; ?>
        </span>
    </div>
    <details class="sm-label-flags" data-step-keep="label-flags">
        <summary class="btn btn--sm"><?= Icon::TrackProperties->html() ?> Flags <i class="fa-solid fa-caret-down" aria-hidden="true"></i></summary>
        <div class="popover sm-label-flags-panel" role="group" aria-label="Flags">
            <?php foreach (['sdh' => TrackFlag::HearingImpaired, 'commentary' => TrackFlag::Commentary, 'ad' => TrackFlag::VisualImpaired, 'original' => TrackFlag::Original] as $field => $flag): ?>
                <span class="sm-label-flag-row">
                    <span class="sm-label-flag-name"><?= $flagIcon($flag) ?> <?= ViewEscape::name($flag->title()) ?></span>
                    <span class="segmented-control segmented-control--sm" role="group" aria-label="<?= ViewEscape::escape($flag->title()) ?>">
                        <?php foreach ($flagChoices as $value => $label):
                            $on = $controls[$field] === $value;
                            ?>
                            <button type="button" class="segmented-control__item<?= $on ? ' is-active' : '' ?>" aria-pressed="<?= $on ? 'true' : 'false' ?>"
                                    data-action="subtitles.step-value" data-field="<?= ViewEscape::escape($field) ?>" data-value="<?= ViewEscape::escape($value) ?>"><?= ViewEscape::escape($label) ?></button>
                        <?php endforeach; ?>
                    </span>
                </span>
            <?php endforeach; ?>
        </div>
    </details>
    <?php if ($panel['hasExternal']): ?>
        <div class="sm-fld">
            <span class="sm-lab">File name</span>
            <div class="sm-label-control" data-field="file_name" data-combo="<?= $combo('file_name', [['value' => 'video', 'label' => 'Match the Video'], ['value' => 'keep', 'label' => 'Keep the Name']], 'File name') ?>" data-action-change="subtitles.step-combo"></div>
        </div>
    <?php endif; ?>
    <span class="sm-applies" data-step-applies><?= ViewEscape::escape($panel['applies']) ?></span>
</div>
<div class="sm-step-scroll sm-label-rows">
    <?php if ($panel['rows'] === []): ?>
        <?= EmptyState::open(small: true, tag: 'p') ?>No subtitle is selected for this action. Check one on the left.<?= EmptyState::close('p') ?>
    <?php else: ?>
        <table class="data-table data-table--sm data-table--sticky data-table--top data-table--select sm-label-table" data-step-table>
            <thead>
            <tr><th class="sm-col-video">Video</th><th>Subtitle</th><th>Language</th><th>Flags</th><th>Title or File Name</th><th class="sm-col-state"></th></tr>
            </thead>
            <tbody>
            <?php foreach ($panel['rows'] as $row):
                $decide = $row['taken'] && $row['conflict'] === 'skip';
                ?>
                <tr class="<?= ViewEscape::escape(trim(($row['selected'] ? 'is-selected ' : '') . ($row['taken'] ? 'is-warning' : ''))) ?>" data-step-row="<?= ViewEscape::escape($row['key']) ?>">
                    <td class="sm-ep"><?= ViewEscape::name($row['videoName']) ?></td>
                    <td class="sm-label-source">
                        <?php if ($row['external']): ?>
                            <span class="sm-origin"><?= FileIcon::forFile($row['now']) ?></span>
                        <?php else: ?>
                            <span class="sm-origin sm-origin--embedded"><?= Icon::SubtitleEmbedded->html() ?></span>
                            <span class="sm-tn" data-tooltip="Track number"><?= ViewEscape::escape($row['number']) ?></span>
                        <?php endif; ?>
                        <?= Badge::html($row['format'], small: true, mono: true) ?>
                    </td>
                    <td class="sm-label-language">
                        <span class="lang-field<?= $row['language']['changed'] ? ' is-modified' : '' ?>">
                            <input type="text" class="control control--sm control--bare control--fit lang-field-input" data-label-field="language"
                                   value="<?= ViewEscape::escape($row['language']['code']) ?>" placeholder="None" size="<?= max(2, strlen($row['language']['code'])) ?>"
                                   aria-label="Language" spellcheck="false" autocomplete="off" data-action-change="subtitles.label-field">
                            <span class="lang-field-name" aria-hidden="true"><?= ViewEscape::name($row['language']['name']) ?></span>
                            <button type="button" class="lang-field-pick" tabindex="-1" aria-label="Pick language" data-tooltip="Pick language"><i class="fa-solid fa-caret-down" aria-hidden="true"></i></button>
                        </span>
                    </td>
                    <td class="sm-label-flags-cell">
                        <span class="track-flag-group">
                            <?php foreach ($row['flags'] as $flag):
                                $tooltip = $flag['changed']
                                    ? $rowFlags[$flag['field']]->title() . ': ' . ($flag['on'] ? 'on. Was: off' : 'off. Was: on')
                                    : '';
                                ?>
                                <?= TrackFlag::toggle($rowFlags[$flag['field']], $flag['on'], ['data-label-flag' => $flag['field'], 'data-action-change' => 'subtitles.label-flag'], tooltip: $tooltip, extra: $flag['changed'] ? 'is-modified' : '') ?>
                            <?php endforeach; ?>
                        </span>
                    </td>
                    <td class="sm-label-name">
                        <?php if ($row['external']): ?>
                            <span class="sm-fn"><bdi><?= FileNameText::html($row['after']['prefix']) ?><?php if ($row['after']['changed'] !== ''): ?><span class="sm-c"><?= FileNameText::html($row['after']['changed']) ?></span><?php endif; ?><?= FileNameText::html($row['after']['suffix']) ?></bdi></span>
                            <?php if ($row['modified']): ?><div class="sm-row-note">Now <?= FileNameText::name($row['now']) ?></div><?php endif; ?>
                            <?php if ($row['taken']): ?>
                                <div class="sm-warn-line"><?= Icon::StatusWarning->html() ?> Another subtitle of <?= ViewEscape::name($row['videoName']) ?> has this name.</div>
                                <div class="segmented-control segmented-control--sm sm-decide" role="radiogroup" aria-label="Taken name">
                                    <?php foreach (['replace' => 'Replace', 'keep_both' => 'Keep Both', 'skip' => 'Skip'] as $value => $label): ?>
                                        <button type="button" role="radio" class="segmented-control__item<?= $row['conflict'] === $value ? ' is-active' : '' ?>" aria-checked="<?= $row['conflict'] === $value ? 'true' : 'false' ?>"
                                                data-action="subtitles.step-conflict" data-value="<?= ViewEscape::escape($value) ?>"><?= ViewEscape::escape($label) ?></button>
                                    <?php endforeach; ?>
                                </div>
                                <div class="sm-decide-help"><?= OptionLines::html('', [
                                    'Replace' => 'moves the other file to the trash.',
                                    'Keep Both' => 'adds ' . $row['keepBoth'] . ' before the language.',
                                    'Skip' => 'leaves this subtitle as it is.',
                                ]) ?></div>
                            <?php endif; ?>
                        <?php else: ?>
                            <input type="text" class="control control--sm<?= $row['title']['changed'] ? ' is-modified' : '' ?>" data-label-field="title"
                                   value="<?= ViewEscape::escape($row['title']['value']) ?>" placeholder="No title" aria-label="Title"
                                   spellcheck="false" autocomplete="off" data-action-change="subtitles.label-field">
                            <?php if ($row['note'] !== ''): ?><div class="sm-row-note"><?= OptionName::marked($row['note']) ?></div><?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td class="sm-col-state">
                        <?php if ($decide): ?>
                            <?= Badge::html('Decide', BadgeTone::Warning, small: true) ?>
                        <?php elseif ($row['modified']): ?>
                            <?= Badge::html('Modified', BadgeTone::AccentHighlight, small: true) ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <template data-lang-options><?php foreach ($panel['languages'] as $language): ?><button type="button" class="menu-item lang-field-opt" data-value="<?= ViewEscape::escape($language['code']) ?>"><?= ViewEscape::escape($language['label']) ?></button><?php endforeach; ?></template>
        <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" data-lang-names><?= ViewEscape::jsonElement($panel['languageNames']) ?></script>
    <?php endif; ?>
</div>
<?php $cues = $panel['cues'] ?? null; ?>
<?php if ($cues !== null && $cues['focus'] !== ''): ?>
    <section class="sm-label-cues" aria-label="Cues">
        <div class="sm-file-bar" data-step-focus="<?= ViewEscape::escape($cues['focus']) ?>">
            <span class="sm-origin<?= $cues['external'] ? '' : ' sm-origin--embedded' ?>"><?= $cues['external'] ? FileIcon::forFile($cues['name']) : Icon::SubtitleEmbedded->html() ?></span>
            <span class="sm-fname"><?= ViewEscape::name($cues['name']) ?></span>
            <span class="sm-spacer"></span>
            <?php if ($cues['state'] === 'ready'): ?>
                <span class="sm-muted sm-file-pos"><?= ViewEscape::escape(CountFormatter::withNoun(count($cues['rows']), 'cue', 'cues')) ?></span>
            <?php endif; ?>
            <?php if (count($panel['rows']) > 1): ?>
                <span class="sm-muted sm-file-pos">Click a row to show its cues.</span>
            <?php endif; ?>
        </div>
        <div class="sm-step-scroll sm-label-cues-scroll" data-list-scroll>
            <?php if ($cues['state'] === 'pending'): ?>
                <?= EmptyState::open(small: true, attributes: ['role' => 'status', 'data-step-pending' => true, 'data-video-id' => (string) $cues['videoId'], 'data-mercure-url' => $cues['mercureUrl']]) ?>
                    <?= Spinner::html() ?>
                    <span>The video's subtitles are being read. The cues appear when they are ready.</span>
                    <button type="button" class="btn btn--sm" data-recheck="subtitle-step" data-action="subtitles.step-refresh"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Check Again</button>
                <?= EmptyState::close() ?>
            <?php elseif ($cues['state'] !== 'ready'): ?>
                <?= EmptyState::open(small: true, error: true, tag: 'p') ?><?= OptionName::marked($cues['reason'] !== '' ? $cues['reason'] : 'The subtitle could not be read.') ?><?= EmptyState::close('p') ?>
            <?php elseif ($cues['rows'] === []): ?>
                <?= EmptyState::open(small: true, tag: 'p') ?>The subtitle has no cues.<?= EmptyState::close('p') ?>
            <?php else: ?>
                <?php $long = count($cues['rows']) > LongList::CUE_ROWS; ?>
                <table class="data-table data-table--sm data-table--sticky data-table--top sm-label-cue-table" data-label-cues>
                    <thead data-list-head>
                        <tr><th scope="col" class="data-table__num">#</th><th scope="col" class="data-table__num">Start</th><th scope="col">Text</th></tr>
                    </thead>
                    <tbody<?= $long ? ' data-long-body' : '' ?>>
                        <?php if ($long): ?></tbody><script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="text/plain" data-long-list="<?= (int) LongList::CUE_ROWS ?>" data-text="<?= ViewEscape::escape('.sm-sync-text') ?>" data-wide="<?= ViewEscape::escape(implode(' ', LongList::widest(array_map(static fn(array $cue): array => [(string) $cue['n'], $cue['start'], ...LongList::longestLine($cue['lines'])], $cues['rows'])))) ?>"><?php LongList::begin(); ?><?php endif; ?>
                        <?php foreach ($cues['rows'] as $cue): ?>
                            <tr<?= $long ? ' data-size="' . ViewEscape::escape(LongList::size($cue['lines'])) . '"' : '' ?>><td class="data-table__num"><?= (int) $cue['n'] ?></td><td class="data-table__num"><?= ViewEscape::escape($cue['start']) ?></td><td class="sm-sync-text <?= ViewEscape::escape($cue['class']) ?>"><?php foreach ($cue['lines'] as $line): ?><span class="sm-sync-line" dir="auto"><?= ViewEscape::escape($line) ?></span><?php endforeach; ?></td></tr><?= $long ? LongList::END : '' ?>
                        <?php endforeach; ?>
                    <?php if ($long): ?><?php LongList::end(); ?></script><?php else: ?></tbody><?php endif; ?>
                </table>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>
