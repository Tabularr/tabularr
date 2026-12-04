<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * The menu of the builder: Video, Audio, Subtitles and Custom Rules. Below Compact it is a strip.
 *
 * Each item is a radio, so the arrow keys move between them, and CSS shows the section of
 * the checked one, which the body's `data-checked` names. `$openSection` is checked when the
 * builder opens. A badge counts the settings that are not on Leave as Is.
 *
 * @var array{audio: int, text: int, video: int, custom: int} $counts
 * @var string $openSection
 * @var string $navIconHtml The item's icon, drawn by Icon::html().
 */

$navItems = [
    'video' => ['Video', Icon::TrackVideo, 'tpb-nav-icon tpb-nav-icon--track'],
    'audio' => ['Audio', Icon::TrackAudio, 'tpb-nav-icon tpb-nav-icon--track'],
    'text' => ['Subtitles', Icon::TrackText, 'tpb-nav-icon tpb-nav-icon--track'],
    'custom' => ['Custom Rules', Icon::CustomRule, 'tpb-nav-icon'],
];
?>
<nav class="tpb-nav" data-tpb-view="default" aria-label="Track types">
    <div class="tpb-nav-list" role="radiogroup" aria-label="Track types">
        <?php foreach ($navItems as $countKey => [$navLabel, $navIcon, $navIconClasses]): ?>
            <?php if ($countKey === 'custom'): ?>
                <div class="section-nav-sep" role="presentation"></div>
            <?php endif; ?>
            <?php $navIconHtml = $navIcon->html($navIconClasses); ?>
            <input type="radio" class="section-nav-item__input tpb-nav-radio" id="tpb-nav-<?= ViewEscape::escape($countKey) ?>" name="tpb_section" value="<?= ViewEscape::escape($countKey) ?>"<?= $countKey === $openSection ? ' checked' : '' ?>>
            <label class="section-nav-item section-nav-item--strip-compact tpb-nav-item" for="tpb-nav-<?= ViewEscape::escape($countKey) ?>">
                <?= $navIconHtml ?>
                <span class="tpb-nav-label"><?= ViewEscape::escape($navLabel) ?></span>
                <?php $countValue = $counts[$countKey]; $countOob = false; require __DIR__ . '/_count.php'; ?>
            </label>
        <?php endforeach; ?>
    </div>
</nav>
