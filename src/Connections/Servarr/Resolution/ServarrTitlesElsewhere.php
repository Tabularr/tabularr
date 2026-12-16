<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Resolution;

use App\Config\Model\PathMapper;
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Scanner\FolderIdParser;
use WeakMap;

/**
 * Which titles Sonarr or Radarr has under another path, of the titles it answered it does not
 * have at their folders, which tells a wrong path mapping from titles that are not in the manager.
 *
 * A manager finds a title by its folder, so a mapping that is wrong for a library folder makes it
 * answer that it has none of the folder's titles, as it answers for a folder nobody added there.
 * The list of every item the manager sent, {@see ServarrCatalog}, tells the two apart, because it
 * holds each item's path and the ID its metadata provider gives it: TMDB for Radarr and TheTVDB
 * for Sonarr. A title is the same item when that ID is the same, which the ID the folder name
 * holds gives, or else the one the title's sources agreed on. The manager's own ID proves nothing
 * here, because a manager gives its IDs out again once its database is built anew.
 *
 * An item found by ID is no title under another path when its path leads to another title
 * Tabularr has, as the same film in a second library folder does, or to a folder Tabularr can see,
 * as after a person moved the folder in the manager before Tabularr scanned the new place. The
 * mapping is right there. Each look at the disk goes through {@see UnreachableRootGuard}, so a
 * share that stays silent holds no run. On Windows a path rooted at `/`, as a Linux manager lists
 * its folders, is no folder of this machine: Windows reads it on the drive the process runs from,
 * where a library such as `C:\media` can hold a folder of that spelling, so the disk is not asked.
 */
class ServarrTitlesElsewhere
{
    /** @var WeakMap<ServarrCatalog, array<int, list<array{path: string, id: int}>>> each catalog's items, their paths and the manager's own IDs, by provider ID */
    private readonly WeakMap $indexes;

    private readonly HostPlatform $platform;

    public function __construct(
        private readonly MediaIdentityRepository $identities,
        private readonly UnreachableRootGuard    $rootGuard,
        private readonly ResultHandler           $resultHandler,
        ?HostPlatform $platform = null,
    ) {
        $this->indexes = new WeakMap();
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * The item under which the manager has each of these titles, by title, for the titles it has
     * under another path: its path, spelled as the manager spells it, and the manager's own ID of
     * it, which a title the manager holds is changed through. An empty list means it has none of
     * them, and null means nothing can be told, because no title holds an ID of the manager's
     * metadata provider, a read failed, or the disk did not answer about a folder an item leads to.
     *
     * @param array<int, string> $titles the title paths, by title
     * @return array<int, array{path: string, id: int}>|null
     */
    public function find(ServarrContext $context, PathMapper $mapper, ServarrCatalog $catalog, array $titles): ?array
    {
        $idType = $context->isSonarr() ? 'tvdb' : ($context->isRadarr() ? 'tmdb' : null);
        if ($idType === null || $titles === []) {
            return null;
        }
        $stored = $this->identities->findProviderIdsOfTitles(array_keys($titles))->log($this->resultHandler, __METHOD__);
        if ($stored->isFailure()) {
            return null;
        }

        /** @var array<int, int> $providerIds */
        $providerIds = [];
        foreach ($titles as $titleId => $titlePath) {
            $id = FolderIdParser::parse($titlePath)[$idType] ?? $stored->getValue()[$titleId][$idType] ?? null;
            if ($id !== null && $id > 0) {
                $providerIds[$titleId] = $id;
            }
        }
        if ($providerIds === []) {
            return null;
        }

        $index = $this->indexOf($catalog, $idType . 'Id');
        /** @var array<int, list<array{path: string, id: int}>> $heldAt the manager's items of each title it lists by ID */
        $heldAt = [];
        /** @var array<string, list<string>> $locals each such path's local paths */
        $locals = [];
        foreach ($providerIds as $titleId => $id) {
            foreach ($index[$id] ?? [] as $item) {
                $heldAt[$titleId][] = $item;
                $locals[$item['path']] ??= array_values(array_unique(array_map(PathNormalizer::normalize(...), $mapper->toLocalCandidates($item['path']))));
            }
        }
        if ($heldAt === []) {
            return [];
        }

        $titleAt = $this->identities->findTitleIdentitiesByPaths(array_values(array_unique(array_merge(...array_values($locals)))))->log($this->resultHandler, __METHOD__);
        if ($titleAt->isFailure()) {
            return null;
        }
        $leadsToATitle = static fn(string $servicePath): bool => array_any($locals[$servicePath], static fn(string $local): bool => isset($titleAt->getValue()[$local]));

        /** @var list<string> $folders the local paths left to look at on disk */
        $folders = [];
        foreach ($heldAt as $items) {
            foreach ($items as $item) {
                if (!$leadsToATitle($item['path'])) {
                    array_push($folders, ...array_filter($locals[$item['path']], $this->namesAPlaceHere(...)));
                }
            }
        }
        $folders = array_values(array_unique($folders));
        $answers = $folders === [] ? [] : $this->rootGuard->ask(array_map(static fn(string $folder): array => [DiskOps::IS_DIR, $folder], $folders));
        $seen = [];
        foreach ($folders as $index => $folder) {
            if (!array_key_exists($index, $answers)) {
                return null;
            }
            if ($answers[$index] === true) {
                $seen[$folder] = true;
            }
        }

        $elsewhere = [];
        foreach ($heldAt as $titleId => $items) {
            foreach ($items as $item) {
                if (!$leadsToATitle($item['path']) && !array_any($locals[$item['path']], static fn(string $local): bool => isset($seen[$local]))) {
                    $elsewhere[$titleId] = $item;
                    break;
                }
            }
        }

        return $elsewhere;
    }

    /**
     * Whether a local path names a place on this machine: on Windows a drive or a share, and
     * anywhere else any path, which the mapper always gives rooted.
     */
    private function namesAPlaceHere(string $path): bool
    {
        return !$this->platform->isWindows() || preg_match('#^[A-Za-z]:/#', $path) === 1 || str_starts_with($path, '//');
    }

    /**
     * The catalog's items, their paths and the manager's own IDs, by the ID in `$field`, built once
     * for each catalog, because a pass asks about every folder of a connection against the same
     * catalog.
     *
     * @return array<int, list<array{path: string, id: int}>>
     */
    private function indexOf(ServarrCatalog $catalog, string $field): array
    {
        if (isset($this->indexes[$catalog])) {
            return $this->indexes[$catalog];
        }
        $index = [];
        foreach ($catalog->items() as $item) {
            $id = Cast::toInt($item[$field] ?? 0);
            $path = Cast::toString($item['path'] ?? '');
            if ($id > 0 && $path !== '') {
                $index[$id][] = ['path' => $path, 'id' => Cast::toInt($item['id'] ?? 0)];
            }
        }

        return $this->indexes[$catalog] = $index;
    }
}
