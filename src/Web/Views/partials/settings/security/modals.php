<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The New Token modal of the Security settings page. It sits after the page form, and
 * `app/settings-api-tokens` opens, fills and submits it. All variables below are inherited
 * from the page.
 *
 * @var list<array{id: string, label: string, icon: string, description: string, scopes: list<array{id: string, label: string, description: string}>}> $scopeGroups
 * @var array<string, mixed> $expiryComboConfig
 */
?>
<?php /* New token modal */ ?>
<div id="api-token-create-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true"
         aria-labelledby="api-token-create-title">
        <div class="modal-header">
            <?= ModalChrome::title('New API Token', 'fa-solid fa-key', 'api-token-create-title') ?>
            <?= ModalChrome::help(HelpDialog::ApiToken, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['id' => 'api-token-create-close']) ?>
        </div>

        <div class="modal-body modal-body--scrollable">
            <?php
            // A described form, each label and description beside its control as on a
            // Settings page. The dialog is wide enough for two permission tiles a row, each
            // description on one line. Not `.field-group`, whose filled panel reads as a
            // stray second frame inside a modal body and tints the row that holds focus.
            ?>
            <form id="api-token-create-form" class="modal-form-grid modal-form-grid--described" autocomplete="off">
                <div class="field modal-form-row">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="api-token-label">Name</label>
                        <p class="modal-form-desc">The token is listed under this name, for example "Sonarr".</p>
                    </div>
                    <div class="modal-form-control">
                        <input type="text" class="control" id="api-token-label" name="label" maxlength="120"
                               required>
                    </div>
                </div>
                <?php
                // A date rather than a duration is stored, so this is asked once and
                // never again: the token carries the moment it stops working, and the
                // card shows it. Never is the default, because it is what every token
                // minted before this field existed does and because an integration that
                // stops working on a date nobody wrote down is worse than one that does
                // not stop.
                ?>
                <div class="field modal-form-row">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="api-token-expires-input">Expires</label>
                        <p class="modal-form-desc">The token stops working after this. It cannot be extended, so create a new token before then.</p>
                    </div>
                    <div class="modal-form-control">
                        <div id="api-token-expires"
                             data-combo="<?= ViewEscape::jsonAttribute($expiryComboConfig) ?>"></div>
                    </div>
                </div>
                <div class="field modal-form-row scope-row">
                    <div class="modal-form-key">
                        <span class="modal-form-label">Permissions</span>
                        <p class="modal-form-desc">The token may do only what is checked here. All are granted by default.</p>
                    </div>
                    <div class="modal-form-control">
                        <div class="scope-groups">
                            <?php
                            // Each group names its checkboxes for a screen reader, which
                            // otherwise hears three of them as "Read" with nothing to tell
                            // the system, library and task scopes apart.
                            ?>
                            <?php foreach ($scopeGroups as $group): ?>
                                <?php $groupId = 'api-token-scope-group-' . ViewEscape::escape($group['id']); ?>
                                <div class="scope-group" role="group" aria-labelledby="<?= $groupId ?>"
                                     aria-describedby="<?= $groupId ?>-desc">
                                    <div class="scope-group-head">
                                        <i class="fa-solid <?= ViewEscape::escape($group['icon']) ?>" aria-hidden="true"></i>
                                        <strong id="<?= $groupId ?>"><?= ViewEscape::escape($group['label']) ?></strong>
                                        <span class="scope-group-desc" id="<?= $groupId ?>-desc"><?= OptionName::marked($group['description']) ?></span>
                                    </div>
                                    <div class="scope-group-items">
                                        <?php foreach ($group['scopes'] as $scope): ?>
                                            <label class="choice-card choice-card--with-desc">
                                                <input type="checkbox" name="scopes"
                                                       value="<?= ViewEscape::escape($scope['id']) ?>" checked>
                                                <span class="choice-card__body">
                                                    <span class="choice-card__title"><?= ViewEscape::escape($scope['label']) ?></span>
                                                    <span class="choice-card__desc"><?= OptionName::marked($scope['description']) ?></span>
                                                </span>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <?php
                // Per-caller path dialect. The install-wide table in Settings → Media Table
                // states one client-to-server topology for everyone. This states what one
                // caller means by a path, and runs before it. A containerized app that
                // mounts the library somewhere of its own is the case it exists for, and
                // the global table cannot express it, because it carries one client
                // filesystem. Empty is the norm, since most callers see the same paths
                // the server does.
                ?>
                <div class="field modal-form-row">
                    <div class="modal-form-key">
                        <span class="modal-form-label">Path Mappings</span>
                        <p class="modal-form-desc">
                            Paths the calling app sends are rewritten before they are matched, for a
                            container that mounts the library at <code>/data</code> rather than at
                            the server's path. The rewrite runs before <?= OptionName::html('Client Path Translation') ?>.
                        </p>
                    </div>
                    <div class="modal-form-control">
                        <div class="path-mapping-columns" aria-hidden="true">
                            <span>The calling app's path</span>
                            <span></span>
                            <span>Tabularr's path</span>
                            <span></span>
                        </div>
                        <div id="api-token-path-mappings" class="path-mapping-rows"></div>
                        <div class="settings-tools">
                            <button id="api-token-add-mapping" class="btn btn--ghost" type="button">
                                <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i>
                                Add Mapping
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </div>

        <div class="modal-footer">
            <?= InlineStatus::html('', attributes: ['id' => 'api-token-create-status', 'role' => 'status', 'aria-live' => 'polite'], tag: 'span') ?>
            <button id="api-token-create-btn" type="submit" form="api-token-create-form" class="btn btn--primary">
                <i class="<?= Icon::AddItem->classes() ?>"></i>
                Create Token
            </button>
        </div>
    </div>
</div>
