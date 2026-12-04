<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\ViewEscape;

/**
 * The topbar's unencrypted indicator, shown while this page reached a visitor from outside
 * the local network over plain HTTP.
 *
 * That visitor's password and session cross networks nobody here controls. It links to the
 * Network Access setting, where the help names the ways to encrypt the connection.
 *
 * @var bool $servedInClear Template global, set per request by WebRuntimeBootstrapper.
 */

if (!(bool) ($servedInClear ?? false)) {
    return;
}
?>
<a id="topbar-plain-http" href="<?= ViewEscape::escape(AppLink::url(SettingsDestination::Security, 'security_network_access', 'security-access-policy')) ?>" class="topbar-lock"
   data-tooltip="This connection is not encrypted. Open security settings">
    <i class="<?= Icon::StatusWarning->classes() ?> topbar-lock-icon" aria-hidden="true"></i>
    <span class="topbar-lock-text">Not encrypted</span>
    <span class="sr-only">This connection is not encrypted. Open security settings</span>
</a>
