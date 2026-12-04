<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Utils\Cast;
use App\Tasks\User\Manage\AskConnectionsToRescan;

/** Which connections a run of Ask Connections to Rescan asks. */
enum RescanAsks: string
{
    case MediaManagers = 'media_managers';
    case MediaServers = 'media_servers';
    case Both = 'both';

    /**
     * What a run with these options asks. An option left out is on.
     *
     * @param array<string, mixed> $options
     */
    public static function fromOptions(array $options): self
    {
        return match (true) {
            !Cast::toBool($options[AskConnectionsToRescan::ASK_MEDIA_SERVERS] ?? true)  => self::MediaManagers,
            !Cast::toBool($options[AskConnectionsToRescan::ASK_MEDIA_MANAGERS] ?? true) => self::MediaServers,
            default => self::Both,
        };
    }

    /** @return list<self> What a rescan that asks these connections answers, which leaves out each that asks another. */
    public function answers(): array
    {
        return $this === self::Both ? self::cases() : [$this];
    }
}
