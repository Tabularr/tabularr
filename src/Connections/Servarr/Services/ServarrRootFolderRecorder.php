<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Config\Model\PathMapper;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\RootFolderRequest;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Probes\ServarrRootFolders;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\TitleFolderEvidenceRepository;

/**
 * Records the root folders of each Sonarr, Radarr and Lidarr connection a pass reached, as
 * local paths, for the title folder warning.
 *
 * A connection is read at most once per {@see
 * SettingsRegistry::TITLE_FOLDER_ROOT_FOLDER_READ_SECONDS}, with every due request in flight
 * at once. A failed read keeps the last list and still counts as a read, so a service that is
 * down costs one timeout per interval. See docs/LIBRARY_SCAN_CONTRACT.md "The title folder
 * warning records two facts".
 */
class ServarrRootFolderRecorder
{
    public function __construct(
        private readonly ServarrRootFolders            $reader,
        private readonly ConnectionHttp                $http,
        private readonly TitleFolderEvidenceRepository $repository,
        private readonly ResultHandler                 $resultHandler,
    ) {}

    /**
     * Reads and records the root folders of each due connection among `$contexts`.
     *
     * @param list<ServarrContext> $contexts
     */
    public function recordFor(array $contexts, ?int $now = null): void
    {
        $now ??= time();
        $due = $this->dueConnections($contexts, $now);
        if ($due === []) {
            return;
        }

        $reads = [];
        foreach ($due as $context) {
            $request = $this->reader->request($context->getType(), $context->getBaseUrl(), $context->getApiKey());
            if ($request !== null) {
                // The connection's own name labels a failed read's line, which no page shows.
                $reads[$context->getConnectionKey()] = [$this->reader, new RootFolderRequest($request->url, $request->headers, $context->label())];
            }
        }
        $answers = $reads === [] ? [] : $this->http->rootsForEach(array_values($reads), SettingsRegistry::INTERACTIVE_PROBE_CONNECT_TIMEOUT_SECONDS, logFailures: true);

        $stamp = DbClock::fromTimestamp($now);
        foreach (array_keys($reads) as $position => $connectionKey) {
            $context = $due[$connectionKey];
            $answer = $answers[$position] ?? null;
            $rootFolders = null;
            if ($answer !== null && $answer->isSuccess()) {
                $mapper = (new PathMapper($context->getPathMappings()))->withRefusalLog($this->resultHandler, __METHOD__);
                $rootFolders = [];
                foreach ($answer->getValue() as $remote) {
                    foreach ($mapper->toLocalCandidates($remote) as $candidate) {
                        $rootFolders[PathNormalizer::normalize($candidate)] = true;
                    }
                }
                $rootFolders = array_keys($rootFolders);
            }
            $label = $context->getEntityLabel();
            $this->repository->recordRootRead(
                (string) $connectionKey,
                $context->getConnectionName() !== '' ? $context->getConnectionName() : ConnectionTypeCatalog::label($context->getType()),
                $label === 'series' ? $label : $label . 's',
                // Lidarr keeps an artist folder of album folders, and an album is the title.
                $context->isLidarr() ? 2 : 1,
                $rootFolders,
                $stamp,
            )->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * One context per connection whose last read is older than the interval, keyed by the
     * connection's config key.
     *
     * @param list<ServarrContext> $contexts
     * @return array<string, ServarrContext>
     */
    private function dueConnections(array $contexts, int $now): array
    {
        $byKey = [];
        foreach ($contexts as $context) {
            if ($context->getConnectionKey() !== '') {
                $byKey[$context->getConnectionKey()] ??= $context;
            }
        }
        if ($byKey === []) {
            return [];
        }

        $reads = $this->repository->rootReads()->log($this->resultHandler, __METHOD__);
        if ($reads->isFailure()) {
            return [];
        }
        foreach ($reads->getValue() as $read) {
            $readAt = DbClock::parse($read->readAt);
            if ($readAt !== null && $now - $readAt < SettingsRegistry::TITLE_FOLDER_ROOT_FOLDER_READ_SECONDS) {
                unset($byKey[$read->connectionKey]);
            }
        }

        return $byKey;
    }
}
