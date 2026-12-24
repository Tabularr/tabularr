<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Utils\Cast;
use App\Tasks\User\Manage\AskConnectionsToRescan;

/** Which connections a run of Ask Connections to Rescan asks, and whether Tabularr asks them by itself. */
enum RescanAsks: string
{
    case MediaManagers = 'media_managers';
    case MediaServers = 'media_servers';
    case Both = 'both';

    /** The media managers, asked by Tabularr itself, so Lidarr adds no artist, as it does when a person asks. */
    case MediaManagersByTabularr = 'media_managers_by_tabularr';

    /**
     * What a run with these options asks. An option left out has the task's default.
     *
     * @param array<string, mixed> $options
     */
    public static function fromOptions(array $options): self
    {
        return match (true) {
            !Cast::toBool($options[AskConnectionsToRescan::ASK_MEDIA_SERVERS] ?? true)  => Cast::toBool($options[AskConnectionsToRescan::ASKED_BY_TABULARR] ?? false) ? self::MediaManagersByTabularr : self::MediaManagers,
            !Cast::toBool($options[AskConnectionsToRescan::ASK_MEDIA_MANAGERS] ?? true) => self::MediaServers,
            default => self::Both,
        };
    }

    /** @return list<self> What a rescan that asks these connections answers, which leaves out each that asks more. */
    public function answers(): array
    {
        return match ($this) {
            self::Both          => self::cases(),
            self::MediaManagers => [self::MediaManagers, self::MediaManagersByTabularr],
            default             => [$this],
        };
    }

    /**
     * @return list<self> The asks of a waiting run that a title with these asks joins. What Tabularr asks by
     *     itself joins a person's run too, and a person's never joins one that asks for less.
     */
    public function joins(): array
    {
        return $this === self::MediaManagersByTabularr ? [self::MediaManagersByTabularr, self::MediaManagers] : [$this];
    }
}
