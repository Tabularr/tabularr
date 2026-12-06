<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\SetupWebhookJob;
use App\Web\Setup\SetupWebhookRun;

/**
 * What the last save of the Automation step did in each app: a line for each app whose webhook
 * Setup wrote, as its background job ended, or a line that says Tabularr still asks it. The step
 * draws it again each time a job ends, which `app/mercure` tells it with `setup-webhooks-updated`,
 * so a person who stays sees each result as it comes, and one who comes back sees them all.
 *
 * @var SetupWebhookRun|null $webhookRun The last save's run, or null when there is none to show.
 */
$webhookRun = ($webhookRun ?? null) instanceof SetupWebhookRun ? $webhookRun : null;
?>
<div class="setup-checks" data-setup-webhook-results hx-get="/setup/automation/webhooks" hx-trigger="setup-webhooks-updated from:body, live-updates-opened from:body" hx-swap="outerHTML" aria-live="polite"><?php if ($webhookRun !== null): ?>
    <?php foreach ($webhookRun->jobs as $job): ?>
        <?php $name = ViewEscape::escape($job->name); ?>
        <?php if ($job->isRunning()): ?>
            <span class="setup-checks__wait"><?= Spinner::html() ?> <span>Tabularr is asking <?= $name ?> to save its webhook. An app that sends Tabularr a test message first can take up to a minute to answer, and leaving this page does not stop it.</span></span>
        <?php elseif ($job->state === SetupWebhookJob::UNCHANGED): ?>
            <span class="setup-checks__ok"><?= Icon::StatusSuccess->html() ?> <span><?= $name ?> already calls its trigger at <?= ViewEscape::escape($job->address) ?>, so Tabularr changed nothing there.</span></span>
        <?php elseif ($job->state === SetupWebhookJob::DONE): ?>
            <span class="setup-checks__ok"><?= Icon::StatusSuccess->html() ?> <span><?= ViewEscape::escape($job->line) ?></span></span>
        <?php else: ?>
            <span class="setup-checks__bad"><?= Icon::StatusFailed->html() ?> <span><?= ViewEscape::escape($job->line) ?></span></span>
        <?php endif; ?>
    <?php endforeach; ?>
<?php endif; ?></div>
