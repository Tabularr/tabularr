<?php
declare(strict_types=1);

use App\Web\Presenters\ViewEscape;

/**
 * Subtitle Cleaning section of the Subtitles settings page: Strings to Keep and Strings to Remove,
 * one string per line, which every clean of a subtitle joins to its run's own lists. Each list is a
 * block row whose field spans the card under its text, as File Naming's formats do, so a string of
 * a cue's length fits on one line. The page's line says what the page holds, so the section has
 * none of its own. All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="subtitle-cleaning">
    <?= $sectionHead('subtitle-cleaning') ?>
    <div class="card">

        <div class="settings-row settings-row--block">
            <div class="settings-row-key">
                <strong>Strings to Keep</strong>
                <span class="settings-row-desc">A cue that holds one of these strings is never removed, even when it matches an ad pattern. Every task that cleans subtitles reads this list together with the Strings to Keep of its run. A string matches anywhere in a cue, and capital and small letters are the same. Write one string per line.</span>
            </div>
            <div class="settings-row-value">
                <textarea id="subtitles-strings-to-keep" name="subtitles.strings_to_keep" aria-label="Strings to Keep" class="control" rows="5" spellcheck="false"><?= ViewEscape::escape($val('subtitles.strings_to_keep') ?? $def('subtitles.strings_to_keep')) ?></textarea>
            </div>
        </div>

        <div class="settings-row settings-row--block">
            <div class="settings-row-key">
                <strong>Strings to Remove</strong>
                <span class="settings-row-desc">A whole cue that holds one of these strings is removed, unless it also holds a string to keep. Every task that cleans subtitles reads this list together with the Strings to Remove of its run. A string matches anywhere in a cue, and capital and small letters are the same. Write one string per line.</span>
            </div>
            <div class="settings-row-value">
                <textarea id="subtitles-strings-to-remove" name="subtitles.strings_to_remove" aria-label="Strings to Remove" class="control" rows="5" spellcheck="false"><?= ViewEscape::escape($val('subtitles.strings_to_remove') ?? $def('subtitles.strings_to_remove')) ?></textarea>
            </div>
        </div>

    </div>
</section>
