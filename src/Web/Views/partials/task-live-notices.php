<?php

declare(strict_types=1);

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Core\AppVersion;
use App\Core\Utils\SettingsPath;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Controllers\ConnectionsController;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The warnings over a task's options that a connected app decides, the connections that do not allow
 * what the task does, each with the button that opens it, and the schedule Write NFO Files offers once
 * Tabularr has written files.
 *
 * @var list<string> $notices
 * @var bool $nfoSchedule
 * @var list<Connection> $notAllowing The connections in which Allow Adding Release Profiles is off.
 */

$nfoSchedule ??= false;
$notAllowing ??= [];

foreach ($notices as $notice) {
    echo Callout::html(OptionName::marked($notice), CalloutTone::Warning, small: true);
}
foreach ($notAllowing as $connection) {
    $connectionUrl = AppLink::url(SettingsDestination::Connections, query: [ConnectionsController::OPEN_PARAMETER => $connection->id]);
    echo Callout::html(
        OptionName::html(ConnectionChange::ReleaseProfiles->label()) . ' is off in ' . ViewEscape::escape(AppVersion::NAME . "'s ") . OptionName::html($connection->name) . ' connection, so only a dry run works there.',
        CalloutTone::Warning,
        Icon::Locked,
        small: true,
        trailing: '<a class="btn btn--sm" href="' . ViewEscape::escape($connectionUrl) . '" data-tooltip="' . ViewEscape::escape('Opens ' . $connection->name . ' in ' . SettingsPath::Connections->value . '.') . '">Open Connections</a>',
    );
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
