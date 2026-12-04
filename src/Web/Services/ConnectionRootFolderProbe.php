<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRootFolders;
use App\Connections\Registry\ConnectionRootFoldersRegistry;
use App\Connections\Registry\HeldLibrary;
use App\Connections\Registry\RootFolderRequest;
use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;

/**
 * Asks a connected service which folders it holds, in its own vocabulary.
 *
 * A path mapping pairs the folder as that service names it with the same folder as this
 * machine names it. Asking the user to type both halves from memory needs several
 * paragraphs of instruction, and a typo produces no error, only a library that never lines
 * up with its manager. Only the second half is unknown to the app, because every one of
 * these services publishes the first half and the sync code reads it. Each type's request is
 * its adapter's {@see \App\Connections\Registry\ConnectionRootFolders}.
 *
 * Failure is not an error here. A service that is off, unreachable or refusing the key
 * yields a failure Result the editor reports as a note, and then falls back to free-text
 * rows. Discovery is a convenience, and a user has to be able to configure a mapping for a
 * server that is down, which is one of the reasons a path stops resolving.
 */
class ConnectionRootFolderProbe
{
    public function __construct(
        private readonly ConnectionRegistry            $connectionRegistry,
        private readonly ConnectionRootFoldersRegistry $readers,
        private readonly ConnectionHttp                $http,
    ) {}

    /**
     * The distinct root folders `$connection` reports, in the order it reports them.
     *
     * @return Result<list<string>>
     */
    public function rootsFor(Connection $connection): Result
    {
        $read = $this->readFor($connection);

        return $read instanceof Result ? $read : $this->http->rootsFor($read[0], $read[1]);
    }

    /**
     * The root folders of each connection, as {@see rootsFor()} reads them, with every
     * request in flight at once and `$connectTimeoutSeconds` to connect.
     *
     * @param list<Connection> $connections
     * @return list<Result<list<string>>> one answer per connection, in the same order
     */
    public function rootsForEach(array $connections, int $connectTimeoutSeconds): array
    {
        $answers = [];
        $reads = [];
        foreach ($connections as $index => $connection) {
            $read = $this->readFor($connection);
            if ($read instanceof Result) {
                $answers[$index] = $read;
                continue;
            }
            $reads[$index] = $read;
        }

        $sent = $reads === [] ? [] : $this->http->rootsForEach(array_values($reads), $connectTimeoutSeconds);
        foreach (array_keys($reads) as $position => $index) {
            $answers[$index] = $sent[$position];
        }
        ksort($answers);

        return array_values($answers);
    }

    /**
     * The libraries each connection keeps, each with its folders as the service names them,
     * with every request in flight at once, as {@see rootsForEach()} sends them.
     *
     * @param list<Connection> $connections
     * @return list<Result<list<HeldLibrary>>> one answer per connection, in the same order
     */
    public function librariesForEach(array $connections, int $connectTimeoutSeconds): array
    {
        $answers = [];
        $reads = [];
        foreach ($connections as $index => $connection) {
            $read = $this->readFor($connection);
            if ($read instanceof Result) {
                // A type with nothing to ask holds no library, as it holds no root folder.
                $answers[$index] = $read->isSuccess()
                    ? Result::successWithArray([], ReaderMessage::of($read), LogLevel::Debug)->withCategory(LogChannel::CONNECTION_ROOT_FOLDER_PROBE)
                    : Result::invalidArgumentFailure(ReaderMessage::of($read), LogLevel::Notice)->withCause($read)->withCategory(LogChannel::CONNECTION_ROOT_FOLDER_PROBE);
                continue;
            }
            $reads[$index] = $read;
        }

        $sent = $reads === [] ? [] : $this->http->librariesForEach(array_values($reads), $connectTimeoutSeconds);
        foreach (array_keys($reads) as $position => $index) {
            $answers[$index] = $sent[$position];
        }
        ksort($answers);

        return array_values($answers);
    }

    /**
     * The reader and request for `$connection`, or the answer it gets without a request.
     *
     * @return array{ConnectionRootFolders, RootFolderRequest}|Result<list<string>>
     */
    private function readFor(Connection $connection): array|Result
    {
        $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($connection);
        if ($baseUrl === '') {
            return Result::invalidArgumentFailure(
                'This connection has no usable address.',
                LogLevel::Notice,
            )->withCategory(LogChannel::CONNECTION_ROOT_FOLDER_PROBE);
        }

        $type = strtolower(trim($connection->type));
        $reader = $this->readers->forType($type);
        $request = $reader?->request($type, $baseUrl, trim($connection->apiKey));
        if ($reader === null || $request === null) {
            // Tdarr organizes work by its own libraries rather than by a root the app could
            // pair with a local path, so a type like it has nothing honest to offer.
            return Result::successWithArray([], 'No roots for this connection type.', LogLevel::Debug)
                ->withCategory(LogChannel::CONNECTION_ROOT_FOLDER_PROBE);
        }

        return [$reader, $request];
    }
}
