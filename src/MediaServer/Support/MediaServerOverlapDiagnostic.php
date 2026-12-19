<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

use App\Config\Model\PathMapper;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;

/**
 * The sentence a media-server connection owes its owner when it decorated nothing at all.
 *
 * The overlap gate skips any library whose locations do not overlap an app `library_path`
 * and says so per library at debug level. That is right for a server carrying libraries this
 * app does not track, and useless for a connection where every library was skipped. Emby did
 * that across two full scans on the test root, skipping all eight of its libraries every
 * time, and reported `libraries_skipped=8` in a line that reads like normal operation.
 *
 * It looks normal because a total miss and a correct exclusion produce the same counters.
 * What separates them is the comparison, so that is what this prints: the path the server
 * reported, what it resolved to here, and the app paths it was measured against. Three
 * facts, one of which is visibly wrong.
 *
 * Emitted once per connection rather than per library, because an eight-library server would
 * otherwise produce eight warnings for one problem.
 */
final class MediaServerOverlapDiagnostic
{
    /** Enough to show the pattern; a 40-library server should not print 40 lines. */
    private const int MAX_EXAMPLES = 3;

    /**
     * @param string $serviceLabel the connection as the user names it, such as "Emby"
     * @param array<string, list<string>> $misses library label to the remote locations it reported
     * @param list<string> $appPaths the app library paths this connection was allowed to see
     */
    public static function message(
        string     $serviceLabel,
        array      $misses,
        PathMapper $pathMapper,
        array      $appPaths,
    ): string {
        $examples = [];
        foreach (array_slice($misses, 0, self::MAX_EXAMPLES, true) as $label => $locations) {
            foreach ($locations as $location) {
                $resolved = [];
                foreach ($pathMapper->toLocalCandidates($location) as $candidate) {
                    $resolved[] = PathNormalizer::normalize($candidate);
                }
                $examples[] = sprintf(
                    '"%s" reports %s (looked here for %s)',
                    $label,
                    $location,
                    ListWords::joined($resolved, 'or'),
                );
                break; // one location per library is enough to show the shape
            }
        }

        $appPathList = $appPaths === []
            // Not a path-mapping problem. This connection is excluded from every library
            // path, so there was nothing to compare against, and saying so stops the user
            // hunting for a mapping mistake that does not exist.
            ? NameMark::fromStars('no library path has this connection checked under *Media Servers* in ') . NameMark::of(SettingsPath::Libraries->value)
            : 'Tabularr tracks ' . ListWords::firstAndMore(array_values($appPaths));

        return sprintf(
            '%s: none of its %s overlaps anything Tabularr indexes, so nothing was decorated. %s; %s. If those'
            . ' should be the same place, add a path mapping for this connection (' . SettingsPath::Connections->then('Path')
            . ' Mappings).',
            $serviceLabel,
            CountFormatter::withNoun(count($misses), 'library', 'libraries'),
            implode('; ', $examples),
            $appPathList,
        );
    }
}
