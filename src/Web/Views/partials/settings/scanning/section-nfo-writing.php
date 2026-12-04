<?php
declare(strict_types=1);

/**
 * The NFO Files section of the Scanning settings page: Allow Tabularr to Write NFO Files, the switch that
 * {@see \App\Core\Files\NfoWriteGate} reads before every change to the bytes of an NFO file. The name is
 * written out, because the settings search reads it from this file, and a test holds it to
 * {@see NfoWriteGate::NAME}. The switch is a field of the page form, so a change waits for the page's Save
 * button. All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(mixed): bool $isBool Whether a stored value reads as on.
 * @var callable(string, bool): string $toggle Renders a settings switch.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */

use App\Core\Files\NfoWriteGate;

?>
<section class="settings-section" id="nfo-writing">
    <?= $sectionHead('nfo-writing') ?>
    <div class="card">
        <div class="settings-row" data-setting-key="library.allow_nfo_writing">
            <div class="settings-row-key">
                <strong id="setting-title-library-allow-nfo-writing">Allow Tabularr to Write NFO Files</strong>
                <span class="settings-row-desc">When this is off, Tabularr only reads NFO files and never writes, fills, or deletes one, and Write NFO Files does not run, whoever starts it: you, a schedule, a trigger, or another app through the API. A video that is moved or renamed still takes its NFO file along with its contents unchanged, and an NFO file that you upload, send to the trash, or restore yourself is handled as before.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('library.allow_nfo_writing', $isBool($val('library.allow_nfo_writing') ?? $def('library.allow_nfo_writing'))) ?>
            </div>
        </div>
    </div>
</section>
