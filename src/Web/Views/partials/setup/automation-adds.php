<?php
declare(strict_types=1);

use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\SetupTriggers;

/**
 * What Setup adds in one app: its webhook, the trigger's URL, the token, and the task. Before a save
 * made the app's trigger, the URL names the trigger's ID with a placeholder, so the list asks to be
 * drawn again each time a webhook job ends, which `app/mercure` tells it with
 * `setup-webhooks-updated`, and then shows the saved trigger's own URL.
 *
 * @var array{id: string, name: string, triggerUid: string, triggerName: string, task: string, address: string, events: list<string>, uncheckedEvent: string, subtitles: bool} $app
 */
$base = $app['address'] !== '' ? $app['address'] : 'http://…';
$waits = $app['triggerUid'] === '';
?>
<dl id="setup-adds-<?= ViewEscape::escape($app['id']) ?>" class="setup-adds__list"<?= $waits ? ' hx-get="/setup/automation/adds?app=' . ViewEscape::escape(rawurlencode($app['id'])) . '" hx-target="this" hx-disinherit="hx-target" hx-trigger="setup-webhooks-updated from:body, live-updates-opened from:body" hx-swap="outerHTML" data-live-morph' : '' ?>>
    <?php if ($app['subtitles']): ?>
    <dt>Setting</dt>
    <dd>The webhook in the settings of <?= ViewEscape::name($app['name']) ?>, turned on</dd>
    <?php else: ?>
    <dt>Connection</dt>
    <dd>Webhook, named <?= ViewEscape::escape(SetupTriggers::WEBHOOK_NAME) ?></dd>
    <?php endif; ?>
    <dt>URL</dt>
    <dd><code data-setup-url-base="<?= ViewEscape::escape($app['id']) ?>"><?= ViewEscape::escape($base) ?></code><code>/hooks/triggers/<?= $waits ? '<var>ID</var>' : ViewEscape::escape($app['triggerUid']) ?>/<?= ViewEscape::escape(SetupTriggers::urlNameFor($app['triggerName'])) ?></code><?= $waits ? ', where ID is the new trigger\'s own ID' : '' ?></dd>
    <dt>Token</dt>
    <?php if ($app['subtitles']): ?>
    <dd>A new API token as the password, with the username token, which <?= ViewEscape::name($app['name']) ?> sends in the request's Authorization header, never in the URL</dd>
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
