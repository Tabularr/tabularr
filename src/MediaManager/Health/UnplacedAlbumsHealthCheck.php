<?php

declare(strict_types=1);

namespace App\MediaManager\Health;

use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\Changes\SharedCountSource;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Models\MediaManagerPathConnection;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use Override;

/**
 * Reports album folders that no media manager pass has matched to an artist or answered.
 *
 * A scan places an album under its artist from the folder path, the MusicBrainz ids or the
 * folders each artist's files live in, and records the album as missing once every artist has
 * answered. An album left neither way after a read is one Lidarr did not answer for, so it
 * stays unrecorded and the next scan looks again, and the count falls to zero once it does.
 * An album no read has asked about yet does not count, so a first scan raises nothing.
 *
 * It costs one indexed aggregate per library path bound to a media manager, and every page asks the
 * health checks, so the counts of all the paths are stored as one value for every worker, which a
 * page reads once however many paths there are, and counted again by the process that changed a
 * table they read, as {@see SharedCounts} describes. The issue is dismissable, and its fingerprint
 * is the set of affected connections.
 */
final readonly class UnplacedAlbumsHealthCheck implements HealthCheck, SharedCountSource
{
    /** Stable id for the list row, so the UI and the dismiss POST can target it. */
    public const string KEY = 'mediamanager.unplaced_albums';

    public function __construct(
        private MediaManagerSatelliteRepository $satelliteRepository,
        private ResultHandler                   $resultHandler,
        private SharedCounts                    $kept,
    ) {}

    /** Counts again, when a write left them stale, the counts {@see issues()} reads. */
    #[Override]
    public function refreshSharedCounts(): void
    {
        $this->issues();
    }

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        /** @var array<int, array{name: string, count: int}> $byConnection */
        $byConnection = [];
        $unread = false;
        $pathConnections = $this->satelliteRepository->getLibraryPathConnections()->log($this->resultHandler, __METHOD__);
        if ($pathConnections->isFailure()) {
            return [self::notChecked()];
        }
        $counts = $this->counts($pathConnections->getValue());
        foreach ($pathConnections->getValue() as $pathConnection) {
            $count = $counts[self::countKey($pathConnection)] ?? null;
            if ($count === null) {
                $unread = true;
                continue;
            }
            if ($count < 1) {
                continue;
            }
            $name = $pathConnection->name !== '' ? $pathConnection->name : $pathConnection->configKey;
            $byConnection[$pathConnection->id] ??= ['name' => $name, 'count' => 0];
            $byConnection[$pathConnection->id]['count'] += $count;
        }

        $notChecked = $unread ? [self::notChecked()] : [];
        if ($byConnection === []) {
            return $notChecked;
        }
        ksort($byConnection);

        $total = array_sum(array_column($byConnection, 'count'));
        $names = array_column($byConnection, 'name');

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : sprintf(
                    '%s %s not matched to %s yet',
                    CountFormatter::withNoun($total, 'album', 'albums'),
                    $total === 1 ? 'is' : 'are',
                    ListWords::joined($names),
                ),
                message    : "The media manager did not answer when the last scan looked up these albums' artists. "
                    . 'The next scan looks them up again.',
                actionUrl  : '/settings/libraries',
                actionLabel: 'Open Libraries Settings',
                dismissable: true,
                fingerprint: implode(',', array_keys($byConnection)),
            ),
            ...$notChecked,
        ];
    }

    /**
     * The count of each path and connection by {@see countKey()}, without one whose read failed. All
     * of them are stored as one value, so a page reads the store once, where a value for each path
     * took one read each. A count that fails stores nothing, so the next page counts again, and the
     * counts that were read are given all the same.
     *
     * @param list<MediaManagerPathConnection> $pathConnections
     * @return array<string, int>
     */
    private function counts(array $pathConnections): array
    {
        if ($pathConnections === []) {
            return [];
        }
        $counted = [];
        $kept = $this->kept->remember(
            'unanswered-albums:' . sha1(implode("\0", array_map(self::countKey(...), $pathConnections))),
            function () use ($pathConnections, &$counted): Result {
                $counted = $this->countEach($pathConnections);

                return count($counted) === count(array_unique(array_map(self::countKey(...), $pathConnections)))
                    ? Result::successWithArray($counted, 'Counted the unanswered albums of every path.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
                    : Result::databaseFailure('The unanswered albums of a path were not counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            },
        );

        return $kept->isSuccess() ? $kept->getValue() : $counted;
    }

    /**
     * The count of each path and connection by {@see countKey()}, without one whose read failed,
     * which is logged.
     *
     * @param list<MediaManagerPathConnection> $pathConnections
     * @return array<string, int>
     */
    private function countEach(array $pathConnections): array
    {
        $counts = [];
        foreach ($pathConnections as $pathConnection) {
            $count = $this->satelliteRepository->countUnansweredAlbumTitles($pathConnection->candidatePath, $pathConnection->id)
                ->log($this->resultHandler, __METHOD__);
            if ($count->isSuccess()) {
                $counts[self::countKey($pathConnection)] = $count->getValue();
            }
        }

        return $counts;
    }

    /** What names the count of one path and connection in the stored value. */
    private static function countKey(MediaManagerPathConnection $pathConnection): string
    {
        return $pathConnection->id . ':' . $pathConnection->candidatePath;
    }

    /** The row that says the albums could not be checked, because a read the check needs failed. */
    private static function notChecked(): HealthIssue
    {
        return HealthIssue::notChecked(self::KEY, 'Could not check the albums of the media managers', 'its record of the albums no media manager has answered about', 'an album is not matched to its media manager');
    }
}
