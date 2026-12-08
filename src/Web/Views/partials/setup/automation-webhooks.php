<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\SetupWebhookJob;
use App\Web\Setup\SetupWebhookJobs;
use App\Web\Setup\SetupWebhookRun;

/**
 * What the last save of the Automation step did in each app: a line for each app whose webhook
 * Setup wrote, as its background job ended, or a line that says Tabularr still asks it. The step
 * draws it again each time a job ends, which `app/mercure` tells it with `setup-webhooks-updated`,
 * so a person who stays sees each result as it comes, and one who comes back sees them all.
 *
 * Its attributes say where the run stands for the step's commit, which waits on them after a
 * save that started the jobs: `data-setup-webhook-state` is running, done, failed, or none, with
 * the apps a running run still asks, the lines of the apps that failed, and the seconds until the
 * last running job reads as failed for running too long, when the step reads the block once more.
 *
 * @var SetupWebhookRun|null $webhookRun The last save's run, or null when there is none to show.
 * @var int|null $now The time the block is drawn at, the clock's time when not given.
 */
$webhookRun = ($webhookRun ?? null) instanceof SetupWebhookRun ? $webhookRun : null;
$now = $now ?? time();
$running = $webhookRun === null ? [] : array_values(array_filter($webhookRun->jobs, static fn(SetupWebhookJob $job): bool => $job->isRunning()));
$failed = $webhookRun === null ? [] : array_values(array_filter($webhookRun->jobs, static fn(SetupWebhookJob $job): bool => $job->needsAction()));
$state = match (true) {
    $webhookRun === null => 'none',
    $running !== []      => 'running',
    $failed !== []       => 'failed',
    default              => 'done',
};
$waits = array_map(static fn(SetupWebhookJob $job): string => $job->name, $running);
$seconds = $webhookRun === null ? 0 : SetupWebhookJobs::secondsUntilSettled($webhookRun, $now);
$failedLines = implode(' ', array_map(static fn(SetupWebhookJob $job): string => $job->line, $failed));
?>
<div id="setup-webhook-results" class="setup-checks" data-setup-webhook-results data-setup-webhook-state="<?= ViewEscape::escape($state) ?>"<?php if ($running !== []): ?> data-setup-webhook-waits="<?= ViewEscape::jsonAttribute($waits) ?>" data-setup-webhook-seconds="<?= (int) $seconds ?>"<?php endif; ?><?php if ($failed !== []): ?> data-setup-webhook-failed="<?= ViewEscape::escape($failedLines) ?>"<?php endif; ?> hx-get="/setup/automation/webhooks" hx-target="this" hx-disinherit="hx-target" hx-trigger="setup-webhooks-updated from:body, live-updates-opened from:body" hx-swap="outerHTML" data-live-morph aria-live="polite"><?php if ($webhookRun !== null): ?>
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
