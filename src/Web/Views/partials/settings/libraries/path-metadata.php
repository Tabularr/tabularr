<?php

declare(strict_types=1);

use App\Web\Presenters\LibraryPathMetadataPanel;
use App\Web\Presenters\MetadataChoicesDialog;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The Metadata fields of the path dialog, drawn for the media type it shows. app/settings-libraries
 * copies a chosen value into the form's own field of the key, which the save posts, and What Changes is
 * asked again from the form. For several selected paths, NFO Files carries `data-differs` while the
 * paths do not agree, and the script shows the box as neither checked nor cleared. The last line says
 * once where the defaults come from, which the line under each field leaves out.
 *
 * @var LibraryPathMetadataPanel $panel
 */

/** @var LibraryPathMetadataPanel $panel */
?>
<div class="modal-form-grid modal-form-grid--described" id="path-metadata-form">
    <?php foreach ($panel->fields as $field):
        $choiceAttribute = 'data-path-metadata';
        $choiceValue = $panel->keys[$field['part']] ?? '';
        $choiceName = 'choice_' . $field['part'];
        require __DIR__ . '/../../metadata-choice-field.php';
    ?>
    <?php endforeach; ?>
    <?php if ($panel->readsNfo !== null): ?>
        <div class="field modal-form-row modal-form-row--field-check" id="path-read-nfo-row">
            <div class="modal-form-key">
                <span class="modal-form-label">NFO Files</span>
                <p class="modal-form-desc">A scan reads the NFO files beside videos and in title and artist folders under <?= $panel->several ? 'the selected paths' : 'this path' ?>, and what they say fills titles in the order of <?= OptionName::html('Metadata Priority') ?>. The files are never changed.</p>
            </div>
            <div class="modal-form-control">
                <label class="field-check"><input type="checkbox" id="path-read-nfo" data-path-metadata="read_nfo" value="1"<?= $panel->readsNfo ? ' checked' : '' ?><?= $panel->nfoDiffers !== null ? ' data-differs' : '' ?>> Read NFO Files</label>
                <?php if ($panel->nfoDiffers !== null): ?>
                    <p class="field-help" id="path-read-nfo-differs"><?= ViewEscape::escape($panel->nfoDiffers) ?></p>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>
<div id="path-metadata-changes" aria-live="polite" data-live-morph
     hx-post="/settings/libraries/path/metadata/changes"
     hx-target="this"
     hx-swap="innerHTML"
     hx-include="#path-form"
     hx-trigger="path-metadata-changed delay:150ms"
     hx-sync="this:replace">
    <?php
    $changes = $panel->changes;
    $outOfBand = false;
    require __DIR__ . '/path-metadata-changes.php';
    ?>
</div>
<p class="field-help"><?= MetadataChoicesDialog::defaultsNoteHtml() ?></p>
