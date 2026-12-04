<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\Model\PathMapper;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Web\Services\ConnectionRootFolderProbe;

/**
 * Builds the Libraries step's suggestions from what the connections report.
 *
 * Every usable media server and media manager is asked for its libraries at once. Each folder
 * is translated through its connection's path mappings, and every translation is asked about
 * through {@see UnreachableRootGuard}, so a share that is asleep costs the patience and leaves
 * the folders elsewhere answered. A service names its folders freely, so a name that is no
 * absolute path is never asked about. The grouping is {@see LibrarySuggestionPlanner}'s.
 * Nothing is written.
 */
class LibrarySuggestions
{
    public function __construct(
        private readonly ConnectionRegistry        $connectionRegistry,
        private readonly ConnectionRootFolderProbe $rootFolderProbe,
        private readonly UnreachableRootGuard      $rootGuard,
        private readonly LibraryRegistry           $libraryRegistry,
        private readonly ResultHandler             $resultHandler,
    ) {}

    public function build(): LibrarySuggestionSet
    {
        $connections = array_values(array_filter(
            $this->connectionRegistry->getConnections(),
            static fn(Connection $connection): bool => $connection->isUsable()
                && in_array(ConnectionRole::forType($connection->type), [ConnectionRole::MediaServer, ConnectionRole::MediaManager], true),
        ));

        $reads = [];
        $notes = [];
        $answers = $connections === [] ? [] : $this->rootFolderProbe->librariesForEach($connections, SettingsRegistry::INTERACTIVE_PROBE_CONNECT_TIMEOUT_SECONDS);
        foreach ($answers as $index => $answer) {
            $answer->log($this->resultHandler, __METHOD__);
            if ($answer->isFailure()) {
                $notes[] = $connections[$index]->name . ' sent no folders. ' . ReaderMessage::of($answer);
                continue;
            }
            $reads[] = ['connection' => $connections[$index], 'libraries' => $answer->getValue()];
        }

        $configured = $this->libraryRegistry->getLibraries();
        $configuredPaths = [];
        $configuredNames = [];
        foreach ($configured as $library) {
            $configuredNames[] = $library->name;
            foreach ($library->paths as $path) {
                $configuredPaths[] = $path->path;
            }
        }

        $resolved = $this->resolveAll($reads);
        $suggested = LibrarySuggestionPlanner::plan(
            $reads,
            static fn(Connection $connection, string $folder): ResolvedFolder => $resolved[$connection->id . "\0" . $folder]
                ?? new ResolvedFolder($folder, $folder, FolderState::Missing),
            $configuredPaths,
            $configuredNames,
        );

        $answered = [];
        foreach ($reads as $read) {
            $answered[] = ConnectionTypeCatalog::label($read['connection']->type);
        }

        return new LibrarySuggestionSet(
            $configured,
            $suggested,
            $notes,
            count($connections),
            array_values(array_unique($answered)),
            LibrarySuggestionPlanner::leadingLabel($reads),
            array_filter($reads, static fn(array $read): bool => $read['libraries'] !== []) !== [],
        );
    }

    /**
     * Each folder by connection id and folder, with the first of its translations found on this
     * machine, else the first that did not answer, else the first translation.
     *
     * @param list<array{connection: Connection, libraries: list<\App\Connections\Registry\HeldLibrary>}> $reads
     * @return array<string, ResolvedFolder>
     */
    private function resolveAll(array $reads): array
    {
        $candidatesByFolder = [];
        $everyCandidate = [];
        foreach ($reads as $read) {
            $mapper = (new PathMapper($read['connection']->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
            foreach ($read['libraries'] as $held) {
                foreach ($held->folders as $folder) {
                    $candidates = $mapper->toLocalCandidates($folder);
                    if ($candidates === []) {
                        // The mapper refused the folder, which holds a NUL byte, so it names nothing to suggest.
                        continue;
                    }
                    $candidatesByFolder[$read['connection']->id . "\0" . $folder] = [$folder, $candidates];
                    array_push($everyCandidate, ...$candidates);
                }
            }
        }

        $asked = array_values(array_filter(array_unique($everyCandidate), PathNormalizer::isAbsolute(...)));
        $answers = $this->rootGuard->ask(array_map(static fn(string $path): array => [DiskOps::IS_DIR, $path], $asked));
        $found = [];
        foreach ($asked as $index => $path) {
            $found[$path] = $answers[$index] ?? null;
        }

        $resolved = [];
        foreach ($candidatesByFolder as $key => [$folder, $candidates]) {
            $resolved[$key] = self::resolveOne($folder, $candidates, $found);
        }

        return $resolved;
    }

    /**
     * @param non-empty-list<string> $candidates
     * @param array<string, mixed> $found whether each candidate that was asked about is a folder, null when it did not answer
     */
    private static function resolveOne(string $folder, array $candidates, array $found): ResolvedFolder
    {
        foreach ($candidates as $candidate) {
            if (($found[$candidate] ?? null) === true) {
                return new ResolvedFolder($folder, PathNormalizer::normalize($candidate), FolderState::Found);
            }
        }
        foreach ($candidates as $candidate) {
            if (array_key_exists($candidate, $found) && $found[$candidate] === null) {
                return new ResolvedFolder($folder, PathNormalizer::normalize($candidate), FolderState::Silent);
            }
        }

        return new ResolvedFolder($folder, PathNormalizer::normalize($candidates[0]), FolderState::Missing);
    }
}
