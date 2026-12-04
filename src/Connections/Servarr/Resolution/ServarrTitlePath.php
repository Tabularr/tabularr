<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Resolution;

use App\Config\Model\PathMapper;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * Matches a service title path against every local candidate of its connection's mappings.
 *
 * Servarr paths need mapping as much as Plex's do. A machine that reaches the library
 * through a share sees Radarr's `/media/…` path match nothing without it.
 *
 * Given the library paths, the mapper spells a local candidate the way `media_files` stores
 * it, so a file Sonarr on Windows reports as `D:\TV\Show\…` finds the row stored as
 * `d:/tv/Show/…`.
 */
final class ServarrTitlePath
{
    public private(set) PathMapper $mapper;

    /**
     * @param list<array{remote: string, local: string}> $mappings
     * @param list<string> $libraryPaths the configured library paths whose spelling a local
     *        candidate under them takes
     */
    public function __construct(array $mappings, array $libraryPaths = [])
    {
        $this->mapper = new PathMapper($mappings, $libraryPaths);
    }

    /**
     * A copy whose mapper logs each path the service sent with a NUL byte once, as
     * {@see PathMapper::withRefusalLog()} says. Every place that builds one for a sync or a
     * lookup gives it the log.
     *
     * @param string $origin the `__METHOD__` of the place that built it
     */
    public function withRefusalLog(ResultHandler $results, string $origin): self
    {
        $copy = clone $this;
        $copy->mapper = $this->mapper->withRefusalLog($results, $origin);

        return $copy;
    }

    /**
     * Whether the service holds the item at this local title folder.
     *
     * The two are one folder when this host's filesystem says so, and also when the service
     * reports a Windows path, because a Windows service holds the folder under any casing.
     * Sonarr on Windows reporting `D:\TV\Show` therefore holds a title stored as `d:/TV/Show`.
     * A path in another Unicode form names the same folder on every host, as
     * {@see PathNormalizer::servicePathKey()} says.
     */
    public function serviceHoldsTitleAt(string $servicePath, string $titlePath): bool
    {
        $title = PathNormalizer::normalize($titlePath);
        $serviceFolds = PathNormalizer::isWindowsPath(PathNormalizer::normalize($servicePath));
        foreach ($this->mapper->toLocalCandidates($servicePath) as $candidate) {
            if (PathNormalizer::equalsOnDisk($candidate, $title)
                || PathNormalizer::composed($candidate) === PathNormalizer::composed($title)
                || ($serviceFolds && PathNormalizer::remoteMatchKey($candidate) === PathNormalizer::remoteMatchKey($title))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The local folders the service's own spelling names, when the service holds the item at
     * this title only in another spelling, or an empty list when one of them is the title's own
     * folder on this host or the service does not hold the item here at all.
     *
     * Linux and Windows keep two folders whose names differ only in Unicode form, and Linux
     * two that differ only in letter case. A title in the other spelling is then a second
     * folder beside the one the service holds, and a caller asks whether a title stands at one
     * of these folders before it lets the second folder claim the item.
     *
     * @return list<string>
     */
    public function otherSpellingsOf(string $servicePath, string $titlePath): array
    {
        $title = PathNormalizer::normalize($titlePath);
        $candidates = $this->mapper->toLocalCandidates($servicePath);
        foreach ($candidates as $candidate) {
            if (PathNormalizer::equalsOnDisk($candidate, $title)) {
                return [];
            }
        }

        return $this->serviceHoldsTitleAt($servicePath, $titlePath)
            ? array_values(array_map(PathNormalizer::normalize(...), $candidates))
            : [];
    }
}
