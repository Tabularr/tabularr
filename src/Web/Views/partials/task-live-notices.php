<?php

declare(strict_types=1);

use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The warnings over a task's options that a connected app decides, and the schedule Write NFO Files
 * offers once Tabularr has written files.
 *
 * @var list<string> $notices
 * @var bool $nfoSchedule
 */

$nfoSchedule ??= false;

foreach ($notices as $notice) {
    echo Callout::html(OptionName::marked($notice), CalloutTone::Warning, small: true);
}
if ($nfoSchedule) {
    echo Callout::html(
        ViewEscape::escape('TMDB\'s and TVDB\'s text stays in the files Tabularr wrote until they are written again. A monthly run of Rewrite Own Files Only keeps it current.'),
        CalloutTone::Info,
        small: true,
        attributes: ['id' => 'nfo-schedule-offer'],
        trailing: '<button type="button" class="btn btn--link" hx-post="/ui/tasks/live-notices/nfo-schedule" hx-target="#nfo-schedule-offer" hx-swap="outerHTML">Add Monthly Schedule</button>',
    );
}
