<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\ExtensionListField;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * Indexing Scope section of the Scanning settings page: which files enter the library.
 * All variables and closures below are inherited from the page.
 *
 * Every `library.exclude.*` default is empty on purpose: the library is what is on disk,
 * and an exclusion the person did not ask for hides files. The suggested list under the
 * last row fills the two exclusion fields and stores nothing, so Save is what applies it.
 * `nfo` and `txt` are already inside `@text` and are named anyway, because those two
 * extensions are what a reader came to remove.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(mixed): bool $isBool Truthy-string test.
 * @var callable(string, bool): string $toggle Renders a toggle control.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="indexing">
    <?= $sectionHead('indexing') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-skip-hidden">Skip Hidden Paths</strong>
                <span class="settings-row-desc">Files whose names start with a dot, which Linux and macOS hide, are left out of a scan, and so are such folders inside a title. Tasks skip those files too. A title whose name starts with a dot is still indexed, and Tabularr's own trash and temp folders are left out whatever this setting says. <i class="<?= Icon::StatusWarning->classes() ?> caveat-icon" aria-hidden="true"></i>Files that Tabularr wrote as hidden files are left out too.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('skip_hidden', $isBool($val('skip_hidden') ?? $def('skip_hidden'))) ?>
            </div>
        </div>

        <div class="settings-row settings-row--align-start">
            <div class="settings-row-key">
                <strong>Only These Extensions</strong>
                <span class="settings-row-desc">Only a file with one of these extensions enters the library, and an indexed file without one leaves the library at the next scan. Blank indexes every file type.</span>
                <details class="settings-row-extra settings-token-ref">
                    <summary>Matching Reference</summary>
                    <div class="settings-token-ref-grid">
                        <span><code>nfo, .txt</code>: extensions, with or without the dot</span>
                        <span><code>@image</code>: every extension in that group, from <?= OptionName::html('Extension Groups') ?> below</span>
                        <span><code>*</code>: any run of characters, including <code>/</code></span>
                        <span><code>?</code>: exactly one character</span>
                        <span><code>[abc]</code> / <code>[a-z]</code> / <code>[^abc]</code>: one character from a set</span>
                        <span><code>*/Extras/*</code>: anything under a folder named Extras</span>
                        <span><code>*.sample.mkv</code>: a pattern must match the whole path, and <code>*</code> crosses folders</span>
                        <span>Matching ignores letter case, and a pattern list holds one pattern per line.</span>
                        <span>An Only list allows what is named, and the exclusions are applied on top.</span>
                    </div>
                </details>
            </div>
            <div class="settings-row-value">
                <?= ExtensionListField::html(
                    id: 'index-only-extensions',
                    class: 'settings-input-path',
                    name: 'library.index.only_extensions',
                    value: $val('library.index.only_extensions') ?? $def('library.index.only_extensions'),
                    label: 'Extensions to index',
                ) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Exclude Extensions</strong>
                <span class="settings-row-desc">A file with one of these extensions stays out of the library, and an indexed file with one leaves the library at the next scan.</span>
            </div>
            <div class="settings-row-value">
                <?= ExtensionListField::html(
                    id: 'exclude-ignore-extensions',
                    class: 'settings-input-path',
                    name: 'library.exclude.ignore_extensions',
                    value: $val('library.exclude.ignore_extensions') ?? $def('library.exclude.ignore_extensions'),
                    label: 'Extensions kept out of the library',
                    suggested: 'nfo, txt, db, @text, @image',
                ) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Exclude Path Patterns</strong>
                <span class="settings-row-desc">A file whose path matches one of these patterns stays out of the library, and an indexed file that matches leaves the library at the next scan. Write one pattern per line.</span>
                <div class="settings-row-extra settings-suggestion">
                    <p class="settings-suggestion-text">
                        The <?= OptionName::html('Use the Suggested List') ?> button fills the two exclusion fields with a list for the
                        files that a download leaves beside the media, and nothing is left out until you save.
                        <code>nfo, txt, db, @text, @image</code> leaves out the small files that media scrapers
                        write, thumbnail databases, and artwork.
                        <code>*/Sample/*</code> and <code>*/Samples/*</code> leave out the
                        contents of a sample folder.
                    </p>
                    <button type="button" class="btn btn--sm settings-suggestion-btn" data-apply-suggestions>
                        <i class="<?= Icon::AutomaticRule->classes() ?>" aria-hidden="true"></i> Use the
                        Suggested List
                    </button>
                </div>
            </div>
            <div class="settings-row-value">
                <textarea id="exclude-ignore-patterns" name="library.exclude.ignore_patterns"
                          class="control control--mono settings-input-path" rows="3"
                          data-suggested-value="*/Sample/*&#10;*/Samples/*"><?= ViewEscape::escape($val('library.exclude.ignore_patterns') ?? $def('library.exclude.ignore_patterns')) ?></textarea>
            </div>
        </div>

    </div>
</section>
