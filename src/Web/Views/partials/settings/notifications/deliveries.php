<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationTarget;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\ViewEscape;

/**
 * One target's newest deliveries, the body of the Deliveries dialog on the Notifications page.
 *
 * A row is one event sent to the target: when it was raised, its type, where it stands, the
 * receiver's last status, how long the last attempt took, and the last error. A delivery
 * waiting for a retry names its next attempt.
 *
 * Variables injected by NotificationController::deliveries():
 * @var NotificationTarget|null $target
 * @var list<NotificationDelivery> $deliveries newest first
 * @var string $error
 */

$target = ($target ?? null) instanceof NotificationTarget ? $target : null;
/** @var list<NotificationDelivery> $deliveries */
$deliveries = is_array($deliveries ?? null) ? $deliveries : [];
$error = Cast::toString($error ?? '');
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;
$when = static fn(?string $value): string => $dateFormatter !== null ? $dateFormatter->eventHtml($value) : ViewEscape::escape($value ?? '—');
?>
<?php if ($error !== ''): ?>
    <?= Callout::open(CalloutTone::Danger, Icon::StatusError, small: true, attributes: ['role' => 'alert']) ?>
        <span><?= OptionName::marked($error) ?></span>
    <?= Callout::close() ?>
<?php endif; ?>
<?php if ($target !== null): ?>
    <p class="modal-description" data-notification-deliveries-name="<?= ViewEscape::escape($target->name) ?>">The newest events sent to <?= ViewEscape::name($target->name) ?>.</p>
    <?php if ($deliveries === []): ?>
        <p class="data-table-caption">Nothing sent yet. Each event this target receives is listed here.</p>
    <?php else: ?>
        <div class="data-table-stack">
        <table class="data-table data-table--stack">
            <thead>
            <tr>
                <th class="data-table__fit">Raised</th>
                <th class="data-table__fit">Event</th>
                <th class="data-table__fit">State</th>
                <th class="data-table__fit">Status</th>
                <th class="data-table__fit">Duration</th>
                <th>Detail</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($deliveries as $delivery): ?>
                <?php
                $type = NotificationEventType::tryFrom($delivery->eventKind);
                $detail = array_values(array_filter([
                    $delivery->lastError ?? '',
                    $delivery->state->isOpen() && $delivery->attempts > 0 ? CountFormatter::withNoun($delivery->attempts, 'attempt', 'attempts') . ' so far' : '',
                ], static fn(string $part): bool => $part !== ''));
                ?>
                <tr class="notifications-delivery" data-state="<?= ViewEscape::escape($delivery->state->value) ?>">
                    <td class="data-table__fit data-table__muted" data-label="Raised"><?= $when($delivery->createdAt) ?></td>
                    <td class="data-table__fit data-table__main"><?= ViewEscape::escape($type === null ? $delivery->eventKind : ($type->optionName() ?? 'Test')) ?></td>
                    <td class="data-table__fit data-table__end">
                        <span class="data-table__line"><span class="notifications-state"><?= StateDot::html(StateDotTone::forNotificationDelivery($delivery->state)) ?><?= ViewEscape::escape($delivery->state->label()) ?></span></span>
                        <?php if ($delivery->state->isOpen() && $delivery->nextAttemptAt !== null): ?>
                            <span class="data-table__line data-table__muted">Next <?= $when($delivery->nextAttemptAt) ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="data-table__fit<?= $delivery->lastStatus === null ? ' data-table__blank' : '' ?>" data-label="Status"><?= $delivery->lastStatus !== null ? ViewEscape::escape($delivery->lastStatus) : '<span class="data-table__none">—</span>' ?></td>
                    <td class="data-table__fit<?= $delivery->durationMs === null ? ' data-table__blank' : '' ?>" data-label="Duration"><?= $delivery->durationMs !== null ? ViewEscape::escape(CountFormatter::format($delivery->durationMs) . ' ms') : '<span class="data-table__none">—</span>' ?></td>
                    <td class="data-table__whole<?= $detail === [] ? ' data-table__blank' : '' ?>" data-label="Detail">
                        <?php if ($detail === []): ?>
                            <span class="data-table__none">—</span>
                        <?php else: ?>
                            <?php foreach ($detail as $line): ?>
                                <div><?= ViewEscape::escape($line) ?></div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
<?php endif; ?>
