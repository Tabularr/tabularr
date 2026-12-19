<?php
declare(strict_types=1);

use App\Core\AppVersion;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\SettingsPath;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\OrDivider;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\TriggerSources;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TrackEditor\TrackPresetLabels;

/**
 * The trigger wizard of the Triggers page (#webhook-setup-modal): the source that fires the
 * trigger on the kind picker, then what it runs, the token the app sends, and the setup the
 * app needs.
 *
 * `app/trigger-wizard` opens a new trigger on the picker and an existing one on step 1, saves
 * the trigger as step 2 closes and builds step 3 from the saved trigger's URL. The tabs show
 * from step 1 on. All variables below are inherited from the page, the picker's included.
 *
 * @var list<\App\Auth\ApiToken> $activeTokens Usable tokens that may fire a trigger.
 * @var list<\App\Auth\ApiToken> $tokens Every token, usable or not.
 * @var array<string, mixed> $tokenComboConfig
 * @var list<array<string, mixed>> $sourceOptions Every source, with a media manager's events.
 * @var array<string, mixed> $commandFormatComboConfig
 * @var array<string, mixed> $taskComboConfig
 * @var array<string, mixed> $presetComboConfig
 * @var int $bazarrSettleMinutes How long the Bazarr webhook holds a directory before it runs.
 * @var list<array{id: string, name: string}> $subtitleManagers The Bazarr connections whose webhook Tabularr can set.
 * @var array<string, list<array{id: string, name: string}>> $appConnections The Sonarr, Radarr, and Lidarr connections Tabularr can add a trigger's webhook to, by source.
 */
$subtitleManagers = is_array($subtitleManagers ?? null) ? $subtitleManagers : [];
$appConnections = is_array($appConnections ?? null) ? $appConnections : [];
?>
<div id="webhook-setup-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true"
         aria-labelledby="webhook-setup-title">
        <div class="modal-header">
            <div class="modal-header__main modal-header__main--icon">
                <?php // The trigger badge while a source is being chosen, and the chosen
                // source's logo from its tile once the steps show.?>
                <div id="webhook-setup-mark"><?= ModalChrome::titleIcon(Icon::TriggersPage) ?></div>
                <?= ModalChrome::title('Add Trigger', id: 'webhook-setup-title') ?>
                <p class="modal-header__subtitle" id="webhook-setup-subtitle" hidden></p>
            </div>
            <?= ModalChrome::help(HelpDialog::AddTrigger, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['id' => 'webhook-setup-close']) ?>
        </div>

        <ol class="step-progress" id="wizard-progress">
            <li class="step-progress-step is-active" data-step="1" role="button" tabindex="0"><span>1</span>
                Trigger
            </li>
            <li class="step-progress-step" data-step="2" role="button" tabindex="0"><span>2</span> Access</li>
            <li class="step-progress-step" data-step="3" role="button" tabindex="0"><span>3</span> Set up</li>
        </ol>

        <div class="modal-body modal-body--scrollable">
            <?php include __DIR__ . '/../../kind-picker.php'; ?>

            <?php /* Step 1, what starts which task. */ ?>
            <div class="wizard-step" data-step="1">
                <p class="modal-description">Choose the task the trigger starts. The name follows the source and task until you type your own.</p>
                <input type="hidden" id="wizard-source" value=""
                       data-sources="<?= ViewEscape::jsonAttribute($sourceOptions) ?>">
                <?= InlineStatus::html('', attributes: ['id' => 'wizard-step1-status', 'role' => 'status', 'aria-live' => 'polite'], tag: 'span') ?>
                <div class="modal-form-grid modal-form-grid--described">
                    <div class="field modal-form-row">
                        <div class="modal-form-key">
                            <label class="modal-form-label" for="wizard-task-input">Task</label>
                            <p class="modal-form-desc">Runs for the path the source sends.</p>
                        </div>
                        <div class="modal-form-control">
                            <div id="wizard-task"
                                 data-combo="<?= ViewEscape::jsonAttribute($taskComboConfig) ?>"></div>
                        </div>
                    </div>
                    <div class="field modal-form-row" id="wizard-preset-row">
                        <div class="modal-form-key">
                            <label class="modal-form-label" for="wizard-preset-input">Preset</label>
                            <p class="modal-form-desc">The saved options the task runs with. With none, the task defaults apply.</p>
                        </div>
                        <div class="modal-form-control">
                            <div id="wizard-preset"
                                 data-combo="<?= ViewEscape::jsonAttribute($presetComboConfig) ?>"></div>
                            <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['id' => 'wizard-removes-tracks', 'role' => 'note', 'hidden' => true]) ?><span><?= OptionName::marked(TrackPresetLabels::REMOVES_TRACKS_NOTE) ?></span><?= Callout::close() ?>
                            <small class="field-help field-help--reason" id="wizard-preset-none" hidden>No saved presets for this task yet. <?= OptionName::html('New Preset') ?> creates one.</small>
                            <?php // app/trigger-wizard enables New with a task and Edit with exactly one preset.?>
                            <div class="wizard-preset-actions">
                                <button type="button" class="btn btn--ghost btn--sm" id="wizard-preset-new" disabled>
                                    <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> New Preset
                                </button>
                                <button type="button" class="btn btn--ghost btn--sm" id="wizard-preset-edit" disabled>
                                    <i class="<?= Icon::EditItem->classes() ?>" aria-hidden="true"></i> Edit Preset
                                </button>
                            </div>
                        </div>
                    </div>
                    <div class="field modal-form-row" id="wizard-command-format-row" hidden>
                        <div class="modal-form-key">
                            <label class="modal-form-label" for="wizard-command-format-input">Command Format</label>
                        </div>
                        <div class="modal-form-control">
                            <div id="wizard-command-format"
                                 data-combo="<?= ViewEscape::jsonAttribute($commandFormatComboConfig) ?>"></div>
                        </div>
                    </div>
                    <div class="field modal-form-row" id="wizard-path-variable-row" hidden>
                        <div class="modal-form-key">
                            <label class="modal-form-label" for="wizard-path-variable">Path Variable</label>
                            <p class="modal-form-desc">The command reads the file or folder path from the environment
                                variable of this name, which your source sets.</p>
                        </div>
                        <div class="modal-form-control">
                            <input type="text" id="wizard-path-variable" value="TABULARR_PATH" autocomplete="off">
                        </div>
                    </div>
                    <div class="field modal-form-row">
                        <div class="modal-form-key">
                            <label class="modal-form-label" for="wizard-name">Name</label>
                            <p class="modal-form-desc">The trigger is listed under this name, and its URL ends with it.</p>
                        </div>
                        <div class="modal-form-control">
                            <input type="text" id="wizard-name" maxlength="120" autocomplete="off">
                        </div>
                    </div>
                </div>
            </div>

            <?php /* Step 2, authentication and path translation. */ ?>
            <div class="wizard-step" data-step="2" hidden>
                <p class="modal-description">Choose the API token the calling app sends. Only this token fires the trigger.</p>
                <?php if ($activeTokens === [] && $tokens !== []): ?>
                    <?php // app/trigger-wizard hides it once a minted token can be picked.?>
                    <p class="modal-note" id="wizard-no-token-note">
                        <?= Icon::StatusInfo->html(); ?>
                        <span class="modal-note-text">None of the existing tokens may fire a trigger, so this trigger needs a new one.</span>
                    </p>
                <?php endif; ?>
                <div class="modal-form-grid modal-form-grid--described">
                    <?php
                    // The Token row and the create panel take turns. With no token that may
                    // fire, the panel starts open and the row hidden, and a minted token
                    // becomes the row's choice as the panel closes.
                    $hasPick = $activeTokens !== [];
                    ?>
                    <div class="field modal-form-row" id="wizard-token-row"<?= $hasPick ? '' : ' hidden' ?>>
                        <div class="modal-form-key">
                            <label class="modal-form-label" for="wizard-token-select-input">Token</label>
                        </div>
                        <div class="modal-form-control">
                            <div id="wizard-token-select"
                                 data-combo="<?= ViewEscape::jsonAttribute($tokenComboConfig) ?>"></div>
                            <?= InlineStatus::html('', attributes: ['id' => 'wizard-token-status', 'role' => 'status', 'aria-live' => 'polite'], tag: 'span') ?>
                            <div class="wizard-create-token-cta">
                                <button type="button" id="wizard-create-token-toggle" class="btn btn--ghost btn--sm"
                                        aria-expanded="<?= $hasPick ? 'false' : 'true' ?>" aria-controls="wizard-create-token-row">
                                    <i class="<?= Icon::AddItem->classes() ?>"></i>
                                    Create Token
                                </button>
                            </div>
                        </div>
                    </div>
                    <div class="wizard-create-token-row modal-form-grid modal-form-grid--described" id="wizard-create-token-row"<?= $hasPick ? ' hidden' : '' ?>>
                        <div class="field modal-form-row">
                            <div class="modal-form-key">
                                <label class="modal-form-label" for="wizard-new-token-label">New Token</label>
                                <p class="modal-form-desc">The token is listed under this name, for example “Bazarr”.</p>
                            </div>
                            <div class="modal-form-control">
                                <div class="wizard-inline-control">
                                    <input type="text" id="wizard-new-token-label" maxlength="120"
                                           autocomplete="off">
                                    <button type="button" id="wizard-create-token-btn" class="btn btn--primary">
                                        <i class="<?= Icon::AddItem->classes() ?>"></i>
                                        Create Token
                                    </button>
                                </div>
                                <?= InlineStatus::html('', attributes: ['id' => 'wizard-create-status', 'role' => 'status', 'aria-live' => 'polite'], tag: 'span') ?>
                                <button type="button" id="wizard-use-existing-token" class="btn btn--ghost btn--sm"<?= $hasPick ? '' : ' hidden' ?>>
                                    Use Existing Token
                                </button>
                            </div>
                        </div>
                        <?php include __DIR__ . '/wizard-path-mappings.php'; ?>
                    </div>
                </div>
                <p class="modal-note">
                    <?= Icon::StatusInfo->html(); ?>
                    <span class="modal-note-text">Paths also pass through the <?= OptionName::html('Client Path Translation') ?> section of the <?= OptionName::html(SettingsPath::MediaTable->value) ?> page.</span>
                </p>
            </div>

            <?php /* Step 3, instructions for the chosen source. */ ?>
            <div class="wizard-step" data-step="3" hidden>
                <?php
                // Shown when the reveal for the chosen token was refused. The credential
                // fields below then hold a placeholder, and their copy buttons are off, so
                // nobody carries "(pick a token)" into an app as a password.
                ?>
                <?= InlineStatus::html(
                    'This token could not be read, so the credential below is missing. Go back and pick another token, or create one.',
                    StatusTone::Error,
                    attributes: ['id' => 'wizard-token-error', 'role' => 'alert', 'hidden' => true],
                ) ?>
                <div id="wizard-webhook-block">
                    <?php // app/trigger-wizard hides this once Add to the app added the webhook to every chosen
                    // connection, and shows the confirmation under it in its place.?>
                    <div id="wizard-webhook-manual">
                        <p class="modal-note"><i class="<?= Icon::TaskActivity->classes() ?>"></i><span
                                    class="modal-note-text">This trigger starts <strong id="wizard-summary-task">…</strong><span
                                        id="wizard-summary-preset"></span>.</span></p>
                        <?php // app/trigger-wizard shows the panel of the trigger's app, and its Add button posts
                        // to the trigger's app-webhook endpoint, which answers in the footer.?>
                        <?php foreach ($appConnections as $appSource => $connections): ?>
                            <?php $appLabel = TriggerSources::label((string) $appSource); ?>
                            <div class="wizard-set-webhook" data-wizard-app-source="<?= ViewEscape::escape((string) $appSource) ?>" hidden>
                                <?php if ($connections === []): ?>
                                    <p class="modal-description">Connect <?= ViewEscape::escape($appLabel) ?> on the <?= OptionName::html(SettingsPath::Connections->value) ?> page, and Tabularr can add this webhook to <?= ViewEscape::escape($appLabel) ?> itself.</p>
                                <?php else: ?>
                                    <p class="modal-description">Tabularr can add this webhook to <?= ViewEscape::escape($appLabel) ?> itself, or you can follow the steps below.</p>
                                    <?php if (count($connections) > 1): ?>
                                        <div class="wizard-set-webhook__connections">
                                            <?php foreach ($connections as $connection): ?>
                                                <label class="field-check"><input type="checkbox" value="<?= ViewEscape::escape($connection['id']) ?>" data-wizard-app-connection checked> <?= ViewEscape::name($connection['name']) ?><span class="wizard-set-webhook__added" data-wizard-app-added="<?= ViewEscape::escape($connection['id']) ?>" hidden>Added</span></label>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php else: ?>
                                        <p class="modal-description" data-wizard-app-added="<?= ViewEscape::escape($connections[0]['id']) ?>" hidden>Tabularr added this webhook to <?= ViewEscape::name($connections[0]['name']) ?>.</p>
                                    <?php endif; ?>
                                    <div class="wizard-set-webhook__actions">
                                        <button type="button" class="btn btn--secondary btn--sm" data-wizard-app-add data-wizard-app-label="<?= ViewEscape::escape($appLabel) ?>"
                                                data-wizard-app-connections="<?= ViewEscape::escape(implode(' ', array_column($connections, 'id'))) ?>"><?= Icon::AddWebhookToApp->html('button-icon') ?>Add to <?= ViewEscape::escape($appLabel) ?></button>
                                    </div>
                                    <?= OrDivider::html(label: 'Or Set It Up Manually') ?>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                        <ol class="webhook-steps">
                            <li>In <strong id="wizard-app-name">…</strong>, add a Webhook under
                                <span class="text-emphasis"><?= ViewEscape::escape(SettingsPath::of('Settings', 'Connect')) ?></span>.</li>
                            <li id="wizard-webhook-events">Enable <span class="option-name">On File Import</span> and <span class="option-name">On File Upgrade</span>.</li>
                            <li class="webhook-steps__step--reveal">Set <span class="option-name">Method</span> to <code>POST</code> and paste this <span class="option-name">Webhook URL</span>:
                                <div class="control-join has-end api-token-reveal api-token-reveal--sm"><textarea id="wizard-url" class="control control--mono" rows="2" readonly aria-label="Webhook URL" spellcheck="false">…</textarea>
                                    <button type="button" id="wizard-url-copy" class="btn btn--icon control-join__end"
                                            data-tooltip="Copy to clipboard" aria-label="Copy to clipboard"><i class="<?= Icon::CopyAction->classes() ?>"></i>
                                    </button>
                                </div>
                            </li>
                            <li class="webhook-steps__step--reveal">Set <span class="option-name">Username</span> to <code>token</code> and <span class="option-name">Password</span> to:
                                <div class="control-join has-end api-token-reveal api-token-reveal--sm"><code id="wizard-password"
                                                                                         class="control control--mono control--static api-token-code">…</code>
                                    <button type="button" class="btn btn--icon control-join__end js-token-reveal"
                                            data-tooltip="Show token" aria-pressed="false" aria-label="Show token"><i
                                                class="<?= Icon::RevealHidden->classes() ?>"></i></button>
                                    <button type="button" id="wizard-password-copy" class="btn btn--icon control-join__end"
                                            data-tooltip="Copy to clipboard" aria-label="Copy to clipboard"><i class="<?= Icon::CopyAction->classes() ?>"></i>
                                    </button>
                                </div>
                            </li>
                            <li>Test the connection, then save it.</li>
                        </ol>
                        <?php // app/trigger-wizard names the source's missing-file event, and hides this for a source with none.?>
                        <p class="modal-note" id="wizard-missing-file-note" hidden>
                            <?= Icon::StatusInfo->html(); ?>
                            <span class="modal-note-text">Optional, and separate from the task: checking <span class="option-name" id="wizard-missing-file-event">…</span> as well lets <?= ViewEscape::escape(AppVersion::NAME); ?> repair <span class="wizard-missing-file-app">…</span> losing track of files after a title folder moves. One trigger per <span class="wizard-missing-file-app">…</span> is enough.</span>
                        </p>
                    </div>
                    <div class="wizard-added" id="wizard-webhook-added" role="status" hidden>
                        <?= Icon::StatusSuccess->html('wizard-added__icon') ?>
                        <p class="wizard-added__title" id="wizard-webhook-added-title">Webhook Added</p>
                        <div class="wizard-added__lines" id="wizard-webhook-added-lines"></div>
                    </div>
                </div><?php /* /#wizard-webhook-block */ ?>

                <div id="wizard-bazarr-webhook-block" hidden>
                    <p class="modal-description">In Bazarr 1.6.1 and later, open <span class="text-emphasis"><?= ViewEscape::escape(SettingsPath::of('Settings', 'Application', 'General', 'Incoming Webhooks')) ?></span>.
                        In 1.5.4 to 1.6.0 it is <span class="text-emphasis"><?= ViewEscape::escape(SettingsPath::of('Settings', 'General', 'External Integrations')) ?></span>.
                        An older Bazarr has no external webhook, so update it first.
                    </p>
                    <p class="modal-note"><i class="<?= Icon::TaskActivity->classes() ?>"></i><span
                                class="modal-note-text">This trigger starts <strong id="wizard-bazarr-summary-task">…</strong><span
                                    id="wizard-bazarr-summary-preset"></span>.</span></p>
                    <?php if ($subtitleManagers !== []): ?>
                        <?php // app/trigger-wizard posts the URL below to the trigger's
                        // subtitle-manager-webhook endpoint, and asks before it replaces an address
                        // that is not this trigger.?>
                        <div class="wizard-set-webhook" id="wizard-bazarr-set">
                            <p class="modal-description">Tabularr can save this URL and the token in the settings of Bazarr for you, instead of the steps below.</p>
                            <div class="wizard-set-webhook__actions">
                                <?php foreach ($subtitleManagers as $subtitleManager): ?>
                                    <button type="button" class="btn btn--secondary btn--sm btn--cut" data-wizard-set-subtitle-webhook="<?= ViewEscape::escape($subtitleManager['id']) ?>" data-wizard-set-name="<?= ViewEscape::escape($subtitleManager['name']) ?>"<?= ValueTitle::attribute('Set in ' . $subtitleManager['name']) ?>><span class="btn__cut">Set in <?= ViewEscape::name($subtitleManager['name']) ?></span></button>
                                <?php endforeach; ?>
                            </div>
                            <?= InlineStatus::html('', attributes: ['id' => 'wizard-bazarr-set-status', 'role' => 'status', 'aria-live' => 'polite']) ?>
                        </div>
                    <?php endif; ?>
                    <ol class="webhook-steps">
                        <li class="webhook-steps__step--reveal">Enable the external webhook and paste this URL:
                            <div class="control-join has-end api-token-reveal api-token-reveal--sm"><textarea id="wizard-bazarr-url" class="control control--mono" rows="2" readonly aria-label="Bazarr webhook URL" spellcheck="false">…</textarea>
                                <button type="button" id="wizard-bazarr-url-copy" class="btn btn--icon control-join__end"
                                        data-tooltip="Copy to clipboard" aria-label="Copy to clipboard"><i class="<?= Icon::CopyAction->classes() ?>"></i>
                                </button>
                            </div>
                        </li>
                        <li class="webhook-steps__step--reveal">Set <span class="option-name">Username</span> to <code>token</code> and <span class="option-name">Password</span> to:
                            <div class="control-join has-end api-token-reveal api-token-reveal--sm"><code id="wizard-bazarr-password"
                                                                                     class="control control--mono control--static api-token-code">…</code>
                                <button type="button" class="btn btn--icon control-join__end js-token-reveal"
                                        data-tooltip="Show token" aria-pressed="false" aria-label="Show token"><i
                                            class="<?= Icon::RevealHidden->classes() ?>"></i></button>
                                <button type="button" id="wizard-bazarr-password-copy" class="btn btn--icon control-join__end"
                                        data-tooltip="Copy to clipboard" aria-label="Copy to clipboard"><i class="<?= Icon::CopyAction->classes() ?>"></i>
                                </button>
                            </div>
                        </li>
                        <li><span class="option-name">Save</span> the settings, then use <span class="option-name">Test Connection</span>. Bazarr's test reads the saved webhook, so
                            testing first checks the previous values.
                        </li>
                    </ol>
                    <p class="modal-note"><?= Icon::StatusInfo->html(); ?><span class="modal-note-text">Bazarr 1.6.2 and later name the subtitle they wrote, so the task runs on that file right away, and a deleted subtitle starts nothing. Earlier releases send only the folder, so the task starts about <?= ViewEscape::escape(CountFormatter::withNoun($bazarrSettleMinutes, 'minute', 'minutes')) ?> later, once a freshly written subtitle has settled, and a deletion starts it too.</span>
                    </p>
                </div>

                <div id="wizard-custom-webhook-block" hidden>
                    <p class="modal-description">Set the calling app to send an authenticated request to the trigger.</p>
                    <p class="modal-note"><i class="<?= Icon::TaskActivity->classes() ?>"></i><span
                                class="modal-note-text">This trigger starts <strong id="wizard-custom-summary-task">…</strong><span
                                    id="wizard-custom-summary-preset"></span>.</span></p>
                    <ol class="webhook-steps">
                        <li class="webhook-steps__step--reveal">Send <code>POST</code> to:
                            <div class="control-join has-end api-token-reveal api-token-reveal--sm"><textarea id="wizard-custom-url" class="control control--mono" rows="2" readonly aria-label="Task request URL" spellcheck="false">…</textarea>
                                <button type="button" id="wizard-custom-url-copy" class="btn btn--icon control-join__end"
                                        data-tooltip="Copy to clipboard" aria-label="Copy to clipboard"><i class="<?= Icon::CopyAction->classes() ?>"></i>
                                </button>
                            </div>
                        </li>
                        <li class="webhook-steps__step--reveal">Add <code>Authorization: Bearer &lt;token&gt;</code> using this value:
                            <div class="control-join has-end api-token-reveal api-token-reveal--sm"><code id="wizard-custom-header-value"
                                                                                     class="control control--mono control--static api-token-code">…</code>
                                <button type="button" class="btn btn--icon control-join__end js-token-reveal"
                                        data-tooltip="Show token" aria-pressed="false" aria-label="Show token"><i
                                            class="<?= Icon::RevealHidden->classes() ?>"></i></button>
                                <button type="button" id="wizard-custom-header-value-copy" class="btn btn--icon control-join__end"
                                        data-tooltip="Copy to clipboard" aria-label="Copy to clipboard"><i class="<?= Icon::CopyAction->classes() ?>"></i>
                                </button>
                            </div>
                        </li>
                        <li>Send each path as <code>targetPaths[]</code> form data, or as a <code>targetPaths</code>
                            JSON array. To run the task over every library instead, send <code>runAll=true</code>
                            and no paths. A task that works on files refuses a request that sends neither, and
                            every task refuses one that sends both.
                        </li>
                    </ol>
                </div>

                <div id="wizard-shell-block" hidden>
                    <p class="modal-description" id="wizard-shell-intro-source">Your source runs this command for each
                        path, with the path in the environment variable <code class="wizard-shell-path-variable">TABULARR_PATH</code>.</p>
                    <p class="modal-description" id="wizard-shell-intro-prompt" hidden>Run this at a PowerShell prompt
                        to check that the token and the task work. It is not a command a source can run.</p>
                    <p class="modal-note"><i class="<?= Icon::TaskActivity->classes() ?>"></i><span
                                class="modal-note-text">This trigger starts <strong id="wizard-shell-summary-task">…</strong><span
                                    id="wizard-shell-summary-preset"></span>.</span></p>
                    <ol class="webhook-steps">
                        <li class="webhook-steps__step--reveal"><span id="wizard-shell-paste-into-source">Paste this complete command into the source's command field, or into a script the source runs:</span><span
                                    id="wizard-shell-paste-into-prompt" hidden>Copy this command:</span>
                            <div class="control-join has-end api-token-reveal api-token-reveal--sm">
                                <code id="wizard-shell-command" class="control control--mono control--static api-token-code">…</code>
                                <button type="button" id="wizard-shell-command-reveal"
                                        class="btn btn--icon control-join__end js-token-reveal"
                                        data-tooltip="Show token" aria-pressed="false" aria-label="Show token">
                                    <i class="<?= Icon::RevealHidden->classes() ?>"></i>
                                </button>
                                <button type="button" id="wizard-shell-command-copy" class="btn btn--icon control-join__end"
                                        data-tooltip="Copy to clipboard" aria-label="Copy to clipboard">
                                    <i class="<?= Icon::CopyAction->classes() ?>"></i>
                                </button>
                            </div>
                            <span id="wizard-shell-variable-hint">The source or the script sets <code class="wizard-shell-path-variable">TABULARR_PATH</code> before the command runs.</span>
                        </li>
                        <li id="wizard-shell-save-step">Save the source's settings. The command queues the task and
                            returns immediately.
                        </li>
                        <li id="wizard-shell-prompt-step" hidden>Run the command, and type the path of a real file when it
                            asks for one. A refused request ends with an error.
                        </li>
                    </ol>
                    <p class="modal-note">
                        <?= Icon::StatusInfo->html(); ?>
                        <span class="modal-note-text">The command contains the token, so treat it like a password. <span
                                    id="wizard-shell-source-note">Paste it unchanged, and add no placeholder of the source to it. A source that cannot set an environment variable needs a script that does, or a <?= OptionName::html('Custom Webhook') ?>.</span></span>
                    </p>
                </div><?php /* /#wizard-shell-block */ ?>
            </div>
        </div>

        <div class="modal-footer modal-footer--split">
            <button type="button" id="wizard-back" class="btn btn--ghost" hidden>
                <i class="<?= Icon::Back->classes() ?>"></i> Back
            </button>
            <?php // An edit opens on step 1, where this reopens the picker to choose another source.?>
            <button type="button" id="wizard-change-source" class="btn btn--ghost" hidden>Change Source</button>
            <div class="modal-footer__actions">
                <?= InlineStatus::html('', attributes: ['id' => 'wizard-save-status', 'role' => 'status', 'aria-live' => 'polite'], tag: 'span') ?>
                <?php // On the Set up step of a Sonarr, Radarr, or Lidarr trigger, a line for each connection that says whether it reaches Tabularr.?>
                <div id="wizard-app-status" class="wizard-app-status" role="status" aria-live="polite" hidden></div>
                <button type="button" id="wizard-cancel" class="btn btn--ghost" hidden>Cancel</button>
                <button type="button" id="wizard-app-retry" class="btn btn--ghost" data-recheck="wizard-apps" hidden><i class="fa-solid fa-rotate" aria-hidden="true"></i> <span data-wizard-app-retry-label>Check Again</span></button>
                <button type="button" id="wizard-next" class="btn btn--primary">
                    Next <i class="<?= Icon::Forward->classes() ?>"></i>
                </button>
                <button type="button" id="wizard-save" class="btn btn--primary" hidden>
                    <i class="<?= Icon::Save->classes() ?>" aria-hidden="true"></i> Save Trigger
                </button>
                <button type="button" id="wizard-done" class="btn btn--primary" hidden>Done</button>
            </div>
        </div>
    </div>
</div>
