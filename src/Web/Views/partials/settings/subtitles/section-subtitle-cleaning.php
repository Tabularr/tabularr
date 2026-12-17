<?php
declare(strict_types=1);

use App\Web\Presenters\ViewEscape;

/**
 * Subtitle Cleaning section of the Subtitles settings page: Strings to Keep and Strings to Remove,
 * one string per line, which every clean of a subtitle joins to its run's own lists. All variables
 * and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="subtitle-cleaning">
    <?= $sectionHead('subtitle-cleaning') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <label for="subtitles-strings-to-keep"><strong>Strings to Keep</strong></label>
                <span class="settings-row-desc">A cue that holds one of these strings is never removed, even when it matches an ad pattern. Every task that cleans subtitles reads this list together with the Strings to Keep of its run. A string matches anywhere in a cue, and capital and small letters are the same. Write one string per line.</span>
            </div>
            <div class="settings-row-value">
                <textarea id="subtitles-strings-to-keep" name="subtitles.strings_to_keep" class="control" rows="5" spellcheck="false"><?= ViewEscape::escape($val('subtitles.strings_to_keep') ?? $def('subtitles.strings_to_keep')) ?></textarea>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <label for="subtitles-strings-to-remove"><strong>Strings to Remove</strong></label>
                <span class="settings-row-desc">A whole cue that holds one of these strings is removed, unless it also holds a string to keep. Every task that cleans subtitles reads this list together with the Strings to Remove of its run. A string matches anywhere in a cue, and capital and small letters are the same. Write one string per line.</span>
            </div>
            <div class="settings-row-value">
                <textarea id="subtitles-strings-to-remove" name="subtitles.strings_to_remove" class="control" rows="5" spellcheck="false"><?= ViewEscape::escape($val('subtitles.strings_to_remove') ?? $def('subtitles.strings_to_remove')) ?></textarea>
            </div>
        </div>

    </div>
</section>
