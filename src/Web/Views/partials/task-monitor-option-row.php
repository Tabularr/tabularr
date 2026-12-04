<?php
declare(strict_types=1);

use App\Tasks\Execution\Models\RunSettingSource;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\TaskMonitorSidePanel;
use App\Web\Presenters\ViewEscape;

/** @var array{label: string, value: string, tags: list<string>, source: \App\Tasks\Execution\Models\RunSettingSource, hint: string} $row */
$markerClass = static fn(RunSettingSource $source): string => match ($source) {
    RunSettingSource::Run => 'is-run',
    RunSettingSource::Preset => 'is-preset',
    default => '',
};
$marker = $markerClass($row['source']);
// A list takes its own line under its name, and so does a value too long to sit beside it.
$layout = match (true) {
    $row['tags'] !== [] => ' tm-side-option--tags',
    TaskMonitorSidePanel::isLongValue($row['value']) => ' tm-side-option--long',
    default => '',
};
?>
<div class="tm-side-option<?= $layout ?><?= $marker !== '' ? ' ' . ViewEscape::escape($marker) : '' ?>"
     data-tooltip="<?= ViewEscape::escape($row['hint']) ?>">
    <span class="tm-side-key"><?= ViewEscape::escape($row['label']) ?></span>
    <?php if ($row['tags'] !== []): ?>
        <span class="tm-side-tags">
            <?php foreach ($row['tags'] as $tag): ?>
                <?= Badge::html($tag, $marker !== '' ? BadgeTone::Accent : BadgeTone::Neutral, mono: true, wrap: true) ?>
            <?php endforeach; ?>
        </span>
    <?php else: ?>
        <span class="tm-side-value"><?= ViewEscape::escape($row['value']) ?></span>
    <?php endif; ?>
</div>
