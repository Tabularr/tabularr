<?php
declare(strict_types=1);
use App\Core\Utils\DateFormatter;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\TaskFileCard;
use App\Web\Presenters\ViewEscape;

/**
 * The card a click on a file's status chip opens in the media table: the task, when its run
 * ended, and what it did to this file, from the run's own result, with Open the Task Log at its
 * foot for troubleshooting. app/row-status places it at the chip.
 *
 * @var TaskFileCard|null $card the card, or null when the run is no longer in the task history
 * @var DateFormatter|null $dateFormatter
 */
$card = ($card ?? null) instanceof TaskFileCard ? $card : null;
$cardDates = ($dateFormatter ?? null) instanceof DateFormatter ? $dateFormatter : null;
?>
<?php if ($card === null): ?>
    <div class="task-outcome" role="dialog" aria-label="What the task did">
        <p class="task-outcome__said">This run is no longer in the task history, so what it did to this file cannot be shown.</p>
    </div>
<?php return; endif; ?>
<div class="task-outcome" role="dialog" aria-label="What <?= ViewEscape::escape($card->taskName) ?> did to this file">
    <div class="task-outcome__head">
        <span class="task-outcome__lane"<?= $card->laneState !== '' ? ' data-lane-state="' . ViewEscape::escape($card->laneState) . '"' : '' ?> aria-hidden="true"><i class="<?= ViewEscape::escape($card->taskIcon) ?>"></i></span>
        <span class="task-outcome__name"><?= ViewEscape::name($card->taskName) ?></span>
    </div>
    <p class="task-outcome__when">
        <?php if ($card->runState === 'running'): ?>
            The run is still going.
        <?php elseif ($card->runState === 'waiting'): ?>
            The run waits to start.
        <?php else: ?>
            The run ended <?= $cardDates !== null ? $cardDates->eventHtml($card->endedAt) : ViewEscape::escape((string) $card->endedAt) ?>.
        <?php endif; ?>
    </p>
    <p class="task-outcome__said"><?= ViewEscape::escape($card->said) ?></p>
    <?php if ($card->reason !== ''): ?>
        <p class="task-outcome__reason"><?= OptionName::marked($card->reason) ?></p>
    <?php endif; ?>
    <?php if ($card->oldName !== '' || $card->details !== []): ?>
        <dl class="task-outcome__facts">
            <?php if ($card->oldName !== ''): ?>
                <dt>Old Name</dt>
                <dd class="task-outcome__name-value"><?= ViewEscape::name($card->oldName) ?></dd>
                <dt>New Name</dt>
                <dd class="task-outcome__name-value"><?= ViewEscape::name($card->newName) ?></dd>
            <?php endif; ?>
            <?php foreach ($card->details as $detail): ?>
                <?php if ($detail->kind === FileReportDetail::TAGS): ?>
                    <dt><?= ViewEscape::escape($detail->label) ?></dt>
                    <dd class="task-outcome__tags">
                        <?php foreach ($detail->items as $item): ?>
                            <?= Badge::html($item['text'], BadgeTone::forReportTag($detail->tone), wrap: true, attributes: $item['title'] !== '' ? ['data-tooltip' => $item['title']] : []) ?>
                        <?php endforeach; ?>
                    </dd>
                <?php else: ?>
                    <dd class="task-outcome__text"><?= ViewEscape::escape($detail->text) ?></dd>
                <?php endif; ?>
            <?php endforeach; ?>
        </dl>
    <?php endif; ?>
    <div class="task-outcome__foot">
        <button type="button" class="btn btn--link" data-task-file-card-log>Open the Task Log</button>
    </div>
</div>
