<?php
declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\TaskOptionValues;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The list under a run option's switch on Settings → Tasks, and under Finished Output on
 * Settings → General, of every task that has the option,
 * with the value each one runs with and whether that value comes from the switch or from the
 * task. The page changes the values of the tasks that follow the switch as the switch changes,
 * through settings-task-option-values.js.
 *
 * @var string $taskDefaultKey The master run option key, such as `check_file_use`.
 * @var TaskOptionValues $optionValues
 * @var bool|null $optionValuesWide Whether the list stands under the row's text and its control, over the
 *     width of both, because the control leaves the text a column too narrow for a task's name.
 */
?>
<details class="reference-disclosure settings-row-extra<?= ($optionValuesWide ?? false) ? ' settings-row-extra--wide' : '' ?>" data-task-default="<?= ViewEscape::escape($taskDefaultKey) ?>" data-dark-values="<?= ViewEscape::escape($optionValues->darkValues()) ?>">
    <summary>Each Task's Value (<?= ViewEscape::escape(CountFormatter::format(count($optionValues->tasks))) ?>)</summary>
    <table class="data-table data-table--sm data-table--flush">
        <thead>
        <tr>
            <th>Task</th>
            <th class="data-table__fit">Value</th>
            <th class="data-table__fit">Set By</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($optionValues->tasks as $task): ?>
            <tr data-task-key="<?= ViewEscape::escape($task->key) ?>"<?= $task->followsSwitch ? ' data-follows-switch' : '' ?><?= $task->ownValue !== '' ? ' data-own-value="' . ViewEscape::escape($task->ownValue) . '"' : '' ?>>
                <th scope="row" class="data-table__fill"<?= ValueTitle::attribute($task->label) ?>><?= ViewEscape::escape($task->label) ?></th>
                <td class="data-table__fit"><?= StateDot::html($task->on ? StateDotTone::Live : StateDotTone::Muted) ?> <span data-task-option-value><?= ViewEscape::escape($task->shown()) ?></span></td>
                <td class="data-table__fit" data-task-option-source><?= ViewEscape::escape($task->followsSwitch ? 'This ' . $optionValues->control() : 'The task') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</details>
