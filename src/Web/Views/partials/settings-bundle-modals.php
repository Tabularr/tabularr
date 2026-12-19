<?php
declare(strict_types=1);

use App\Backup\SettingsBundle\SettingsBundleCipher;
use App\Backup\SettingsBundle\SettingsBundleService;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Badge;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The Export Settings and Import Settings dialogs on Settings → Backups
 * (#settings-bundle-export-modal, #settings-bundle-import-modal). The export shows the file
 * it writes, and Left Out of This File follows the checked encrypted parts.
 *
 * Variables:
 * @param string $csrfToken Raw CSRF token, inherited from the including page. This file
 *     escapes it, so a caller never has to know which of the two it holds.
 * @param bool $currentPasswordNeeded Whether an encrypted export or import asks for the
 *     current password, inherited from the including page.
 * @var string $groupCardHtml One part's choice card, which the closure below builds with
 *     every value passed through `ViewEscape::escape()`.
 * @var string $leftOutIconHtml A left-out item's icon, as `Icon` draws it.
 */

$csrfEsc = ViewEscape::escape(Cast::toString($csrfToken ?? ''));
$currentPasswordNeeded = (bool) ($currentPasswordNeeded ?? false);

/**
 * Group to [description, checked on export]. The keys are {@see SettingsBundleService::GROUPS},
 * and the labels come from {@see SettingsBundleService::GROUP_LABELS}.
 *
 * @var array<string, array{0: string, 1: bool}> $groups
 */
$groups = [
    SettingsBundleService::GROUP_SETTINGS     => [
        "The preferences on the settings pages, except the few that Libraries & Connections and This Machine's Settings carry.",
        true,
    ],
    SettingsBundleService::GROUP_PATHS        => [
        'The folders under Favorites, with their names, icons, and groups, and the folders under Recent. An import replaces both lists.',
        true,
    ],
    SettingsBundleService::GROUP_TASK_PRESETS => [
        'Saved option sets for tasks, which task runs and schedules use. A task preset from the file replaces the preset here that it was exported from, or else the preset of the same task that has the same name, and Import Complete names each one whose options or description the file changed.',
        true,
    ],
    SettingsBundleService::GROUP_SCHEDULES    => [
        'Recurring task runs with their cadence and target paths. A built-in schedule carries only its cadence.',
        true,
    ],
    SettingsBundleService::GROUP_TRIGGERS     => [
        'Triggers other apps call, with their task and presets.',
        true,
    ],
    SettingsBundleService::GROUP_NOTIFICATIONS => [
        'Notification targets with their events and conditions. A Script target arrives switched off, so you switch it on where its script runs.',
        true,
    ],
    SettingsBundleService::GROUP_UI_PRESETS   => [
        'Column, filter, style, rename, and track title presets. A preset from the file replaces the preset here that has the same name, and Import Complete names each one whose settings the file changed. Tag workspaces stay behind.',
        true,
    ],
    SettingsBundleService::GROUP_TAGS         => [
        'Tags with their groups, rules, policies, app links, sync settings, and skipped app tags. An app link needs its connection, which Libraries & Connections carries.',
        false,
    ],
    SettingsBundleService::GROUP_CONFIG       => [
        'Libraries, connections with their path mappings, Client Path Translation, and a few Tabularr preferences. An import replaces the paths of a library both installations have, and the client path mappings.',
        false,
    ],
];

/** @var array<string, string> $sealedGroups The encrypted parts, neither checked on opening. */
$sealedGroups = [
    SettingsBundleService::GROUP_SECRETS => "Connection API keys, notification addresses and secrets, the sign-in account, API tokens, and each trigger's token. The account replaces the receiving installation's and keeps its password.",
    SettingsBundleService::GROUP_MACHINE => 'Folders, tool paths, server settings, and sign-in and network rules. A folder or tool the receiving installation lacks keeps its own value.',
];

/** @var array<string, Icon> $leftOutIcons Each {@see SettingsBundleService::LEFT_OUT} item's icon, by its id. */
$leftOutIcons = [
    'account'     => Icon::LeftOutAccount,
    'api-keys'    => Icon::LeftOutApiKeys,
    'addresses'   => Icon::LeftOutAddresses,
    'folders'     => Icon::LeftOutFolders,
    'server'      => Icon::LeftOutServer,
    'rules'       => Icon::LeftOutRules,
    'hub'         => Icon::LeftOutHub,
    'hand-edited' => Icon::LeftOutHandEdited,
    'run-state'   => Icon::LeftOutRunState,
    'library'     => Icon::LeftOutLibrary,
];

$passwordMin = SettingsBundleCipher::PASSWORD_MIN_LENGTH;

$groupCardHtml = static function (string $name, string $group, string $description, bool $checked, bool $count = false, bool $sealed = false): string {
    $html = '<label class="choice-card choice-card--with-desc"' . ($sealed ? ' data-bundle-sealed-part' : '') . '>'
        . '<input type="checkbox" name="' . ViewEscape::escape($name) . '" value="' . ViewEscape::escape($group) . '"' . ($checked ? ' checked' : '') . '>'
        . '<span class="choice-card__body">'
        . '<span class="choice-card__title">' . ViewEscape::escape(SettingsBundleService::groupLabel($group)) . '</span>';
    if ($count) {
        // settings-bundle.js writes what the loaded file holds for the group, such as "4 task presets".
        $html .= Badge::html('', attributes: ['data-bundle-group-count' => true], extra: 'bundle-group-count', tag: 'small');
    }

    return $html . '<span class="choice-card__desc">' . ViewEscape::escape($description) . '</span></span></label>';
};
?>
<?php /* Export */ ?>
<div id="settings-bundle-export-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true"
         aria-labelledby="settings-bundle-export-title">
        <div class="modal-header">
            <div class="modal-header__main">
                <?= ModalChrome::title('Export Settings', id: 'settings-bundle-export-title') ?>
            </div>
            <?= ModalChrome::help(HelpDialog::ExportBundle, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-bundle-close' => true]) ?>
        </div>
        <div class="modal-body modal-body--scrollable bundle-dialog-body">
            <p class="modal-description">Writes the parts you choose to one file, which another installation imports.</p>
            <div class="field">
                <label id="settings-bundle-export-scope-label">Shareable Parts</label>
                <div class="bundle-group-picker" role="group" aria-labelledby="settings-bundle-export-scope-label">
                    <?php foreach ($groups as $group => [$description, $checked]): ?>
                        <?= $groupCardHtml('groups[]', $group, $description, $checked) ?>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="field" id="settings-bundle-export-sealed">
                <label id="settings-bundle-export-sealed-label">Encrypted Parts</label>
                <span class="field-help">For moving to a new installation. Choosing either part encrypts the file with a password.</span>
                <div class="bundle-group-picker" role="group" aria-labelledby="settings-bundle-export-sealed-label">
                    <?php foreach ($sealedGroups as $group => $description): ?>
                        <?= $groupCardHtml('sealed[]', $group, $description, false) ?>
                    <?php endforeach; ?>
                </div>
                <?= Callout::html(
                    'Anyone with this file and its password can read everything in it. With Secrets, they can use every connected app and API token, and try to guess the account password. Keep the file private and delete it after the move.',
                    CalloutTone::Warning,
                    Icon::StatusWarning,
                    small: true,
                    attributes: ['data-bundle-sealed-only' => true, 'hidden' => true],
                ) ?>
            </div>

            <div class="field" data-bundle-password hidden>
                <div class="bundle-password-pair">
                    <div class="field">
                        <label for="settings-bundle-export-password">File Password</label>
                        <input type="password" id="settings-bundle-export-password" class="control"
                               autocomplete="new-password" minlength="<?= (int) $passwordMin ?>">
                    </div>
                    <div class="field">
                        <label for="settings-bundle-export-password-confirm">Confirm Password</label>
                        <input type="password" id="settings-bundle-export-password-confirm" class="control"
                               autocomplete="new-password" minlength="<?= (int) $passwordMin ?>">
                    </div>
                </div>
                <span class="field-help">At least <?= (int) $passwordMin ?> characters. The import asks for this password, and a file whose password is lost cannot be opened.</span>
                <?php if ($currentPasswordNeeded): ?>
                    <div class="field">
                        <label for="settings-bundle-export-current-password">Current Password</label>
                        <span class="field-help">The password you sign in with. An encrypted file can carry the sign-in account, so it needs this password too.</span>
                        <input type="password" id="settings-bundle-export-current-password" class="control"
                               autocomplete="current-password">
                    </div>
                <?php endif; ?>
            </div>

            <div class="field" data-bundle-preview>
                <label for="settings-bundle-export-json">File Contents</label>
                <textarea id="settings-bundle-export-json" rows="10" readonly spellcheck="false"
                          class="control control--mono"></textarea>
            </div>

            <div class="field">
                <label id="settings-bundle-export-left-out-label">Left Out of This File</label>
                <div class="bundle-left-out" aria-labelledby="settings-bundle-export-left-out-label">
                    <?php foreach (SettingsBundleService::LEFT_OUT as $leftOut): ?>
                        <div class="bundle-left-out__group"
                            <?= $leftOut['carried_by'] === null ? '' : 'data-carried-by="' . ViewEscape::escape($leftOut['carried_by']) . '"' ?>>
                            <p class="bundle-left-out__head"><?= ViewEscape::escape($leftOut['heading']) ?></p>
                            <ul class="bundle-left-out__items">
                                <?php foreach ($leftOut['items'] as $item): ?>
                                    <?php
                                    $leftOutIconHtml = ($leftOutIcons[$item['id']] ?? Icon::StatusInfo)->html();
                                    ?>
                                    <li class="bundle-left-out__item">
                                        <span class="icon-tile icon-tile--xs" aria-hidden="true"><?= $leftOutIconHtml ?></span>
                                        <span class="bundle-left-out__text">
                                            <span class="bundle-left-out__name"><?= ViewEscape::escape($item['label']) ?></span>
                                            <span class="bundle-left-out__detail"><?= OptionName::marked($item['detail']) ?></span>
                                        </span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <div class="modal-footer">
            <?= InlineStatus::html('', attributes: ['data-bundle-message' => true, 'role' => 'status', 'aria-live' => 'polite']) ?>
            <button class="btn btn--ghost" type="button" data-bundle-close>Cancel</button>
            <button class="btn btn--ghost" type="button" id="settings-bundle-export-copy">
                <?= Icon::CopyAction->html() ?>
                Copy to Clipboard
            </button>
            <button class="btn btn--primary" type="button" id="settings-bundle-export-download">
                <?= Icon::Download->html() ?>
                <span data-bundle-download-label>Download File</span>
            </button>
        </div>
    </div>
</div>

<?php /* Import */ ?>
<div id="settings-bundle-import-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true"
         aria-labelledby="settings-bundle-import-title">
        <div class="modal-header">
            <div class="modal-header__main">
                <?= ModalChrome::title('Import Settings', id: 'settings-bundle-import-title') ?>
            </div>
            <?= ModalChrome::help(HelpDialog::ImportBundle, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-bundle-close' => true]) ?>
        </div>
        <div class="modal-body modal-body--scrollable">
            <p class="modal-description">Adds and updates the parts you choose from a settings file. A part the file does not carry, or that you leave unchecked, stays as it is.</p>
            <form id="settings-bundle-import-form" class="bundle-dialog-body"
                  hx-post="/partials/settings/import"
                  hx-target="#settings-import-status"
                  hx-swap="outerHTML" method="post">
                <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">
                <div class="field">
                    <label for="settings-bundle-import-json">Settings File</label>
                    <div class="control-file-row">
                        <button class="btn btn--sm" type="button" id="settings-bundle-import-choose-file">
                            <?= Icon::BrowseFolder->html() ?>
                            Load from File…
                        </button>
                        <span class="field-help" id="settings-bundle-import-file-name"></span>
                    </div>
                    <input type="file" id="settings-bundle-import-file" accept="application/json,.json" hidden>
                    <textarea id="settings-bundle-import-json" name="bundle_json" rows="6" required
                              spellcheck="false" class="control control--mono"></textarea>
                    <span class="field-help" id="settings-bundle-import-inventory"></span>
                </div>

                <?php /* settings-bundle.js shows this when the file is an encrypted one. */ ?>
                <div class="field" id="settings-bundle-import-password-field" hidden>
                    <label for="settings-bundle-import-password">File Password</label>
                    <span class="field-help">The password the file was exported with. <?= OptionName::html('Open File') ?> shows what the file carries, and a wrong password imports nothing.</span>
                    <input type="password" id="settings-bundle-import-password" name="bundle_password"
                           class="control" autocomplete="off">
                    <?php if ($currentPasswordNeeded): ?>
                        <div class="field">
                            <label for="settings-bundle-import-current-password">Current Password</label>
                            <span class="field-help">The password you sign in to this installation with. Secrets and This Machine's Settings can replace the account and the sign-in rules, so importing them needs it.</span>
                            <input type="password" id="settings-bundle-import-current-password" name="current_password"
                                   class="control" autocomplete="current-password">
                        </div>
                    <?php endif; ?>
                </div>

                <?php
                /*
                 * The import scope, shown once a plain file is parsed or an encrypted one is
                 * opened, and narrowed by settings-bundle.js to the groups the file carries. A
                 * disabled checkbox does not post, so the server receives only groups the file
                 * has. With JavaScript off this stays hidden and every box posts, which the
                 * importer reads as everything. The encrypted parts show only for an encrypted file.
                 */
                ?>
                <div class="field" id="settings-bundle-import-scope" hidden>
                    <label id="settings-bundle-import-scope-label">What to Import</label>
                    <div class="bundle-group-picker" role="group"
                         aria-labelledby="settings-bundle-import-scope-label">
                        <?php foreach ($groups as $group => [$description, $_exportDefault]): ?>
                            <?= $groupCardHtml('groups[]', $group, $description, true, count: true) ?>
                        <?php endforeach; ?>
                        <?php foreach ($sealedGroups as $group => $description): ?>
                            <?= $groupCardHtml('groups[]', $group, $description, true, count: true, sealed: true) ?>
                        <?php endforeach; ?>
                    </div>
                    <?php /* settings-bundle.js writes what the checked encrypted parts replace. */ ?>
                    <?= Callout::html('', CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['id' => 'settings-bundle-import-sealed-note', 'hidden' => true]) ?>
                    <?php /* settings-bundle.js writes what to enter after importing, from the checked parts. */ ?>
                    <?= Callout::html('', CalloutTone::Guide, Icon::Guide, small: true, attributes: ['id' => 'settings-bundle-import-after', 'hidden' => true]) ?>
                </div>
            </form>
        </div>
        <div class="modal-footer">
            <?= InlineStatus::html('', attributes: ['data-bundle-message' => true, 'role' => 'status', 'aria-live' => 'polite']) ?>
            <button class="btn btn--ghost" type="button" data-bundle-close>Cancel</button>
            <button class="btn btn--primary" type="submit" form="settings-bundle-import-form"
                    id="settings-bundle-import-submit">
                <?= Icon::Import->html() ?>
                <?php /* settings-bundle.js reads Open File while an encrypted file waits for its password. */ ?>
                <span data-bundle-import-label>Import</span>
            </button>
        </div>
    </div>
</div>
