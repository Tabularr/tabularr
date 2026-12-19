<?php

declare(strict_types=1);

namespace App\MediaServer\Health;

use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Libraries\LibraryPathCache;
use App\MediaServer\MediaServerService;
use App\MediaServer\Repositories\MediaServerUnmatchedSyncRepository;
use App\MediaServer\Support\MediaServerPathPolicy;
use Override;

/**
 * Reports enabled media servers whose last full sync matched no file at all.
 *
 * A server that sees the library at other paths than this app does lists its libraries,
 * compares every file and matches none. Nothing fails, so the only trace is a warning in the
 * sync log and a media table with empty Plex columns. The usual fix is a path mapping, and
 * the other is unchecking the server on a library path it does not hold.
 *
 * The sync records the verdict in {@see MediaServerUnmatchedSyncRepository}, because the
 * comparison needs the server's library list and this check may not call a server. A
 * connection that is disabled, or bound to no library path any more, is left out. The issue
 * is dismissable, and its fingerprint is the set of affected connections, so a new one
 * brings it back.
 */
final readonly class MediaServerNoMatchHealthCheck implements HealthCheck
{
    /** Stable id for the list row, so the UI and the dismiss POST can target it. */
    public const string KEY = 'mediaserver.no_matched_files';

    public function __construct(
        private ConnectionRegistry             $connectionRegistry,
        private ConnectionRepository           $connectionRepository,
        private MediaServerUnmatchedSyncRepository $unmatchedSyncs,
        private LibraryPathCache               $libraryPathCache,
        private ResultHandler                  $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $missesResult = $this->unmatchedSyncs->listMisses()->log($this->resultHandler, __METHOD__);
        if ($missesResult->isFailure()) {
            return [self::notChecked()];
        }
        if ($missesResult->getValue() === []) {
            return [];
        }
        $misses = $missesResult->getValue();
        // Library paths that cannot be read are not paths that name no server, so the miss is
        // not checked rather than quiet.
        $policy = $this->libraryPathPolicy(__METHOD__);
        if ($policy === null) {
            return [self::notChecked('its library paths')];
        }

        /** @var array<string, string> $affected config key to display name */
        $affected = [];
        $unread = false;
        foreach ($this->connectionRegistry->getEnabledConnections() as $connection) {
            if (!isset($misses[$connection->id]) || MediaServerService::tryFrom($connection->type) === null) {
                continue;
            }
            $idResult = $this->connectionRepository->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
            if ($idResult->isFailure()) {
                $unread = true;
                continue;
            }
            if ($policy->pathsFor($idResult->getValue()) === []) {
                continue;
            }
            $affected[$connection->id] = $connection->name !== '' ? $connection->name : $connection->id;
        }

        $issues = $unread ? [self::notChecked()] : [];
        if ($affected === []) {
            return $issues;
        }
        ksort($affected);

        return [
            ...$issues,
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : count($affected) === 1
                    ? reset($affected) . ' matched no files'
                    : count($affected) . ' media servers matched no files',
                message    : self::message(array_values($affected)),
                actionUrl  : '/settings/connections',
                actionLabel: 'Open Connections',
                dismissable: true,
                fingerprint: implode(',', array_keys($affected)),
            ),
        ];
    }

    /** The row that says the syncs' results, or the library paths they are judged by, could not be read. */
    private static function notChecked(string $source = 'the results of the last media server syncs'): HealthIssue
    {
        return HealthIssue::notChecked(self::KEY, 'Could not check the media server syncs', $source, 'a media server matched none of its files');
    }

    /**
     * Names the servers, then gives the usual cause and both fixes.
     *
     * @param list<string> $names
     */
    private static function message(array $names): string
    {
        $one = count($names) === 1;
        $subject = ListWords::joined($names);

        return sprintf(
            '%s %s %s libraries, but none of %s files matched a file Tabularr indexes. '
            . 'The server usually sees your folders at different paths, and the connection\'s '
            . 'path mappings fix that. If a server does not hold these folders, edit each of those library '
            . 'paths on the ' . NameMark::of(SettingsPath::Libraries->value) . NameMark::fromStars(' page and uncheck the server under *Media Servers*.'),
            $subject,
            $one ? 'lists' : 'list',
            $one ? 'its' : 'their',
            $one ? 'its' : 'their',
        );
    }

    /**
     * The media servers each library path names, or null when the library paths cannot be
     * read, which is logged.
     */
    private function libraryPathPolicy(string $origin): ?MediaServerPathPolicy
    {
        $read = $this->libraryPathCache->getAll()->log($this->resultHandler, $origin);

        return $read->isFailure() ? null : MediaServerPathPolicy::fromLibraryPathRows($read->getValue());
    }
}
