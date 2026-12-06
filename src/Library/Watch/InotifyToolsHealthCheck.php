<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Config\Registry\LibraryRegistry;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\CountFormatter;

/**
 * Reports library paths asked to watch the filesystem on a host that cannot.
 *
 * The package promises that each of ffmpeg, mediainfo, mkvtoolnix and inotify-tools is either
 * present or named loudly, which is why they stay `Recommends:` rather than `Depends:`. See
 * deploy/debian/postinst's closing report. {@see \App\Tools\Provisioning\ExternalToolHealthCheck}
 * keeps the media half of that promise on the Status settings page, and this keeps the
 * fourth.
 *
 * Without it, a missing `inotify-tools` is named in two places: the install report, which
 * scrolls away, and the Libraries settings dialog, once the user checks "Monitor with inotify"
 * and looks. Someone who checked it on a machine that had the binary and later moved the data
 * root to one that did not gets no notice, because the flag is deployment-portable and saves
 * and stays saved while the watcher never starts.
 *
 * The condition is that a path asked for it rather than that the binary is absent. The binary
 * is only missing in the sense that matters when something wants it. Most installations never
 * enable per-path monitoring, scheduled scans are the default and are unaffected, and a
 * permanent warning about a package those installations have no use for teaches an owner to
 * ignore the status page. The issue therefore appears only when
 * {@see LibraryRegistry::getInotifyEnabledPaths()} is non-empty, which is a request the host
 * cannot honor.
 *
 * It reports on Linux and macOS alone. `inotify_enabled` stays settable on every platform
 * because a config edited on a Windows development host drives a Linux deployment. See
 * {@see WatcherCapability}. A Windows server saying it needs Linux would report the design as
 * a fault on the machine where the setting is expected to be inert. Only a host one package
 * install away from working, inotify-tools on Linux or fswatch on macOS, has something to
 * fix, and only that host is told.
 *
 * It is a warning rather than an error, for {@see \App\Tools\Provisioning\ExternalToolHealthCheck}'s
 * reason: the app starts, browses and scans as before, and one feature stays asleep.
 */
final class InotifyToolsHealthCheck implements HealthCheck
{
    public function __construct(
        private readonly WatcherCapability $capability,
        private readonly LibraryRegistry   $libraries,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        $package = $this->capability->missingWatcherPackage();
        if ($package === null) {
            return [];
        }

        $watched = $this->libraries->getInotifyEnabledPaths();
        if ($watched === []) {
            return [];
        }

        return [
            new HealthIssue(
                key: 'tool.' . $package->binary(),
                severity: HealthSeverity::Warning,
                // Names the package rather than the capability, which is what
                // WatcherCapability's reason string is for. Saying inotify is not supported
                // sends an operator after a kernel problem that is never there, because
                // inotify is in every Linux kernel and inotify-tools is not in every install.
                // OpenMediaVault's no-Recommends policy strips it from ours.
                title: $package->value . ' was not found',
                message: sprintf(
                    '%s configured to be watched for filesystem changes, and %s. '
                    . 'Until %s is installed, those paths are scanned only on their schedule. '
                    . 'Nothing else is affected.',
                    CountFormatter::withNoun(count($watched), 'library path is', 'library paths are'),
                    $this->capability->unsupportedReason(),
                    $package->value,
                ),
                actionUrl: '/settings/libraries',
                actionLabel: 'Review Watched Paths',
            ),
        ];
    }
}
