<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerReceipt;
use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\ViewEscape;

/**
 * One trigger's newest receipts, the body of the activity dialog on the Triggers page.
 *
 * A row is one request: when it arrived, the event its app named, how many paths it
 * carried, what came of it and why, and the job it queued, linked to the task monitor.
 *
 * Variables injected by TriggerController::activity():
 * @var Trigger|null $trigger
 * @var list<TriggerReceipt> $receipts newest first
 * @var string $error
 */

$trigger = ($trigger ?? null) instanceof Trigger ? $trigger : null;
/** @var list<TriggerReceipt> $receipts */
$receipts = is_array($receipts ?? null) ? $receipts : [];
$error = Cast::toString($error ?? '');
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;
?>
<?php if ($error !== ''): ?>
    <?= Callout::open(CalloutTone::Danger, Icon::StatusError, small: true, attributes: ['role' => 'alert']) ?>
        <span><?= ViewEscape::escape($error) ?></span>
    <?= Callout::close() ?>
<?php endif; ?>
<?php if ($trigger !== null): ?>
    <p class="modal-description" data-trigger-activity-name="<?= ViewEscape::escape($trigger->name) ?>">The newest requests <?= ViewEscape::name($trigger->name) ?> received.</p>
    <?php if ($receipts === []): ?>
        <p class="data-table-caption">No requests yet. Each request this trigger receives is listed here.</p>
    <?php else: ?>
        <div class="data-table-stack">
        <table class="data-table data-table--stack">
            <thead>
            <tr>
                <th class="data-table__fit">Received</th>
                <th class="data-table__fit">Outcome</th>
                <th class="data-table__fit">Event</th>
                <th class="data-table__num">Paths</th>
                <th>Detail</th>
                <th class="data-table__fit">Task</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($receipts as $receipt): ?>
                <tr class="triggers-receipt" data-outcome="<?= ViewEscape::escape($receipt->outcome->value) ?>">
                    <td class="data-table__fit data-table__muted" data-label="Received"><?= $dateFormatter !== null ? $dateFormatter->eventHtml($receipt->receivedAt) : ViewEscape::escape($receipt->receivedAt) ?></td>
                    <td class="data-table__fit data-table__main"><span class="triggers-outcome"><?= StateDot::html(StateDotTone::forTriggerOutcome($receipt->outcome)) ?><?= ViewEscape::escape($receipt->outcome->label()) ?></span></td>
                    <td class="data-table__fit<?= $receipt->event === null ? ' data-table__blank' : '' ?>" data-label="Event"><?= $receipt->event !== null ? ViewEscape::escape($receipt->event) : '<span class="data-table__none">—</span>' ?></td>
                    <td class="data-table__num<?= $receipt->pathCount > 0 ? '' : ' data-table__blank' ?>" data-label="Paths"><?= $receipt->pathCount > 0 ? ViewEscape::escape(CountFormatter::format($receipt->pathCount)) : '<span class="data-table__none">—</span>' ?></td>
                    <td class="data-table__whole<?= ($receipt->reason ?? '') === '' ? ' data-table__blank' : '' ?>" data-label="Detail"><?= ($receipt->reason ?? '') !== '' ? OptionName::marked($receipt->reason) : '<span class="data-table__none">—</span>' ?></td>
                    <td class="data-table__fit<?= $receipt->jobId === null ? ' data-table__blank' : ' data-table__end' ?>">
                        <?php if ($receipt->jobId !== null): ?>
                            <a class="reference-link" href="<?= ViewEscape::escape(AppLink::url(AppDestination::Tasks, query: ['job' => $receipt->jobId])) ?>">Open run</a>
                        <?php else: ?>
                            <span class="data-table__none">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
<?php endif; ?>
