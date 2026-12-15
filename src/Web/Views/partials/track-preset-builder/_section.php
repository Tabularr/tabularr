<?php

declare(strict_types=1);

use App\Tasks\TrackEdit\StreamKind;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TrackEditor\TrackPresetFormMapper;

/**
 * The settings of one track type, as rows of a described form.
 *
 * A structural edit swaps this whole section, so every control in it carries an id that
 * htmx can return focus to. Edits queue on the form, so each one posts the form as the edit
 * before it left it.
 *
 * @var string $kind
 * @var array<string, mixed> $state
 * @var array<string, string> $languageNames
 * @var string $focus
 * @var bool $convertsToMkv whether the preset turns on Edit Tracks' conversion to MKV
 */

$streamKind = StreamKind::from($kind);
/** @var array<string, array<string, mixed>> $type */
$type = $state[$kind];
$kindTitle = match ($streamKind) {
    StreamKind::Audio => 'Audio',
    StreamKind::Text => 'Subtitles',
    StreamKind::Video => 'Video',
};
$trackNoun = match ($streamKind) {
    StreamKind::Audio => 'audio track',
    StreamKind::Text => 'subtitle',
    StreamKind::Video => 'video track',
};
$focus = (string) ($focus ?? '');
$sectionId = 'tpb-section-' . $kind;
$editAttributesHtml = static fn(array $vals): string => ' hx-post="/partials/ctx-dialog/edit-tracks/preset-builder/form"'
    . ' hx-target="#' . ViewEscape::escape($sectionId) . '" hx-swap="outerHTML" hx-sync="#track-preset-form:queue all"'
    . ' hx-vals="' . ViewEscape::jsonAttribute(['_section' => $kind] + $vals) . '"';
$autofocus = static fn(string $id): string => $id === $focus ? ' autofocus' : '';
?>
<section class="tpb-section" id="<?= ViewEscape::escape($sectionId) ?>" data-kind="<?= ViewEscape::escape($kind) ?>" aria-labelledby="<?= ViewEscape::escape($sectionId) ?>-title">
    <div class="tpb-section-head">
        <h3 class="tpb-section-title" id="<?= ViewEscape::escape($sectionId) ?>-title"><?= $kindTitle ?></h3>
        <span class="tpb-section-hint">A setting on <?= OptionName::html('Leave as Is') ?> changes nothing.</span>
    </div>
    <div class="modal-form-grid modal-form-grid--described tpb-settings">
        <?php foreach (TrackPresetFormMapper::settingsOf($streamKind) as $setting): ?>
            <?php require __DIR__ . '/_setting-' . str_replace('_', '-', $setting) . '.php'; ?>
        <?php endforeach; ?>
    </div>
    <?php if ($streamKind === StreamKind::Video): ?>
        <?php require __DIR__ . '/_convert.php'; ?>
    <?php endif; ?>
</section>
