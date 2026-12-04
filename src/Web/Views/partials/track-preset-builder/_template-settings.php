<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * The settings of the previewed template in words, per track type. The form endpoint swaps it
 * out of band when another template or language is chosen.
 *
 * @var list<array{kind: string, label: string, rows: list<array{label: string, lines: list<string>}>}> $sections
 * @var bool $templatesOob
 * @var array<string, string> $sectionIconHtml The icon of each section, drawn by Icon::html().
 */

$sections = $sections ?? [];
$sectionIconHtml = [
    'video' => Icon::TrackVideo->html('tpb-result-kind'),
    'audio' => Icon::TrackAudio->html('tpb-result-kind'),
    'text' => Icon::TrackText->html('tpb-result-kind'),
    'custom' => Icon::CustomRule->html('tpb-result-kind'),
];
?>
<div id="tracks-builder-templates-rows" class="tpb-template-settings"<?= ($templatesOob ?? false) ? ' hx-swap-oob="true"' : '' ?>>
    <?php foreach ($sections as $section): ?>
        <section class="tpb-template-section" aria-label="<?= ViewEscape::escape($section['label']) ?>">
            <h4 class="tpb-template-section-title"><?= $sectionIconHtml[$section['kind']] ?? '' ?><?= ViewEscape::escape($section['label']) ?></h4>
            <dl class="tpb-template-list">
                <?php foreach ($section['rows'] as $row): ?>
                    <dt><?= ViewEscape::escape($row['label']) ?></dt>
                    <dd><?php foreach ($row['lines'] as $line): ?><span><?= ViewEscape::escape($line) ?></span><?php endforeach; ?></dd>
                <?php endforeach; ?>
            </dl>
        </section>
    <?php endforeach; ?>
</div>
