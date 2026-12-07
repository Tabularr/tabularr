<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;

// The preview column's hint while no subtitle is focused. Edit Subtitles opens with it and keeps a
// copy in a template, which app/subtitle-manager puts back when a refreshed list holds no subtitle.
?>
<?= EmptyState::open(small: true, fill: true, extra: 'sm-preview-placeholder') ?>
    <button type="button" class="btn btn--xs btn--icon btn--ghost sm-preview-hide" data-tooltip="Hide the preview" aria-label="Hide the preview"
            data-action="subtitles.toggle-preview"><?= Icon::ColumnHide->html() ?></button>
    <span data-subtitle-preview-message>Click a subtitle to see its cues.</span>
<?= EmptyState::close() ?>
