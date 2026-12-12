<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Config\Registry\LibraryRegistry;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use Override;

/**
 * Reports library paths that the kernel's inotify watch limit leaves unwatched, and a watched
 * scope near that limit.
 *
 * Linux gives each account `fs.inotify.max_user_watches` watches, one per watched folder.
 * {@see WatchDuty} fills the limit path by path and records each path's count and state in
 * {@see WatchScopeRecord}, which this reads and never measures, because counting walks the
 * library and a check runs behind the topbar badge. A path left out is an error, because its
 * changes wait for its scheduled scan. A scope at 80% of the limit is a warning, because a
 * path that grows past it stops being watched. The row names the paths, the count and the
 * limit, gives the commands that raise it, and links to the path's monitoring switch.
 *
 * Only paths whose monitoring is on count, so turning it off clears the row at once, and a
 * raised limit clears it on the watcher's next fill, within half a minute.
 */
final class WatchLimitHealthCheck implements HealthCheck
{
    public const string KEY = 'library.watch_limit';

    /** The share of the limit at which a fully watched scope is reported. */
    private const float WARNING_SHARE = 0.8;

    public function __construct(
        private readonly WatchScopeRecord $record,
        private readonly LibraryRegistry $libraries,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $paths = $this->libraries->getInotifyEnabledPaths();
        if ($paths === []) {
            return [];
        }
        $read = $this->record->read()->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check library monitoring', 'the record of the folders library monitoring watches', 'every monitored library path is watched')];
        }
        $rows = WatchScopeRecord::byNormalizedPath($read->getValue());

        $limit = 0;
        $used = 0;
        $needed = 0;
        $complete = true;
        /** @var list<WatchPathMeasure> $unwatched */
        $unwatched = [];
        foreach ($paths as $entry) {
            $measure = $rows[PathNormalizer::normalize($entry['path'])] ?? null;
            if ($measure === null || $measure->state === WatchPathState::Off) {
                continue;
            }
            $limit = max($limit, $measure->limit);
            $needed += $measure->directories;
            $complete = $complete && $measure->complete;
            if ($measure->state === WatchPathState::LimitReached) {
                $unwatched[] = $measure;
            } else {
                $used += $measure->directories;
            }
        }
        if ($limit <= 0 || ($unwatched === [] && $used < (int) ($limit * self::WARNING_SHARE))) {
            return [];
        }

        $suggested = WatchLimitAdvice::suggestedLimit($needed, $limit);
        $raise = sprintf(
            'Raise the limit to %s with the commands below, which also keep it after a restart.%s',
            CountFormatter::format($suggested),
            WatchLimitAdvice::inContainer()
                ? ' Tabularr runs in a container, which shares the limit of the host, so run them on the host.'
                : '',
        );
        $onePath = count($unwatched) === 1 ? $unwatched[0]->path : null;

        if ($unwatched === []) {
            return [new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : 'Library monitoring is near the watch limit',
                message    : sprintf(
                    'The monitored library paths use %s of the %s inotify watches this machine allows, one per folder.'
                    . ' A path that grows past the limit stops being monitored. %s',
                    CountFormatter::format($used),
                    CountFormatter::format($limit),
                    $raise,
                ),
                actionUrl  : '/settings/libraries',
                actionLabel: 'Review Monitored Paths',
                commands   : WatchLimitAdvice::commands($suggested),
            )];
        }

        $names = ListWords::firstAndMore(array_map(static fn(WatchPathMeasure $measure): string => $measure->path, $unwatched));
        $unwatchedCount = count($unwatched);
        // Counted, the paths fit, so the kernel refused because another program of this
        // account holds watches, which the count cannot see.
        $othersHold = $complete && $needed <= $limit
            ? ' Another program running as the same account holds watches too, so the limit runs out sooner than the count says.'
            : '';

        return [new HealthIssue(
            key        : self::KEY,
            severity   : HealthSeverity::Error,
            title      : $unwatchedCount === 1
                ? 'A library path is not monitored'
                : $unwatchedCount . ' library paths are not monitored',
            message    : sprintf(
                'Changes under %s wait for %s scheduled scan, because monitoring %s would pass the %s inotify'
                . ' watches this machine allows, one per folder. The monitored paths use %s, and every path with'
                . ' monitoring on needs %s%s.%s %s Or turn monitoring off for a path that changes rarely.',
                $names,
                $unwatchedCount === 1 ? 'its' : 'their',
                $unwatchedCount === 1 ? 'it' : 'them',
                CountFormatter::format($limit),
                CountFormatter::format($used),
                $complete ? '' : 'at least ',
                CountFormatter::format($needed),
                $othersHold,
                $raise,
            ),
            actionUrl  : $onePath === null ? '/settings/libraries' : '/settings/libraries?edit_path=' . rawurlencode($onePath),
            actionLabel: $onePath === null ? 'Review Monitored Paths' : 'Edit This Path',
            commands   : WatchLimitAdvice::commands($suggested),
        )];
    }
}
