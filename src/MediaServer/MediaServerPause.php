<?php

declare(strict_types=1);

namespace App\MediaServer;

use App\Connections\Registry\ConnectionRepository;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;

/**
 * Says whether a media server connection is paused: it answers as another server than the one
 * its stored data came from, and nobody has cleared or kept that data yet. Nothing syncs from a
 * paused connection or changes anything on it, because its stored item ids name the earlier server's items.
 * A failed read pauses it too. docs/MEDIA_SERVERS.md "Another server at the address" has the rest.
 */
// Not final: tests double it.
class MediaServerPause
{
    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** Why nothing may read from or write to the connection now, or '' when it may. */
    public function reason(int $connectionId, string $name): string
    {
        $from = $this->connections->serverChangedFrom($connectionId)->log($this->resultHandler, __METHOD__);
        if ($from->isFailure()) {
            return sprintf('Tabularr could not read whether %s still answers as the server its data came from, so it leaves it alone this time.', $name);
        }

        return $from->getValue() === '' ? '' : self::because($name);
    }

    /** {@see reason()} by the connection's config key. A connection with no row is not paused. */
    public function reasonForKey(string $configKey, string $name): string
    {
        $id = $this->connections->getIdByConfigKey($configKey)->log($this->resultHandler, __METHOD__);
        if ($id->isFailure()) {
            return sprintf('Tabularr could not read whether %s still answers as the server its data came from, so it leaves it alone this time.', $name);
        }

        return $id->getValue() < 1 ? '' : $this->reason($id->getValue(), $name);
    }

    /** The sentence a paused connection shows wherever something waits on it. */
    public static function because(string $name): string
    {
        return $name . ' answers as another server than the one its data came from, so Tabularr syncs nothing from it and changes nothing on it until you clear or keep that data in ' . NameMark::of(SettingsPath::Connections->value) . '.';
    }
}
