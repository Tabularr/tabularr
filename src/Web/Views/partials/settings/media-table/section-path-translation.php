<?php
declare(strict_types=1);

use App\Config\Model\ClientFilesystem;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\PathExample;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\ViewEscape;

/**
 * Client Path Translation section of the Media Table settings page.
 *
 * "Show Paths As" is an ordinary key of the page form and posts with it. The mapping
 * editor under it, `#path-translation-block`, carries `data-settings-form-exclude` and
 * saves itself through its own button. The whole section is advanced.
 *
 * All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var array<string, string> $client_mounts
 * @var string $client_filesystem
 */
$client_mounts = is_array($client_mounts ?? null) ? $client_mounts : [];
$client_filesystem = Cast::toString($client_filesystem ?? 'windows');
$clientFilesystem = ClientFilesystem::tryFrom($client_filesystem) ?? ClientFilesystem::Windows;
?>
<section class="settings-section" id="path-translation" data-advanced>
    <?= $sectionHead('path-translation') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Show Paths As</strong>
                <span class="settings-row-desc" data-path-display-explainer>The paths that Tabularr shows and copies are written as this server stores them under <?= OptionName::html('Server Paths') ?>, for example <?= ViewEscape::escape(PathExample::serverPath()) ?>, or as the computer you browse from reaches them under <?= OptionName::html('Client Paths') ?>, for example <?= ViewEscape::escape(PathExample::clientPath($clientFilesystem)) ?>.</span>
            </div>
            <div class="settings-row-value settings-row-value--path-display">
                <?php $pathDisplay = $val('ui.path_display') ?? $def('ui.path_display'); ?>
                <div class="path-display-combo" data-combo="<?= SettingsDropdown::attribute([
                    'name' => 'ui.path_display',
                    'options' => [
                        ['value' => 'server', 'label' => 'Server Paths'],
                        ['value' => 'client', 'label' => 'Client Paths'],
                    ],
                    'value' => $pathDisplay,
                ]) ?>"></div>
            </div>
        </div>

        <div id="path-translation-block" class="settings-row settings-row--block" data-settings-form-exclude>
            <div class="settings-row" data-setting-key="media_table.client_filesystem">
                <div class="settings-row-key">
                    <strong>Client Filesystem</strong>
                    <span class="settings-row-desc">The path style of the computer that you browse Tabularr from.</span>
                </div>
                <div class="settings-row-value">
                    <div id="client-filesystem-combo" data-combo="<?= ViewEscape::jsonAttribute([
                        'name' => 'client_filesystem',
                        'options' => [
                            ['value' => 'windows', 'label' => 'Windows'],
                            ['value' => 'posix', 'label' => 'Linux / macOS'],
                        ],
                        'value' => $client_filesystem,
                    ]) ?>"></div>
                </div>
            </div>
            <div class="path-mapping--row-aligned">
            <div class="path-mapping-columns"><span>Server Path</span><span></span><span>Client Root</span></div>
            <div id="path-translation-rows">
                <?php foreach ($client_mounts as $clientPrefix => $serverPath): ?>
                    <div class="path-mapping-row">
                        <input type="text" dir="auto" class="control" name="server_path[]" value="<?= ViewEscape::escape($serverPath) ?>" aria-label="Server path">
                        <span class="path-mapping-arrow" aria-hidden="true"><?= Icon::PathMapping->html() ?></span>
                        <input type="text" dir="auto" class="control" name="client_prefix[]" value="<?= ViewEscape::escape($clientPrefix) ?>" aria-label="Client root">
                        <button type="button" class="btn btn--ghost path-mapping-remove" aria-label="Remove mapping"><i class="<?= Icon::RemoveItem->classes() ?>"></i></button>
                    </div>
                <?php endforeach; ?>
            </div>
            </div>
            <?php if ($client_mounts === []): ?><p class="settings-row-desc">There are no mappings yet. <?= OptionName::html('Add Mapping') ?> adds a row for one.</p><?php endif; ?>
            <div class="settings-tools">
                <button id="add-path-translation" type="button" class="btn btn--ghost">Add Mapping</button>
                <button id="save-path-translation" type="button" class="btn btn--primary" disabled
                        hx-post="/settings/path-translation/save" hx-include="#path-translation-block"
                        hx-target="#path-translation-status">Save Path Translation</button>
                <span id="path-translation-status" class="settings-save-status"></span>
            </div>
        </div>

    </div>
</section>
