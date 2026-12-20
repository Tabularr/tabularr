<?php

declare(strict_types=1);
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The collapsed memory chip's figure, rendered by the layout and re-rendered by
 * App\Web\Controllers\SystemMemoryController::memSummaryPartial().
 *
 * It has two callers because the reading behind it is not free on every host. The layout
 * renders whatever reading is already in hand, and this partial fetches the rest once the
 * page has painted. Taking the reading costs a PowerShell spawn on Windows, measured at
 * 1,450 ms inside the installed app on 2026-09-20.
 *
 * @var string $memSummary The formatted figure, or an em dash when there is no reading.
 * @var string $memTitle   The tooltip, which names how many processes were counted.
 * @var bool   $memLazy    Whether to ask for a fresh reading once the page has painted.
 */

$memLazy = $memLazy ?? false;
?>
<span class="mem-widget-summary"
      id="mem-summary"
    <?php if ($memLazy): ?>
        hx-get="/partials/mem-summary"
        hx-trigger="load"
        <?php /* Pinned, because htmx inherits hx-target from ancestors and the topbar sets one. */ ?>
        hx-target="this"
        hx-swap="outerHTML"
    <?php endif; ?>
      data-tooltip="<?= ViewEscape::escape($memTitle) ?>"><?= OptionName::marked($memSummary) ?></span>
