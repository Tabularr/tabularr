<?php
declare(strict_types=1);

use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\KeyCaps;

/**
 * The popover Change opens on Settings → Keyboard, which records the next key pressed.
 *
 * `app/settings-keyboard` fills it in. A pressed key is checked with the server, which names a
 * key the command cannot take, a key the browser uses, and a command the key moves from, on the
 * three status lines. Save stays off while the key is refused. Escape cancels, as everywhere.
 */
?>
<div id="keyboard-capture" class="popover popover--sm keyboard-capture" role="dialog"
     aria-labelledby="keyboard-capture-title" hidden>
    <p id="keyboard-capture-title" class="keyboard-capture-title">Press the new key for <strong data-keyboard-capture-label></strong></p>
    <div class="keyboard-capture-field" tabindex="0" data-keyboard-capture-field
         aria-label="Press a key" aria-describedby="keyboard-capture-title">
        <span class="keyboard-keys" data-keyboard-capture-keys aria-live="polite"><?= KeyCaps::html([], 'Waiting for a Key') ?></span>
    </div>
    <?= InlineStatus::html('', small: true, attributes: ['data-keyboard-capture-refusal' => true, 'role' => 'alert']) ?>
    <?= InlineStatus::html('', small: true, attributes: ['data-keyboard-capture-warning' => true]) ?>
    <?= InlineStatus::html('', small: true, attributes: ['data-keyboard-capture-moves' => true]) ?>
    <div class="keyboard-capture-actions">
        <button type="button" class="btn btn--sm btn--ghost" data-keyboard-capture-unbind>Remove Key</button>
        <span class="keyboard-capture-spacer"></span>
        <button type="button" class="btn btn--sm btn--ghost" data-keyboard-capture-cancel>Cancel</button>
        <button type="button" class="btn btn--sm btn--primary" data-keyboard-capture-save disabled>Save</button>
    </div>
</div>
