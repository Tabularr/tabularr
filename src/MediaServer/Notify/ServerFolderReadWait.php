<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionProperty;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;

/**
 * How long Tabularr waits after a library scan request before it reads a media server again, by
 * the server's own wait before it reads the folder the request names.
 *
 * Jellyfin waits its LibraryMonitorDelay after each library scan request, and Emby waits too and
 * starts that wait over on each new request, so a read that comes first and finds a file not
 * listed yet sends another library scan, which moves the server's read later. The wait is what the
 * connection's adapter last read from the server's own setting and kept with the connection, and a
 * server that has none, as Plex, or whose setting was not read yet, keeps the fixed wait it is asked
 * about. A known wait gets {@see SettingsRegistry::MEDIASERVER_FOLDER_READ_MARGIN_SECONDS} on top.
 */
final readonly class ServerFolderReadWait
{
    public function __construct(
        private ConnectionRepository $connections,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The seconds to wait after a library scan request to this connection, at least `$seconds`.
     */
    public function after(string $connectionKey, int $seconds): int
    {
        return max($seconds, $this->waits([$connectionKey])[$connectionKey]);
    }

    /**
     * Each connection's wait with the margin on top, with one read of what is kept, and 0 where no
     * wait is known, so `max($seconds, $wait)` is the time to wait after a request.
     *
     * @param list<string> $connectionKeys
     * @return array<string, int> by connection key
     */
    public function waits(array $connectionKeys): array
    {
        $kept = $this->connections->propertyByConfigKey(ConnectionProperty::FolderReadWait)->log($this->resultHandler, __METHOD__);
        $known = $kept->isSuccess() ? $kept->getValue() : [];
        $waits = [];
        foreach ($connectionKeys as $key) {
            $wait = Cast::toInt($known[$key] ?? 0);
            $waits[$key] = $wait > 0 ? $wait + SettingsRegistry::MEDIASERVER_FOLDER_READ_MARGIN_SECONDS : 0;
        }

        return $waits;
    }
}
