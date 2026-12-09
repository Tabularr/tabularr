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
 * Why Set Episode Order sets nothing on the media server shown: its connection does not allow
 * setting episode orders. The warning holds only that, and Open Connections leads to the
 * permission, which its tooltip names. For one series it stands in the strip's row, under the
 * Media Server menu it is about.
 *
 * @var Connection $refused The connection shown.
 * @var array<string, bool|string> $refusalAttributes Attributes of the callout, such as the strip's row.
 */
$refusalAttributes ??= [];
$refusedUrl = AppLink::url(SettingsDestination::Connections, query: [ConnectionsController::OPEN_PARAMETER => $refused->id]);
?>
<?= Callout::html(
    OptionName::html(ConnectionChange::EpisodeOrders->label()) . ' is off in ' . ViewEscape::escape(AppVersion::NAME . "'s ") . OptionName::html($refused->name) . ' connection.',
    CalloutTone::Warning,
    Icon::Locked,
    small: true,
    attributes: $refusalAttributes,
    trailing: '<a class="btn btn--sm" href="' . ViewEscape::escape($refusedUrl) . '" data-tooltip="' . ViewEscape::escape('Opens ' . $refused->name . ' in ' . SettingsPath::Connections->value . ', where ' . ConnectionChange::EpisodeOrders->label() . ' is under ' . ConnectionChange::heading($refused->type) . '.') . '">Open Connections</a>',
) ?>
