<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;
use App\Notifications\Apprise\AppriseTargetModule;
use App\Notifications\Apprise\AppriseTargetSender;
use App\Notifications\ChatMessageChoices;
use App\Notifications\Discord\DiscordTargetModule;
use App\Notifications\Discord\DiscordTargetSender;
use App\Notifications\NotificationConditions;
use App\Notifications\NotificationEventType;
use App\Notifications\Ntfy\NtfyTargetModule;
use App\Notifications\Script\ScriptTargetModule;
use App\Notifications\Webhook\WebhookTargetModule;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The target dialog of the Notifications page (#notification-target-modal): the kind picker
 * for a new target, then the target's fields, its events with their conditions, and its path
 * rules.
 *
 * `app/notification-target-dialog` opens a new target on the picker and an existing one on
 * its fields, showing the elements whose `data-target-kind` lists its kind. A stored address,
 * header list or token opens blank with a flag, and Show asks the reveal route for one value.
 * Each event's conditions sit under its card, and the script builds their dropdowns from the
 * options below. A chat or push target also chooses there which facts each message lists and
 * the template its sentence is written from. A Script target picks its file from the scripts
 * folder's files, listed when the page loaded, under the warning that a script runs with the
 * app's access. All variables are inherited from the page.
 *
 * @var list<array{value: string, label: string, defaults: object, facts: list<array{name: string, label: string}>, names: list<string>, needs: string}> $eventOptions
 * @var array{tasks: list<array{value: string, label: string, system: bool}>, libraries: list<array{value: string, label: string}>, changes: list<array{value: string, label: string}>} $conditionOptions
 * @var array{path: string, names: list<string>}|null $scriptFolder null when the Script type is not installed
 */

/** @var list<array{value: string, label: string, defaults: object, facts: list<array{name: string, label: string}>, names: list<string>, needs: string}> $eventOptions */
$eventOptions = $eventOptions ?? [];
/** @var array{path: string, names: list<string>}|null $scriptFolder */
$scriptFolder = $scriptFolder ?? null;

// A row lists every kind it belongs to, separated by spaces.
$chatKinds = implode(' ', [DiscordTargetModule::KIND, NtfyTargetModule::KIND, AppriseTargetModule::KIND]);
$addressKinds = WebhookTargetModule::KIND . ' ' . $chatKinds;

// What each event sends, under its name. The sentence leads with when it is sent.
$eventLines = [
    NotificationEventType::TaskFinished->value    => 'Sent when a task run ends without errors.',
    NotificationEventType::TaskFailed->value      => 'Sent when a task run fails or ends with errors.',
    NotificationEventType::FileChanged->value     => 'Sent for each file a task rewrites, renames, moves, adds, or removes.',
    NotificationEventType::TitleAdded->value      => "Sent for each title a scan adds, up to " . SettingsRegistry::NOTIFICATIONS_TITLES_PER_SCAN_LIMIT . " a scan, from a library's second scan on.",
    NotificationEventType::ScanFinished->value    => 'Sent when a scan completes, with what it found.',
    NotificationEventType::HealthAlert->value     => 'Sent once for each issue ' . SettingsPath::Status->value . ' lists, and once for each connection that becomes unavailable, within about a minute.',
    NotificationEventType::EpisodeMismatch->value => 'Sent once for the files a media server has shown as another episode or with no match for an hour, naming the first three and how many more.',
    NotificationEventType::UpdateAvailable->value => 'Sent when Check for Updates finds a newer release.',
];

// What a chat or push target receives in place of an event's line, where it differs.
$chatEventLines = [
    NotificationEventType::FileChanged->value => 'Sent once per run for the files a task rewrites, renames, moves, adds, or removes, naming the first three and how many more.',
];

// Each condition's row: its label, its description and the control the script builds.
$conditionRows = [
    NotificationConditions::TASKS      => ['label' => 'Tasks', 'desc' => 'With none chosen, every task.', 'control' => 'multi', 'source' => 'tasks', 'placeholder' => 'Every Task'],
    NotificationConditions::STARTED_BY => ['label' => 'Started By', 'desc' => 'Tabularr covers a schedule, a trigger, an API call, and a run it starts on its own.', 'control' => 'single', 'source' => 'startedBy', 'placeholder' => ''],
    NotificationConditions::LIBRARIES  => ['label' => 'Libraries', 'desc' => 'With none chosen, every library.', 'control' => 'multi', 'source' => 'libraries', 'placeholder' => 'Every Library'],
    NotificationConditions::CHANGES    => ['label' => 'Changes', 'desc' => 'With none chosen, every change.', 'control' => 'multi', 'source' => 'changes', 'placeholder' => 'Every Change'],
    NotificationConditions::SEVERITY   => ['label' => 'Lowest Severity', 'desc' => 'Error leaves out the issues that stop one feature.', 'control' => 'single', 'source' => 'severity', 'placeholder' => ''],
];

// What an event's template also writes, where it does more than the event's own message.
$templateLines = [
    NotificationEventType::FileChanged->value => 'It also writes the one message a run of several files sends, which {file_count} and {file_names} count and name.',
];

// The message rows a chat or push target shows under each event.
$messageRows = [
    'facts'    => ['label' => 'Message Facts', 'desc' => 'Each checked fact is listed under the sentence. A fact the event leaves empty is left out.'],
    'template' => ['label' => 'Message Template', 'desc' => 'The sentence is written from this, with each name in braces replaced by its value.'],
];

$conditionChoices = [
    ...$conditionOptions,
    'startedBy' => [
        ['value' => NotificationConditions::STARTED_BY_ANYONE, 'label' => 'Anyone'],
        ['value' => NotificationConditions::STARTED_BY_PERSON, 'label' => 'A Person'],
        ['value' => NotificationConditions::STARTED_BY_APP, 'label' => 'Tabularr'],
    ],
    'severity' => [
        ['value' => 'warning', 'label' => 'Warning'],
        ['value' => 'error', 'label' => 'Error'],
    ],
];
?>
<div id="notification-target-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true"
         aria-labelledby="notification-target-title">
        <div class="modal-header">
            <div class="modal-header__main modal-header__main--icon">
                <?php // The bell while a type is being chosen, and the chosen type's mark once the form shows.?>
                <div id="notification-target-mark"><?= ModalChrome::titleIcon(Icon::NotificationsPage) ?></div>
                <?= ModalChrome::title('Add Target', id: 'notification-target-title') ?>
                <p class="modal-header__subtitle" id="notification-target-subtitle" hidden></p>
            </div>
            <?= ModalChrome::help(HelpDialog::NotificationTarget, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'notifications.close-target']) ?>
        </div>

        <div class="modal-body modal-body--scrollable">
            <?php include __DIR__ . '/../../kind-picker.php'; ?>

            <div id="notification-target-form" hidden
                 data-condition-choices="<?= ViewEscape::jsonAttribute($conditionChoices) ?>"
                 data-event-defaults="<?= ViewEscape::jsonAttribute(array_combine(array_column($eventOptions, 'value'), array_column($eventOptions, 'defaults'))) ?>">
                <div class="modal-form-grid modal-form-grid--described">
                    <div class="modal-form-section">Target</div>
                    <div class="field modal-form-row">
                        <div class="modal-form-key">
                            <label class="modal-form-label" for="nt-name">Name</label>
                            <p class="modal-form-desc">The target is listed and logged under this name.</p>
                        </div>
                        <div class="modal-form-control">
                            <input type="text" id="nt-name" maxlength="120" autocomplete="off">
                        </div>
                    </div>

                    <?php // The address opens blank for a stored target. Blank on save keeps the stored one.?>
                    <div class="field modal-form-row" data-target-kind="<?= ViewEscape::escape($addressKinds) ?>">
                        <div class="modal-form-key">
                            <label class="modal-form-label" for="nt-url">Address</label>
                            <p class="modal-form-desc" data-target-kind="<?= ViewEscape::escape(WebhookTargetModule::KIND) ?>">Each event is posted here as JSON. Include <code>http://</code> or <code>https://</code>.</p>
                            <p class="modal-form-desc" data-target-kind="<?= ViewEscape::escape(DiscordTargetModule::KIND) ?>">Each event is posted to this channel webhook. Copy it from Integrations → Webhooks in the channel's settings.</p>
                            <p class="modal-form-desc" data-target-kind="<?= ViewEscape::escape(NtfyTargetModule::KIND) ?>">Each event is published to this topic, such as <code>https://ntfy.sh/your-topic</code>. A user name and password can go in it, as <code>https://user:password@host/topic</code>.</p>
                            <p class="modal-form-desc" data-target-kind="<?= ViewEscape::escape(AppriseTargetModule::KIND) ?>">Each event goes to this saved configuration on an Apprise API server, such as <code>http://apprise:8000/notify/apprise</code>.</p>
                        </div>
                        <div class="modal-form-control">
                            <div class="control-join has-end">
                                <input type="password" id="nt-url" class="control" autocomplete="off" spellcheck="false"
                                       aria-describedby="nt-url-hint">
                                <button type="button" class="btn btn--icon control-join__end" data-action="notifications.reveal"
                                        data-reveal-field="url" data-reveal-input="nt-url"
                                        data-tooltip="Show address" aria-label="Show address" aria-pressed="false">
                                    <i class="<?= Icon::RevealHidden->classes() ?>" aria-hidden="true"></i>
                                </button>
                            </div>
                            <p class="field-help" id="nt-url-hint" hidden>An address is stored. Leave this blank to keep it.</p>
                        </div>
                    </div>

                    <div class="field modal-form-row" data-target-kind="<?= ViewEscape::escape(WebhookTargetModule::KIND) ?>">
                        <div class="modal-form-key">
                            <label class="modal-form-label" for="nt-headers">Headers</label>
                            <p class="modal-form-desc">Sent with each request, one <code>Name: value</code> per line. Optional.</p>
                        </div>
                        <div class="modal-form-control">
                            <div class="control-join has-end">
                                <textarea id="nt-headers" class="control control--mono" rows="2" autocomplete="off" spellcheck="false"
                                          aria-describedby="nt-headers-hint"></textarea>
                                <button type="button" class="btn btn--icon control-join__end" data-action="notifications.reveal"
                                        data-reveal-field="headers" data-reveal-input="nt-headers"
                                        data-tooltip="Show headers" aria-label="Show headers" aria-pressed="false">
                                    <i class="<?= Icon::RevealHidden->classes() ?>" aria-hidden="true"></i>
                                </button>
                            </div>
                            <p class="field-help" id="nt-headers-hint" hidden>
                                <span id="nt-headers-hint-text">Headers are stored. Leave this blank to keep them.</span>
                                <button type="button" class="btn btn--link" data-action="notifications.clear-headers">Remove the Stored Headers</button>
                            </p>
                        </div>
                    </div>

                    <div class="field modal-form-row" data-target-kind="<?= ViewEscape::escape(NtfyTargetModule::KIND) ?>">
                        <div class="modal-form-key">
                            <label class="modal-form-label" for="nt-token">Access Token</label>
                            <p class="modal-form-desc">Sent with each event for a topic that needs a login. Create one on the ntfy account page. Optional.</p>
                        </div>
                        <div class="modal-form-control">
                            <div class="control-join has-end">
                                <input type="password" id="nt-token" class="control control--mono" autocomplete="off" spellcheck="false"
                                       aria-describedby="nt-token-hint">
                                <button type="button" class="btn btn--icon control-join__end" data-action="notifications.reveal"
                                        data-reveal-field="token" data-reveal-input="nt-token"
                                        data-tooltip="Show token" aria-label="Show token" aria-pressed="false">
                                    <i class="<?= Icon::RevealHidden->classes() ?>" aria-hidden="true"></i>
                                </button>
                            </div>
                            <p class="field-help" id="nt-token-hint" hidden>
                                <span id="nt-token-hint-text">A token is stored. Leave this blank to keep it.</span>
                                <button type="button" class="btn btn--link" data-action="notifications.clear-token">Remove the Stored Token</button>
                            </p>
                        </div>
                    </div>

                    <div class="field modal-form-row" data-target-kind="<?= ViewEscape::escape(DiscordTargetModule::KIND) ?>">
                        <div class="modal-form-key">
                            <label class="modal-form-label" for="nt-post-as">Post As</label>
                            <p class="modal-form-desc">The name Discord shows on each message. Blank uses the webhook's own name, such as Captain Hook. Optional.</p>
                        </div>
                        <div class="modal-form-control">
                            <input type="text" id="nt-post-as" class="control" maxlength="<?= DiscordTargetSender::POST_AS_MAX_LENGTH ?>" autocomplete="off" spellcheck="false">
                        </div>
                    </div>

                    <div class="field modal-form-row" data-target-kind="<?= ViewEscape::escape(AppriseTargetModule::KIND) ?>">
                        <div class="modal-form-key">
                            <label class="modal-form-label" for="nt-tag">Tag</label>
                            <p class="modal-form-desc">Sends each event only to the configuration's services with this tag. A configuration whose services all carry tags needs one. Separate several with commas to reach a service with any of them. Optional.</p>
                        </div>
                        <div class="modal-form-control">
                            <input type="text" id="nt-tag" class="control" maxlength="<?= AppriseTargetSender::TAG_MAX_LENGTH ?>" autocomplete="off" spellcheck="false">
                        </div>
                    </div>

                    <p class="modal-note" data-target-kind="<?= ViewEscape::escape($chatKinds) ?>">
                        <?= Icon::StatusInfo->html(); ?>
                        <span class="modal-note-text">Each event is sent as its sentence and its facts. A link into Tabularr is added when <?= OptionName::html('Tabularr Address') ?> is set on the <?= OptionName::html(SettingsPath::General->value) ?> page.</span>

                    </p>

                    <?php // A new target mints its signing secret on save, so the row shows once the target exists.?>
                    <div class="field modal-form-row" id="nt-signing-row" data-target-kind="<?= ViewEscape::escape(WebhookTargetModule::KIND) ?>" hidden>
                        <div class="modal-form-key">
                            <label class="modal-form-label" for="nt-signing">Signing Secret</label>
                            <p class="modal-form-desc">Each request carries a Standard Webhooks signature made with it.</p>
                        </div>
                        <div class="modal-form-control">
                            <div class="control-join has-end">
                                <input type="password" id="nt-signing" class="control control--mono" readonly autocomplete="off"
                                       spellcheck="false" value="••••••••••••••••">
                                <button type="button" class="btn btn--icon control-join__end" data-action="notifications.reveal"
                                        data-reveal-field="signingSecret" data-reveal-input="nt-signing"
                                        data-tooltip="Show signing secret" aria-label="Show signing secret" aria-pressed="false">
                                    <i class="<?= Icon::RevealHidden->classes() ?>" aria-hidden="true"></i>
                                </button>
                            </div>
                            <div class="settings-tools">
                                <button type="button" class="btn btn--ghost btn--sm" data-action="notifications.regenerate-signing">
                                    <i class="fa-solid fa-rotate" aria-hidden="true"></i> Regenerate
                                </button>
                            </div>
                        </div>
                    </div>
                    <p class="modal-note" id="nt-signing-note" data-target-kind="<?= ViewEscape::escape(WebhookTargetModule::KIND) ?>">
                        <?= Icon::StatusInfo->html(); ?>
                        <span class="modal-note-text">Saving the target creates its signing secret, which a receiver can use to check each request.</span>
                    </p>

                    <?php if ($scriptFolder !== null): ?>
                        <?php // The files the folder held when the page loaded. A file added later shows after a reload.?>
                        <div class="field modal-form-row" data-target-kind="<?= ViewEscape::escape(ScriptTargetModule::KIND) ?>">
                            <div class="modal-form-key">
                                <label class="modal-form-label" for="nt-script-input">Script</label>
                                <p class="modal-form-desc">This file runs once for each event, with the event as JSON on standard input.</p>
                            </div>
                            <div class="modal-form-control">
                                <div id="nt-script" data-script-names="<?= ViewEscape::jsonAttribute($scriptFolder['names']) ?>"></div>
                                <p class="field-help">Put a script in <code class="notification-script-folder"><?= ViewEscape::shownPath(PathNormalizer::forDisplay($scriptFolder['path'])) ?></code> by hand, then reload this page to list it.</p>
                            </div>
                        </div>

                        <div class="field modal-form-row" data-target-kind="<?= ViewEscape::escape(ScriptTargetModule::KIND) ?>">
                            <div class="modal-form-key">
                                <label class="modal-form-label" for="nt-time-limit">Time Limit</label>
                                <p class="modal-form-desc">A run still going after this many seconds is ended and counts as failed.</p>
                            </div>
                            <div class="modal-form-control">
                                <input type="number" id="nt-time-limit" class="control" min="1" max="<?= SettingsRegistry::NOTIFICATIONS_SCRIPT_TIMEOUT_MAX_SECONDS ?>" step="1"
                                       value="<?= SettingsRegistry::NOTIFICATIONS_SCRIPT_TIMEOUT_SECONDS ?>" aria-describedby="nt-time-limit-hint">
                                <p class="field-help" id="nt-time-limit-hint">From 1 to <?= SettingsRegistry::NOTIFICATIONS_SCRIPT_TIMEOUT_MAX_SECONDS ?> seconds.</p>
                            </div>
                        </div>

                        <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['data-target-kind' => ScriptTargetModule::KIND]) ?>
                            <span>A script runs as Tabularr's own account and can read, change, or delete anything Tabularr can. Put only scripts you trust in the scripts folder.</span>
                        <?= Callout::close() ?>
                        <p class="modal-note" data-target-kind="<?= ViewEscape::escape(ScriptTargetModule::KIND) ?>">
                            <?= Icon::StatusInfo->html(); ?>
                            <span class="modal-note-text">Exit code 0 counts as delivered. A script that changes on disk switches its target off until you switch it on again.</span>
                        </p>
                    <?php endif; ?>

                    <div class="modal-form-section">Events</div>
                    <div class="notification-events" id="nt-events">
                        <?php foreach ($eventOptions as $event): ?>
                            <?php
                            $slug = str_replace('.', '-', $event['value']);
                            $conditionKeys = array_keys((array) $event['defaults']);
                            ?>
                            <?php $needs = $event['needs'] ?? ''; // An event that needs a connection that is not there says so and cannot be checked.?>
                            <div class="notification-event" data-event="<?= ViewEscape::escape($event['value']) ?>">
                                <label class="choice-card choice-card--with-desc choice-card--with-trailing">
                                    <input type="checkbox" id="nt-event-<?= ViewEscape::escape($slug) ?>" data-event-toggle<?= $needs !== '' ? ' disabled' : '' ?>>
                                    <span class="choice-card__body">
                                        <span class="choice-card__title"><?= ViewEscape::escape($event['label']) ?></span>
                                        <?php if ($needs !== ''): ?>
                                            <span class="choice-card__desc" data-event-needs><?= ViewEscape::escape($needs) ?></span>
                                        <?php elseif (isset($chatEventLines[$event['value']])): ?>
                                            <span class="choice-card__desc" data-target-kind="<?= ViewEscape::escape(WebhookTargetModule::KIND . ' ' . ScriptTargetModule::KIND) ?>"><?= ViewEscape::escape($eventLines[$event['value']] ?? '') ?></span>
                                            <span class="choice-card__desc" data-target-kind="<?= ViewEscape::escape($chatKinds) ?>"><?= ViewEscape::escape($chatEventLines[$event['value']]) ?></span>
                                        <?php else: ?>
                                            <span class="choice-card__desc"><?= ViewEscape::escape($eventLines[$event['value']] ?? '') ?><?php if ($event['value'] === NotificationEventType::EpisodeMismatch->value): ?> Which files count is set in the <?= AppLink::html(SettingsDestination::Metadata, section: 'title-matching', label: 'Title Matching') ?> section of the <?= AppLink::html(SettingsDestination::Metadata) ?> page.<?php endif; ?></span>
                                        <?php endif; ?>

                                    </span>
                                </label>
                                <?php // The chevron opens and closes the event's settings. Checking the box leaves them as they are.?>
                                <button type="button" class="btn btn--icon btn--sm btn--quiet notification-event-expand" data-event-expand
                                        aria-expanded="false" aria-controls="nt-event-<?= ViewEscape::escape($slug) ?>-settings"
                                        aria-label="Settings of <?= ViewEscape::escape($event['label']) ?>" data-tooltip="Settings" hidden>
                                    <?= Icon::ExpandRow->html('notification-event-chevron') ?>
                                </button>
                                <?php // The block holds the conditions and, for a chat or push target, the message choices.?>
                                <div class="notification-conditions" id="nt-event-<?= ViewEscape::escape($slug) ?>-settings" data-conditions hidden>
                                    <?php if ($conditionKeys !== []): ?>
                                        <div class="modal-form-grid modal-form-grid--described">
                                            <?php foreach ($conditionKeys as $condition): ?>
                                                <?php if ($condition === NotificationConditions::CHANGED_ONLY): ?>
                                                    <?php $isScan = $event['value'] === NotificationEventType::ScanFinished->value; ?>
                                                    <div class="field modal-form-row modal-form-row--check">
                                                        <div class="modal-form-key">
                                                            <span class="modal-form-label">Changes</span>
                                                            <p class="modal-form-desc"><?= ViewEscape::escape($isScan
                                                                ? 'A scan that found nothing new, changed, moved, or missing is left out.'
                                                                : 'A run that changed no file is left out. A system task says itself whether it changed something.') ?></p>
                                                        </div>
                                                        <div class="modal-form-control field--inline-checks">
                                                            <label>
                                                                <input type="checkbox" data-condition="<?= ViewEscape::escape($condition) ?>">
                                                                <?= ViewEscape::escape($isScan ? 'Skip Unchanged Scans' : 'Skip Unchanged Runs') ?>
                                                            </label>
                                                        </div>
                                                    </div>
                                                <?php elseif (isset($conditionRows[$condition])): ?>
                                                    <?php $row = $conditionRows[$condition]; ?>
                                                    <div class="field modal-form-row">
                                                        <div class="modal-form-key">
                                                            <label class="modal-form-label" for="nt-<?= ViewEscape::escape($slug . '-' . $condition) ?>-input"><?= ViewEscape::escape($row['label']) ?></label>
                                                            <p class="modal-form-desc"><?= ViewEscape::escape($row['desc']) ?></p>
                                                        </div>
                                                        <div class="modal-form-control">
                                                            <div id="nt-<?= ViewEscape::escape($slug . '-' . $condition) ?>"
                                                                 data-condition="<?= ViewEscape::escape($condition) ?>"
                                                                 data-condition-control="<?= ViewEscape::escape($row['control']) ?>"
                                                                 data-condition-source="<?= ViewEscape::escape($row['source']) ?>"
                                                                 data-condition-placeholder="<?= ViewEscape::escape($row['placeholder']) ?>"
                                                                 data-condition-item-tasks="<?= ViewEscape::escape($event['value'] === NotificationEventType::FileChanged->value ? '1' : '0') ?>"></div>
                                                        </div>
                                                    </div>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($event['facts'] !== []): ?>
                                        <?php // Closed until opened, or until the target's stored choices differ from the defaults.?>
                                        <details class="option-fold<?= $conditionKeys === [] ? ' option-fold--first' : '' ?>" data-message data-target-kind="<?= ViewEscape::escape($chatKinds) ?>">
                                            <summary class="option-fold-summary">
                                                <i class="<?= Icon::ExpandRow->classes() ?> option-fold-chevron" aria-hidden="true"></i>
                                                <span class="option-fold-title">Message</span>
                                                <span class="option-fold-meta option-fold-changed" data-message-meta hidden>Changed</span>
                                            </summary>
                                            <div class="option-fold-body modal-form-grid modal-form-grid--described">
                                                <div class="field modal-form-row modal-form-row--check">
                                                    <div class="modal-form-key">
                                                        <span class="modal-form-label"><?= ViewEscape::escape($messageRows['facts']['label']) ?></span>
                                                        <p class="modal-form-desc"><?= ViewEscape::escape($messageRows['facts']['desc']) ?></p>
                                                    </div>
                                                    <div class="modal-form-control field--inline-checks">
                                                        <?php foreach ($event['facts'] as $fact): ?>
                                                            <label>
                                                                <input type="checkbox" data-message-fact="<?= ViewEscape::escape($fact['name']) ?>" checked>
                                                                <?= ViewEscape::escape($fact['label']) ?>
                                                            </label>
                                                        <?php endforeach; ?>
                                                    </div>
                                                </div>
                                                <div class="field modal-form-row">
                                                    <div class="modal-form-key">
                                                        <label class="modal-form-label" for="nt-<?= ViewEscape::escape($slug) ?>-template"><?= ViewEscape::escape($messageRows['template']['label']) ?></label>
                                                        <p class="modal-form-desc"><?= ViewEscape::escape($messageRows['template']['desc']) ?> <code><?= ViewEscape::escape(ChatMessageChoices::DEFAULT_TEMPLATE) ?></code> is the event's own sentence.<?= isset($templateLines[$event['value']]) ? ' ' . ViewEscape::escape($templateLines[$event['value']]) : '' ?></p>
                                                    </div>
                                                    <div class="modal-form-control">
                                                        <textarea id="nt-<?= ViewEscape::escape($slug) ?>-template" class="control" rows="2"
                                                                  maxlength="<?= ChatMessageChoices::TEMPLATE_MAX_LENGTH ?>" spellcheck="false"
                                                                  data-message-template><?= ViewEscape::escape(ChatMessageChoices::DEFAULT_TEMPLATE) ?></textarea>
                                                        <?php // Each button writes its name at the cursor.?>
                                                        <div class="settings-tools" role="group" aria-label="Insert a value">
                                                            <?php foreach ($event['names'] as $valueName): ?>
                                                                <button type="button" class="btn btn--ghost btn--sm" data-action="notifications.insert-name"
                                                                        data-name="<?= ViewEscape::escape($valueName) ?>"><code>{<?= ViewEscape::name($valueName) ?>}</code></button>
                                                            <?php endforeach; ?>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </details>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="modal-form-section" data-target-kind="<?= ViewEscape::escape(WebhookTargetModule::KIND) ?>">Paths</div>
                    <div class="field modal-form-row modal-form-row--full" data-target-kind="<?= ViewEscape::escape(WebhookTargetModule::KIND) ?>">
                        <div class="modal-form-key">
                            <span class="modal-form-label">Path Rules</span>
                            <p class="modal-form-desc">Paths in each event are rewritten for the receiver, after the <?= OptionName::html('Client Path Translation') ?> section of the <?= OptionName::html(SettingsPath::MediaTable->value) ?> page.</p>
                        </div>
                        <div class="modal-form-control">
                            <div class="path-mapping-columns"><span>The receiver's path</span><span></span><span>Tabularr's path</span></div>
                            <div id="nt-path-mappings" class="path-mapping-rows"></div>
                            <div class="settings-tools">
                                <button type="button" class="btn btn--ghost btn--sm" data-action="notifications.add-path-rule">
                                    <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> Add Rule
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal-footer modal-footer--split">
            <button type="button" id="nt-back" class="btn btn--ghost" data-action="notifications.picker-back" hidden>
                <i class="<?= Icon::Back->classes() ?>"></i> Back
            </button>
            <button type="button" id="nt-test" class="btn btn--ghost" data-action="notifications.test-target" hidden>
                <i class="<?= Icon::SendTest->classes() ?>" aria-hidden="true"></i> Send Test
            </button>
            <div class="modal-footer__actions">
                <?= InlineStatus::html('', attributes: ['id' => 'nt-status', 'role' => 'status', 'aria-live' => 'polite'], tag: 'span') ?>
                <button type="button" class="btn btn--ghost" data-action="notifications.close-target">Cancel</button>
                <button type="button" id="nt-save" class="btn btn--primary" data-action="notifications.save-target" hidden>
                    <i class="<?= Icon::Save->classes() ?>" aria-hidden="true"></i> Save
                </button>
            </div>
        </div>
    </div>
</div><?php // /#notification-target-modal
