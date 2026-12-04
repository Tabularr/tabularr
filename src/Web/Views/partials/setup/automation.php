<?php
declare(strict_types=1);

use App\Core\Utils\Json;
use App\Core\Utils\ListWords;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Logo;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\SetupSchedules;
use App\Web\Setup\SetupStep;
use App\Web\Setup\SetupTriggers;

/**
 * Automation, step 5: the schedules as rows with their control on the right, then Tabularr Address
 * with its check, and a card per connected Sonarr, Radarr, Lidarr, and Bazarr showing what Setup
 * adds in it. Save posts to `/setup/automation/save`, and nothing is written before it.
 *
 * Save writes each checked app's webhook in a background job of its own, and the lines above the
 * cards, `automation-webhooks.php`, say what each job did as it ends, or what the last save did.
 *
 * Bazarr holds one webhook address, so its card names an address there that is not Tabularr's,
 * and checking the card asks whether to replace it. `app/setup-automation` posts the yes as
 * `trigger_replace[]`. Bazarr sends no test message to an address it has not saved, so Check
 * leaves it out.
 *
 * @var SetupStep $step
 * @var bool $firstRun
 * @var array{schedules: array<string, mixed>, triggers: array<string, mixed>, webhookRun: \App\Web\Setup\SetupWebhookRun|null} $automation
 */
/** @var array{timezone: string, libraryScan: array{value: string, time: string, options: array<string, string>, timed: bool}, watch: array{on: bool, paths: int, watched: int, libraries: int, onShares: int, shareNote: string, supported: bool, reason: string}, recentChanges: array{value: string, options: array<string, string>}, backups: array{value: string, options: array<string, string>}, backupsKept: int, updates: bool} $schedules */
$schedules = $automation['schedules'];
/** @var array{address: string, stored: string, apps: list<array{id: string, name: string, type: string, logo: string, trigger: int, triggerUid: string, triggerName: string, task: string, linked: bool, set: bool, unread: bool, address: string, checked: bool, events: list<string>, uncheckedEvent: string, subtitles: bool, elsewhere: string}>, split: bool} $triggers */
$triggers = $automation['triggers'];
$apps = $triggers['apps'];
// Check asks the media managers alone, because Bazarr sends no test message to an address it has not saved.
$checked = array_values(array_filter($apps, static fn(array $app): bool => !$app['subtitles']));
$subtitleApps = array_values(array_filter($apps, static fn(array $app): bool => $app['subtitles']));
$appList = ListWords::joined(array_map(static fn(array $app): string => $app['name'], $checked));
$allApps = ListWords::joined(array_map(static fn(array $app): string => $app['name'], $apps));
$subtitleList = ListWords::joined(array_map(static fn(array $app): string => $app['name'], $subtitleApps));
// The verb the named apps take: one app tells, two or more tell.
$one = count($checked) === 1;
// The step shows values the settings do not hold yet: an address taken from this browser, or a
// trigger checked on a first run that is not set up. An empty baseline makes them unsaved.
$addressProposed = $triggers['stored'] === '' && $triggers['address'] !== '';
$proposed = $addressProposed
    || array_filter($apps, static fn(array $app): bool => $app['checked'] && !$app['set']) !== [];
// Each proposed value is marked, so leaving the step any way but Save leaves it out of what it
// posts, the save keeps what the settings hold, and the browser's address waits for Save.
$proposal = ' data-setup-proposal';
$watch = $schedules['watch'];
$scan = $schedules['libraryScan'];
$addressBlank = $triggers['address'] === '';
// Off takes no time, and neither does a stored cadence of minutes or hours.
$untimed = static fn(string $value): bool => $value === SetupSchedules::OFF || ($value === SetupSchedules::KEEP && !$scan['timed']);
?>
<form class="setup-stack setup-stack--loose" data-setup-form data-setup-automation data-save-url="/setup/automation/save"<?= $proposed ? ' data-setup-baseline=""' : '' ?>>
    <div class="setup-step-head">
        <div class="setup-step-head__text">
            <span class="setup-step-head__count"><?= ViewEscape::escape($step->countLine()) ?></span>
            <h2><?= ViewEscape::escape($step->question()) ?></h2>
            <p><?= $step->stepLeadHtml() ?></p>
        </div>
    </div>

    <section class="setup-section">
        <h3 class="setup-section__title">Schedules</h3>
        <div class="card setup-rows">
            <div class="setup-row">
                <div class="setup-row__key">
                    <span class="setup-row__label" id="setup-library-scan-label">Library Scan</span>
                    <span class="setup-row__desc">Finds new and changed files in every library. Times follow <?= ViewEscape::escape($schedules['timezone']) ?>, the <?= OptionName::html('Timezone') ?> setting on <?= AppLink::html(SettingsDestination::General, 'general.timezone') ?>.</span>
                </div>
                <div class="setup-row__value">
                    <div class="segmented-control segmented-control--sm" role="radiogroup" aria-labelledby="setup-library-scan-label">
                        <?php foreach ($scan['options'] as $value => $label): ?>
                            <input type="radio" class="segmented-control__input" id="setup-library-scan-<?= ViewEscape::escape($value) ?>" name="library_scan" value="<?= ViewEscape::escape($value) ?>"<?= $value === $scan['value'] ? ' checked' : '' ?><?= $untimed($value) ? ' data-setup-untimed' : '' ?>>
                            <label class="segmented-control__item" for="setup-library-scan-<?= ViewEscape::escape($value) ?>"><?= ViewEscape::escape($label) ?></label>
                        <?php endforeach; ?>
                    </div>
                    <input type="time" class="control setup-time" name="library_scan_time" value="<?= ViewEscape::escape($scan['time']) ?>" aria-label="Library Scan time"<?= $untimed($scan['value']) ? ' disabled' : '' ?> data-setup-scan-time>
                </div>
            </div>
            <div class="setup-row">
                <div class="setup-row__key">
                    <span class="setup-row__label" id="setup-watch-label">Watch Library Folders</span>
                    <span class="setup-row__desc">
                        <?php if (!$watch['supported']): ?>
                            Tabularr cannot watch folders on this system<?= $watch['reason'] === '' ? '' : ': ' . ViewEscape::escape(rtrim($watch['reason'], '.')) ?>.
                        <?php elseif ($watch['paths'] === 0): ?>
                            Starts a scan of a title folder when something under it changes. No library has a folder yet.
                        <?php else: ?>
                            Starts a scan of a title folder when something under it changes.
                            <?php if ($watch['onShares'] > 0): ?>
                                <?= ViewEscape::escape($watch['shareNote']) ?> <?= ViewEscape::escape((string) $watch['onShares']) ?> of your <?= ViewEscape::escape((string) $watch['libraries']) ?> <?= $watch['libraries'] === 1 ? 'library has' : 'libraries have' ?> a folder on one, so keep <?= OptionName::html('Library Scan') ?> and <?= OptionName::html('Get Recent Changes from Managers and Servers') ?> on.
                            <?php endif; ?>
                            <?php if (!$watch['on'] && $watch['watched'] > 0): ?>
                                Monitoring is on for <?= ViewEscape::escape((string) $watch['watched']) ?> of <?= ViewEscape::escape((string) $watch['paths']) ?> folders now.
                            <?php endif; ?>
                        <?php endif; ?>
                    </span>
                </div>
                <div class="setup-row__value">
                    <?php $watchInput = ['name' => 'watch_folders', 'value' => '1', 'aria-labelledby' => 'setup-watch-label']; ?>
                    <?php if ($watch['paths'] === 0 || !$watch['supported']) { $watchInput['disabled'] = true; } ?>
                    <?php // A system that cannot watch shows the switch off, since nothing is watched.?>
                    <?= ToggleSwitch::html($watch['on'] && $watch['supported'], $watchInput, small: true) ?>
                </div>
            </div>
            <?php foreach ([['recent_changes', 'Get Recent Changes from Managers and Servers', 'Asks your apps what changed since the last run, so a new episode shows up before the next Library Scan.', $schedules['recentChanges']], ['backups', 'Back Up Database', $schedules['backupsKept'] > 0 ? 'Copies the database to the backups folder and deletes every copy but the newest ' . $schedules['backupsKept'] . '.' : 'Copies the database to the backups folder and keeps every copy.', $schedules['backups']]] as [$field, $label, $desc, $row]): ?>
                <div class="setup-row">
                    <div class="setup-row__key">
                        <span class="setup-row__label"><?= ViewEscape::escape($label) ?></span>
                        <span class="setup-row__desc"><?= ViewEscape::escape($desc) ?></span>
                    </div>
                    <div class="setup-row__value">
                        <div class="dynamic-combobox setup-select" id="setup-<?= ViewEscape::escape($field) ?>"
                             data-combo="<?= ViewEscape::jsonAttribute([
                                 'name' => $field,
                                 'value' => $row['value'],
                                 'ariaLabel' => $label,
                                 'options' => array_map(static fn(string $value, string $optionLabel): array => ['value' => $value, 'label' => $optionLabel], array_map(strval(...), array_keys($row['options'])), array_values($row['options'])),
                             ]) ?>"></div>
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="setup-row">
                <div class="setup-row__key">
                    <span class="setup-row__label" id="setup-updates-label">Check for Updates</span>
                    <span class="setup-row__desc">Asks the release feed once a day for a new release and shows it in the sidebar. The request says nothing about this install, and nothing installs by itself.</span>
                </div>
                <div class="setup-row__value">
                    <?= ToggleSwitch::html($schedules['updates'], ['name' => 'update_check', 'value' => '1', 'aria-labelledby' => 'setup-updates-label'], small: true) ?>
                </div>
            </div>
        </div>
    </section>

    <?php // With no connection there is nothing a trigger could come from, so the section is left out.
    // A save that posts no Tabularr Address keeps the stored one.?>
    <?php if ($apps !== []): ?>
    <section class="setup-section">
        <h3 class="setup-section__title">Triggers</h3>
            <?php if ($subtitleApps === []): ?>
                <p class="setup-section__desc">Saving this step adds a webhook named <?= ViewEscape::escape(SetupTriggers::WEBHOOK_NAME) ?> in each app checked below, and creates the token and trigger it calls in Tabularr. Each app then tells Tabularr each time it imports, upgrades, or renames a file, and Tabularr scans that file. Uncheck an app to leave it as it is.</p>
            <?php else: ?>
                <p class="setup-section__desc"><?php if ($checked !== []): ?>Saving this step adds a webhook named <?= ViewEscape::escape(SetupTriggers::WEBHOOK_NAME) ?> <?= $one ? 'in ' . ViewEscape::escape($appList) . ' when it is checked below' : 'in each of ' . ViewEscape::escape($appList) . ' that is checked below' ?>, and creates the token and trigger it calls in Tabularr. <?= $one ? ViewEscape::escape($appList) . ' then tells' : 'Each of them then tells' ?> Tabularr each time it imports, upgrades, or renames a file, and Tabularr scans that file. <?php endif; ?>Saving sets the webhook of <?= ViewEscape::escape($subtitleList) ?> when it is checked, so it tells Tabularr each time it downloads a subtitle, and the subtitle shows on the <?= OptionName::html('New Subtitles') ?> page. Uncheck an app to leave it as it is.</p>
            <?php endif; ?>
        <div class="card card--sm setup-address<?= $triggers['split'] ? ' is-split' : '' ?>" data-setup-address>
            <input type="hidden" name="split_addresses" value="<?= $triggers['split'] ? '1' : '0' ?>" data-setup-split>
            <?php foreach ($apps as $app): ?>
                <input type="hidden" name="app_ids[]" value="<?= ViewEscape::escape($app['id']) ?>">
                <?php if ($app['set']): ?>
                    <input type="hidden" name="trigger_set[]" value="<?= ViewEscape::escape($app['id']) ?>">
                <?php endif; ?>
            <?php endforeach; ?>
            <div class="setup-address__label">
                <label for="setup-app-address">Tabularr Address</label>
                <?php if (count($apps) > 1): ?>
                    <button type="button" class="btn btn--link btn--sm" data-action="setup.split-address" data-split-label="Use a Different Address for Each App" data-join-label="Use One Address for All"><?= $triggers['split'] ? 'Use One Address for All' : 'Use a Different Address for Each App' ?></button>
                <?php endif; ?>
            </div>
            <div class="setup-address__row">
                <input type="url" class="control control--mono" id="setup-app-address" name="app_address" value="<?= ViewEscape::escape($triggers['address']) ?>" placeholder="http://192.168.1.10:7676" autocomplete="off" spellcheck="false" data-setup-app-address<?= $addressProposed ? $proposal : '' ?>>
                <?php if ($checked !== []): ?>
                    <button type="button" class="btn btn--secondary" hx-post="/setup/automation/check" hx-include="closest form" hx-target="[data-setup-checks]" hx-swap="innerHTML" data-setup-check<?= $addressBlank ? ' disabled' : '' ?>><?= Icon::SetupAddressCheck->html() ?> Check from <?= ViewEscape::escape($appList) ?></button>
                <?php endif; ?>
            </div>
            <?php foreach ($apps as $app): ?>
                <div class="setup-address__app">
                    <?= Logo::html($app['logo'], class: 'kind-picker-logo') ?>
                    <label class="setup-address__name" for="setup-app-address-<?= ViewEscape::escape($app['id']) ?>"><?= ViewEscape::escape($app['name']) ?></label>
                    <input type="url" class="control control--mono" id="setup-app-address-<?= ViewEscape::escape($app['id']) ?>" name="app_address_for[<?= ViewEscape::escape($app['id']) ?>]" value="<?= ViewEscape::escape($app['address']) ?>" autocomplete="off" spellcheck="false" data-setup-app-address-for="<?= ViewEscape::escape($app['id']) ?>"<?= $addressProposed && !$app['linked'] ? $proposal : '' ?>>
                    <?php if (!$app['subtitles']): ?>
                    <button type="button" class="btn btn--secondary" hx-post="/setup/automation/check" hx-include="closest form" hx-vals='<?= ViewEscape::escape(Json::encodeValue(['check_only' => $app['id']]) ?? '') ?>' hx-target="[data-setup-checks]" hx-swap="innerHTML"><?= Icon::SetupAddressCheck->html() ?> Check</button>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <div class="setup-address__help--one"><p class="field-help"><?= match (true) {
                $apps === [] => 'The address at which your apps call Tabularr. The links that Tabularr sends out start with it too.',
                $checked === [] => 'The address at which ' . ViewEscape::escape($allApps) . (count($apps) === 1 ? ' calls' : ' call') . ' Tabularr. The links that Tabularr sends out start with it too.',
                default => 'The address at which ' . ViewEscape::escape($allApps) . (count($apps) === 1 ? ' calls' : ' call') . ' Tabularr. The links that Tabularr sends out start with it too. Check asks ' . ($subtitleApps === [] ? 'each app' : ($one ? ViewEscape::escape($appList) : 'each of ' . ViewEscape::escape($appList))) . ' to send Tabularr a test message, the way its own Test button does, and changes nothing there.'
                    . ($subtitleApps !== [] ? ' ' . ViewEscape::escape($subtitleList) . ' sends no test message to an address it has not saved, so Check leaves it out.' : ''),
            } ?></p></div>
            <div class="setup-address__help--split"><p class="field-help">Each app calls its own address, for apps that reach Tabularr by different routes, such as Radarr in a Docker network. Tabularr's own links keep using <?= OptionName::html('Tabularr Address') ?>.</p></div>
            <div class="setup-checks" data-setup-checks aria-live="polite"></div>
        </div>
        <?php $webhookRun = $automation['webhookRun'] ?? null; include __DIR__ . '/automation-webhooks.php'; ?>
        <?php if ($apps !== []): ?>
            <div class="setup-options">
                <?php foreach ($apps as $index => $app): ?>
                    <?php $base = $app['address'] !== '' ? $app['address'] : 'http://…'; ?>
                    <label class="choice-card choice-card--with-desc choice-card--roomy setup-option">
                        <input type="checkbox" name="trigger[]" value="<?= ViewEscape::escape($app['id']) ?>"<?= $app['checked'] ? ' checked' : '' ?><?= $addressBlank || $app['unread'] ? ' disabled' : '' ?><?= $app['unread'] ? '' : ' data-setup-trigger' ?><?= $app['checked'] && !$app['set'] ? ' data-setup-proposal' : '' ?><?= $app['elsewhere'] !== '' ? ' data-setup-replaces="' . ViewEscape::escape($app['elsewhere']) . '" data-setup-app-name="' . ViewEscape::escape($app['name']) . '"' : '' ?>>
                        <?php if ($app['elsewhere'] !== ''): ?>
                            <?php // Enabled only after the person answers Replace in the question checking the card asks.?>
                            <input type="hidden" name="trigger_replace[]" value="<?= ViewEscape::escape($app['id']) ?>" disabled data-setup-replace="<?= ViewEscape::escape($app['id']) ?>">
                        <?php endif; ?>
                        <span class="choice-card__body setup-option__body">
                            <?= Logo::html($app['logo'], class: 'kind-picker-logo') ?>
                            <span class="setup-option__text">
                                <span class="choice-card__title"><?= ViewEscape::escape($app['name']) ?></span>
                                <span class="choice-card__desc"><?= $app['subtitles']
                                    ? 'Sets the webhook of ' . ViewEscape::escape($app['name']) . ', so each subtitle it downloads shows on the New Subtitles page and is scanned as soon as ' . ViewEscape::escape($app['name']) . ' wrote it.'
                                    : 'Adds a webhook in ' . ViewEscape::escape($app['name']) . ', so each file it imports, upgrades, or renames is scanned as soon as it is done with it.' ?><?= match (true) {
                                    $app['unread'] => ' ' . ViewEscape::escape($app['name']) . ' did not answer, so Save leaves its trigger and webhook alone. Open this step again once it answers.',
                                    $app['elsewhere'] !== '' => ' Its webhook calls ' . ViewEscape::escape($app['elsewhere']) . ' now, which is not Tabularr, and checking this asks before Save replaces that address.',
                                    $app['set'] => ' Its trigger is set up, and Save writes it again only when its address changed or its token no longer works. Unchecked, Save turns the trigger off and leaves the webhook in ' . ViewEscape::escape($app['name']) . '.',
                                    $app['linked'] => ' Its trigger is off, and Save turns it on.',
                                    $app['trigger'] > 0 && $app['subtitles'] => ' The webhook of ' . ViewEscape::escape($app['name']) . ' does not call the trigger ' . ViewEscape::escape($app['triggerName']) . '. Checked, Save gives that trigger a new token, so whatever sends its old one is refused.',
                                    $app['trigger'] > 0 => ' ' . ViewEscape::escape($app['name']) . ' holds no webhook named ' . ViewEscape::escape(SetupTriggers::WEBHOOK_NAME) . ' that calls the trigger ' . ViewEscape::escape($app['triggerName']) . '. Checked, Save gives that trigger a new token, so whatever sends its old one is refused.',
                                    default => '',
                                } ?></span>
                            </span>
                        </span>
                    </label>
                    <details class="setup-adds"<?= $index === 0 ? ' open' : '' ?>>
                        <summary>What Setup Adds in <?= ViewEscape::escape($app['name']) ?></summary>
                        <dl class="setup-adds__list">
                            <?php if ($app['subtitles']): ?>
                            <dt>Setting</dt>
                            <dd>The webhook in the settings of <?= ViewEscape::escape($app['name']) ?>, turned on</dd>
                            <?php else: ?>
                            <dt>Connection</dt>
                            <dd>Webhook, named <?= ViewEscape::escape(SetupTriggers::WEBHOOK_NAME) ?></dd>
                            <?php endif; ?>
                            <dt>URL</dt>
                            <dd><code data-setup-url-base="<?= ViewEscape::escape($app['id']) ?>"><?= ViewEscape::escape($base) ?></code><code>/hooks/triggers/<?= $app['triggerUid'] !== '' ? ViewEscape::escape($app['triggerUid']) : '<var>ID</var>' ?>/<?= ViewEscape::escape(SetupTriggers::urlNameFor($app['triggerName'])) ?></code><?= $app['triggerUid'] !== '' ? '' : ', where ID is the new trigger\'s own ID' ?></dd>
                            <dt>Token</dt>
                            <?php if ($app['subtitles']): ?>
                            <dd>A new API token as the password, with the username token, which <?= ViewEscape::escape($app['name']) ?> sends in the request's Authorization header, never in the URL</dd>
                            <dt>Task</dt>
                            <dd><?= OptionName::html($app['task']) ?> on each subtitle it downloads</dd>
                            <?php else: ?>
                            <dd>A new API token in the request's Authorization header, never in the URL</dd>
                            <dt>Task</dt>
                            <dd><?= OptionName::html($app['task']) ?> on each file it hands over</dd>
                            <dt>Checked events</dt>
                            <dd><?= ViewEscape::escape(implode(', ', $app['events'])) ?></dd>
                            <dt>Left unchecked</dt>
                            <dd><?= $app['uncheckedEvent'] !== '' ? ViewEscape::escape($app['uncheckedEvent']) . ', and every other event' : 'Every other event' ?></dd>
                            <?php endif; ?>
                        </dl>
                    </details>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php include __DIR__ . '/later.php'; ?>
</form>
