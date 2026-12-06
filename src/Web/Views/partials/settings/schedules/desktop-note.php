<?php
declare(strict_types=1);

use App\Core\AppVersion;
use App\Core\Lifecycle\InstallShape;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Help\HelpTip;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\ViewEscape;

/**
 * The Desktop install's note above both schedule lists: no schedule runs while the Server is
 * stopped. It names the signed-in state a desktop user recognizes rather than a session, and
 * leaves the exact catch-up policy to the Scheduler row. It explains how schedules work rather than
 * how they stand, so it is a tip the person can hide.
 *
 * @var InstallShape|null $installShape
 */
?>
<?php if (($installShape ?? null) === InstallShape::Desktop && HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::SchedulesDesktopSignedIn)): ?>
    <?= Callout::open(CalloutTone::Info, Icon::StatusInfo, small: true, extra: 'settings-schedules-note', tip: HelpTip::SchedulesDesktopSignedIn) ?>
        <span>
            Schedules run only while you are signed in to Windows and
            <strong><?= ViewEscape::escape(AppVersion::NAME); ?> Server</strong> is running. Missed schedules can run once
            after the Server starts again. The <?= AppLink::html(SettingsDestination::Desktop) ?> page controls whether it
            starts when you sign in.
        </span>
    <?= Callout::close() ?>
<?php endif; ?>
