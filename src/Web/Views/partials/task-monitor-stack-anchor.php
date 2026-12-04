<?php
declare(strict_types=1);

/**
 * The anchor a modal opened over another renders into, such as a file's log over the task
 * monitor or a run's log over the folder history.
 *
 * It sits beside the monitor in the layout rather than inside it, task-monitor.css stacks
 * what lands here above every modal, and app/stacked-modal closes it on Escape alone. No
 * variables are injected.
 */
?>
<div id="task-monitor-stack-anchor" class="task-monitor-stack"></div>
