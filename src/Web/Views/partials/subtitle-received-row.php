<?php

declare(strict_types=1);

use App\Core\Files\FileExtension;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/** @var array{id?: string, name?: string, video_id?: int|null, name_language?: string|null, text_language?: string|null, cue_count?: int, forced?: bool, hearing_impaired?: bool, commentary?: bool, default?: bool, match_reason?: string, text_language_reliable?: bool, text_language_name?: string|null} $analysis */
$id = ViewEscape::escape((string) ($analysis['id'] ?? ''));
$name = ViewEscape::escape((string) ($analysis['name'] ?? ''));
// The saved name carries the text's language only when the detector is sure of it.
$nameLanguage = (string) ($analysis['name_language'] ?? '');
$textLanguage = ($analysis['text_language_reliable'] ?? false) === true ? (string) ($analysis['text_language'] ?? '') : '';
$language = ViewEscape::escape($nameLanguage !== '' ? $nameLanguage : ($textLanguage !== '' ? $textLanguage : '??'));
$format = strtoupper(FileExtension::of((string) ($analysis['name'] ?? '')));
$cueCount = ViewEscape::escape(CountFormatter::format((int) ($analysis['cue_count'] ?? 0)));
$flags = [];
foreach (['forced' => 'Forced', 'hearing_impaired' => 'SDH', 'commentary' => 'Commentary', 'default' => 'Default'] as $key => $label) {
    if (($analysis[$key] ?? false) === true) {
        $flags[] = $label;
    }
}
$matchReason = (string) ($analysis['match_reason'] ?? '');
$reason = OptionName::marked($matchReason);
$textLanguageName = $textLanguage !== '' ? (string) (($analysis['text_language_name'] ?? '') ?: $textLanguage) : '';
$readsAs = $textLanguageName !== '' ? ViewEscape::escape($textLanguageName . ' by its text.') : '';
?>
<?php if (($analysis['video_id'] ?? null) === null): ?>
<div class="sm-unmatched-row sm-received-unmatched-row" data-received-id="<?= $id ?>" draggable="true">
    <span class="sm-received-grip" aria-hidden="true">&#x2630;</span>
    <span class="sm-received-unmatched-name"><span><?= $name ?></span><small><?= $reason ?> <?= $readsAs ?></small></span>
    <?php // app/subtitle-tree builds the list of the dialog's videos into this host as a combobox.?>
    <div class="sm-received-picker" data-received-picker data-label="Pick a video for <?= $name ?>"></div>
</div>
<?php else: ?>
<div class="sm-row sm-row-received" role="treeitem" aria-level="2" aria-disabled="true" tabindex="-1"
     data-received-id="<?= $id ?>" data-tooltip="Received: <?= $name ?>&#10;<?= ViewEscape::escape($matchReason) ?>&#10;Not saved yet.">
    <span></span><span></span>
    <span class="sm-nm"><?= Icon::SubtitleReceived->html('sm-origin sm-origin--received') ?><span class="sm-tn">file</span><span class="sm-t"><?= $name ?></span></span>
    <span class="sm-lg" data-col="language"><span class="sm-lc sm-lc--plain"><?= $language ?></span></span>
    <span class="sm-ty" data-col="flags"><?= ViewEscape::escape(implode(', ', $flags)) ?></span>
    <span class="sm-fm" data-col="format"><?= ViewEscape::escape($format) ?> <span class="sm-muted">(Received)</span></span>
    <span class="sm-cu" data-col="cues"><?= $cueCount ?></span>
    <span class="sm-stt" data-col="status">Received</span>
</div>
<?php endif; ?>
