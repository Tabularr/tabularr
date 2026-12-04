<?php

declare(strict_types=1);

namespace App\MediaServer;

use App\Config\Model\PathMapper;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRootFoldersRegistry;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * The folders a media server's libraries hold, as this machine names them.
 *
 * The read is the one path mapping's Detect makes, through the connection type's
 * {@see \App\Connections\Registry\ConnectionRootFolders}, and costs one request per call.
 */
readonly class MediaServerHeldFolders
{
    public function __construct(
        private ConnectionRegistry $connectionRegistry,
        private ConnectionRootFoldersRegistry $rootFolders,
        private ConnectionHttp $connectionHttp,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The held folders, normalized, or null when the server could not say.
     *
     * @return list<string>|null
     */
    public function heldFolders(Connection $connection): ?array
    {
        $type = strtolower(trim($connection->type));
        $reader = $this->rootFolders->forType($type);
        $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($connection);
        $request = ($reader === null || $baseUrl === '') ? null : $reader->request($type, $baseUrl, trim($connection->apiKey));
        if ($reader === null || $request === null) {
            return null;
        }
        $roots = $this->connectionHttp->rootsFor($reader, $request)->log($this->resultHandler, __METHOD__);
        if ($roots->isFailure()) {
            return null;
        }

        $mapper = (new PathMapper($connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
        $held = [];
        foreach ($roots->getValue() as $root) {
            foreach ($mapper->toLocalCandidates($root) as $candidate) {
                $held[] = PathNormalizer::normalize($candidate);
            }
        }

        return $held;
    }
}
