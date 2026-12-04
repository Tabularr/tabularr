<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\PathMapper;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * Says which media servers hold a library path, or which library paths one media server
 * holds, from each server's own library folders.
 *
 * The folders arrive through {@see ConnectionRootFolderProbe} and are mapped through the
 * connection's {@see PathMapper} before the comparison. A server that does not answer is
 * {@see MediaServerFolderState::Unknown} with its reason, and never fails the whole check.
 * The servers are asked at once, so a server that is off costs one connect timeout.
 */
final readonly class MediaServerFolderCheck
{
    public function __construct(
        private ConnectionRegistry        $connectionRegistry,
        private ConnectionRootFolderProbe $rootFolderProbe,
        private ResultHandler             $resultHandler,
    ) {}

    /**
     * One entry per usable media-server connection, in the registry's order.
     *
     * @return Result<list<array{id: string, state: string, reason: string}>>
     */
    public function forPath(string $path): Result
    {
        if (PathNormalizer::isBlank($path)) {
            return Result::invalidArgumentFailure('Enter a folder path.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $servers = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            if ($connection->isUsable() && ConnectionRole::forType($connection->type) === ConnectionRole::MediaServer) {
                $servers[] = $connection;
            }
        }

        // Every server at once, so the wait is the slowest server rather than the sum.
        $roots = $this->rootFolderProbe->rootsForEach($servers, SettingsRegistry::MEDIA_SERVER_FOLDER_CHECK_CONNECT_TIMEOUT_SECONDS);
        $entries = [];
        foreach ($servers as $index => $connection) {
            $folders = $this->mapped($connection, $roots[$index]->log($this->resultHandler, __METHOD__))->log($this->resultHandler, __METHOD__);
            if ($folders->isFailure()) {
                $entries[] = ['id' => $connection->id, 'state' => MediaServerFolderState::Unknown->value, 'reason' => ReaderMessage::of($folders)];
                continue;
            }
            $entries[] = ['id' => $connection->id, 'state' => self::stateFor($path, $folders->getValue())->value, 'reason' => ''];
        }

        return Result::successWithArray($entries, 'Media server folders compared.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How `$connection` covers each of `$paths`, one entry per path in the order given.
     *
     * The server is asked once, and its folders answer for every path. A server that does not
     * answer makes every path {@see MediaServerFolderState::Unknown} with its reason.
     *
     * @param list<string> $paths
     * @return Result<list<array{path: string, state: string, reason: string}>>
     */
    public function forConnection(Connection $connection, array $paths): Result
    {
        $roots = $this->rootFolderProbe->rootsForEach([$connection], SettingsRegistry::MEDIA_SERVER_FOLDER_CHECK_CONNECT_TIMEOUT_SECONDS);
        $folders = $this->mapped($connection, $roots[0]->log($this->resultHandler, __METHOD__))->log($this->resultHandler, __METHOD__);

        $entries = [];
        foreach ($paths as $path) {
            $entries[] = $folders->isFailure()
                ? ['path' => $path, 'state' => MediaServerFolderState::Unknown->value, 'reason' => ReaderMessage::of($folders)]
                : ['path' => $path, 'state' => self::stateFor($path, $folders->getValue())->value, 'reason' => ''];
        }

        return Result::successWithArray($entries, 'Library paths compared with ' . $connection->id . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The folders `$connection`'s libraries hold, as this machine names them.
     *
     * A folder with several mapping rules yields one local path per rule, and the server's
     * failure Result passes through unchanged.
     *
     * @return Result<list<string>>
     */
    public function heldFolders(Connection $connection): Result
    {
        return $this->mapped($connection, $this->rootFolderProbe->rootsFor($connection)->log($this->resultHandler, __METHOD__));
    }

    /**
     * `$roots`, the folders `$connection` reported, as this machine names them.
     *
     * @param Result<list<string>> $roots
     * @return Result<list<string>>
     */
    private function mapped(Connection $connection, Result $roots): Result
    {
        if ($roots->isFailure()) {
            return $roots;
        }

        $mapper = (new PathMapper($connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
        $folders = [];
        foreach ($roots->getValue() as $root) {
            foreach ($mapper->toLocalCandidates($root) as $candidate) {
                $folders[] = PathNormalizer::normalize($candidate);
            }
        }

        return Result::successWithArray(array_values(array_unique($folders)), 'Server folders mapped.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How `$folders` cover `$path`, compared case-insensitively as {@see PathNormalizer::pathsOverlap()} does.
     *
     * Of two overlapping paths the longer one is inside the other, so a folder no longer than
     * the path holds it, and a longer folder holds part of it. One holding folder outranks
     * any number of partial ones.
     *
     * @param list<string> $folders local paths, as {@see heldFolders()} returns them
     */
    public static function stateFor(string $path, array $folders): MediaServerFolderState
    {
        $pathLength = mb_strlen(PathNormalizer::normalize($path));
        $state = MediaServerFolderState::HoldsNone;
        foreach ($folders as $folder) {
            if (!PathNormalizer::pathsOverlap($path, $folder)) {
                continue;
            }
            if (mb_strlen(PathNormalizer::normalize($folder)) <= $pathLength) {
                return MediaServerFolderState::Holds;
            }
            $state = MediaServerFolderState::HoldsPart;
        }

        return $state;
    }
}
