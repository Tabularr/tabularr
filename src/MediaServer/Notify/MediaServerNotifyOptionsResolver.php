<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;
use App\Library\Paths\TitlePathResolver;
use App\MediaServer\MediaServerService;

/** Resolves the media server half of Ask Connections to Rescan, for {@see AskConnectionsOptionsResolver}. */
class MediaServerNotifyOptionsResolver
{
    public function __construct(
        private readonly LibraryRegistry $libraryRegistry,
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly TitlePathResolver $titlePathResolver,
    ) {}

    /**
     * An unavailable answer carries a sentence. A disabled checkbox with a label and nothing
     * else is a dead end: the reader sees that the app will not update anything and has no
     * way to find out why. The cause is three settings deep, being no media-server
     * connection at all, one that exists with Scan Requests off, a library path
     * with media servers switched off, or a selection that is not under a configured
     * library, and the dialog is the one place that knows which it was. `reason` is empty
     * exactly when `names` holds a connection.
     *
     * @param list<string> $paths
     * @return array{names: list<string>, reason: string}
     */
    public function resolve(array $paths): array
    {
        /** @var array<string, Connection> $connections */
        $connections = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            $connections[$connection->id] = $connection;
        }

        /** @var array<string, true> $names */
        $names = [];
        /** @var array<string, string> $uniquePaths */
        $uniquePaths = [];
        foreach ($paths as $path) {
            $titlePath = PathNormalizer::normalize($this->titlePathResolver->getTitlePath($path));
            $candidate = $titlePath !== '' ? $titlePath : PathNormalizer::normalize($path);
            if ($candidate !== '') {
                $uniquePaths[PathNormalizer::onDiskKey($candidate)] = $candidate;
            }
        }
        if ($uniquePaths === []) {
            return $this->unavailable('This selection has no resolvable path to update a media server about.');
        }

        foreach ($uniquePaths as $matchedPath) {
            $libraryPath = $this->libraryRegistry->findLibraryPathForPath($matchedPath);
            if ($libraryPath === null && $this->libraryRegistry->findLibraryOrWorkFolderPathForPath($matchedPath) !== null) {
                return $this->unavailable(
                    NameMark::fromStars('*Work folder* files are in no media server library, so there is nothing to update.'),
                );
            }
            if ($libraryPath === null) {
                return $this->unavailable(
                    'Part of this selection is not inside a configured library path, so no media-server '
                    . 'library covers it.',
                );
            }
            if ($libraryPath->mediaServers === []) {
                return $this->unavailable(
                    'No media server is selected for the library path this selection is in '
                    . '(' . NameMark::of(SettingsPath::Libraries->value) . ').',
                );
            }

            $allowed = $libraryPath->mediaServers;
            $pathHasTarget = false;
            foreach ($connections as $connection) {
                if (!in_array($connection->id, $allowed, true)
                    || MediaServerService::tryFrom($connection->type) === null
                    || !$connection->isUsable()
                    || !$connection->scanRequests->includesAppChanges()) {
                    continue;
                }
                $pathHasTarget = true;
                $names[ConnectionTypeCatalog::displayName($connection->name, $connection->type)] = true;
            }
            if (!$pathHasTarget) {
                return $this->unavailable($this->noTargetReason($connections, $allowed));
            }
        }

        return ['names' => array_map(strval(...), array_keys($names)), 'reason' => ''];
    }

    /** @return array{names: list<string>, reason: string} */
    private function unavailable(string $reason): array
    {
        return ['names' => [], 'reason' => $reason];
    }

    /**
     * Separates having no connection from having one that is not set up to be told, because
     * the two send the reader to different settings pages. `$named` is the selection's
     * library path's media servers, or null for the installation-wide question.
     *
     * @param array<string, Connection> $connections
     * @param list<string>|null $named
     */
    private function noTargetReason(array $connections, ?array $named): string
    {
        $mediaServers = array_filter(
            $connections,
            static fn(Connection $connection): bool
                => MediaServerService::tryFrom($connection->type) !== null,
        );

        if ($mediaServers === []) {
            return 'No media server connection is configured (' . NameMark::of(SettingsPath::Connections->value) . ').';
        }

        if ($named !== null) {
            $mediaServers = array_filter(
                $mediaServers,
                static fn(Connection $connection): bool => in_array($connection->id, $named, true),
            );
            if ($mediaServers === []) {
                return NameMark::fromStars('No media server that is set up in Tabularr is chosen under *Media Servers* in the settings of ')
                    . 'this selection\'s library path (' . NameMark::of(SettingsPath::Libraries->value) . ').';
            }
        }

        $usable = array_filter($mediaServers, static fn(Connection $c): bool => $c->isUsable());
        if ($usable === []) {
            return ($named === null
                    ? 'Every configured media-server connection'
                    : NameMark::fromStars('Every media server chosen under *Media Servers* in the settings of this selection\'s library path'))
                . ' is disabled or not set up completely (' . NameMark::of(SettingsPath::Connections->value) . ').';
        }

        return ($named === null
                ? 'No media-server connection'
                : NameMark::fromStars('None of the media servers chosen under *Media Servers* in the settings of this selection\'s library path'))
            . NameMark::fromStars(' has *Scan Requests* set to Tabularr\'s Changes or All Changes (') . NameMark::of(SettingsPath::Connections->value) . ').';
    }
}
