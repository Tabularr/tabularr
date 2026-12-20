<?php
declare(strict_types=1);

use App\Core\AppVersion;
use App\Core\Utils\Cast;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\ViewEscape;

/**
 * Version Tag section of the File Naming settings page: whether the token is stamped,
 * how it is spelled and placed, and a short sample under Placement that shows a change
 * beside the field that made it. All variables and closures below are inherited from
 * the page.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(mixed): bool           $isBool Truthy-string test.
 * @var callable(string, bool, string=): string $toggle Renders a toggle control, with a class on its checkbox.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var array{previewHtml: string, sampleHtml: string, warningHtml: string, hasServarrConnection: bool} $versionTag
 */
?>
<section class="settings-section" id="version-tag">
    <?= $sectionHead('version-tag') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-tasks-version-tag-enabled">Update Filename Version Tag</strong>
                <span class="settings-row-desc">A task run adds a version tag to the name of each file it changes, or raises the number of the tag the name already has. Tasks with their own value keep it.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('tasks.version_tag.enabled', $isBool($val('tasks.version_tag.enabled') ?? $def('tasks.version_tag.enabled')), 'js-version-tag-field') ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Prefix</strong>
                <span class="settings-row-desc">The tag is the prefix, a v, and the version number, so <?= ViewEscape::escape(AppVersion::INITIALS) ?> becomes <?= ViewEscape::escape(AppVersion::INITIALS) ?>v1. A tag written with an earlier prefix stays as it is, and the next change adds a tag with the new prefix beside it.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <input type="text" id="version-tag-prefix" name="tasks.version_tag.prefix"
                       class="control control--mono settings-input-path js-version-tag-field" maxlength="8" pattern="[A-Za-z]{1,8}"
                       aria-describedby="version-tag-prefix-hint"
                       data-default-prefix="<?= ViewEscape::escape(AppVersion::INITIALS) ?>"
                       value="<?= ViewEscape::escape($val('tasks.version_tag.prefix') ?? $def('tasks.version_tag.prefix')) ?>">
                <p class="field-help" id="version-tag-prefix-hint">Letters only, 1 to 8 characters.</p>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Wrap</strong>
                <span class="settings-row-desc">A new tag is set apart from the rest of the file name this way.</span>
            </div>
            <div class="settings-row-value">
                <div id="version-tag-wrap" class="js-version-tag-field" data-combo="<?= SettingsDropdown::attribute([
                    "name" => "tasks.version_tag.wrap",
                    "options" => [
                        ["value" => "automatic", "label" => "Automatic", "description" => 'Follows the Custom Formats token in the Standard Episode Format or the Standard Movie Format below.'],
                        ["value" => "brackets", "label" => "Brackets", "description" => 'Writes [' . AppVersion::INITIALS . 'v1].'],
                        ["value" => "parens", "label" => "Parentheses", "description" => 'Writes (' . AppVersion::INITIALS . 'v1).'],
                        ["value" => "dotted", "label" => "Dotted", "description" => 'Writes ' . AppVersion::INITIALS . 'v1 between two dots.'],
                        ["value" => "space", "label" => "Space", "description" => 'Writes ' . AppVersion::INITIALS . 'v1 on its own.'],
                    ],
                    "value" => Cast::toString($val('tasks.version_tag.wrap') ?? $def('tasks.version_tag.wrap')),
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Placement</strong>
                <span class="settings-row-desc">A new tag is inserted here, and <?= OptionName::html('Automatic') ?> follows the <?= OptionName::html('Standard Episode Format') ?> or the <?= OptionName::html('Standard Movie Format') ?> below. An existing tag bumps its version number in place.</span>
            </div>
            <div class="settings-row-value">
                <div id="version-tag-placement" class="js-version-tag-field" data-combo="<?= SettingsDropdown::attribute([
                    "name" => "tasks.version_tag.placement",
                    "options" => [
                        ["value" => "automatic", "label" => "Automatic"],
                        ["value" => "custom_formats", "label" => "Custom Formats Slot"],
                        ["value" => "before_quality", "label" => "Before Quality"],
                        ["value" => "after_quality", "label" => "After Quality"],
                        ["value" => "before_release_group", "label" => "Before Release Group"],
                        ["value" => "end", "label" => "End of Filename"],
                    ],
                    "value" => Cast::toString($val('tasks.version_tag.placement') ?? $def('tasks.version_tag.placement')),
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row settings-row--block" data-setting-key="version_tag.sample">
            <div class="settings-row-key">
                <strong>Sample</strong>
                <span class="settings-row-desc">This is an episode's file name as these settings and the <?= OptionName::html('Standard Episode Format') ?> write it. The <?= OptionName::html('Naming Formats') ?> section below shows every sample.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <div id="version-tag-sample-body" class="version-tag-sample"
                     hx-post="/settings/task-config/version-tag-preview"
                     hx-vals="<?= ViewEscape::jsonAttribute(['samples' => 'short']) ?>"
                     hx-trigger="change delay:200ms from:.js-version-tag-field, input delay:200ms from:.js-version-tag-field"
                     hx-include="#settings-file-naming-form" hx-target="#version-tag-sample-body"
                     hx-swap="innerHTML"><?= Cast::toString($versionTag['sampleHtml'] ?? '') ?></div>
            </div>
        </div>

    </div>
</section>
