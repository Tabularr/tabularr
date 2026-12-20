<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

/** Why one media server was left as it is, where a run changed nothing on any server. */
final readonly class ServerRefusal
{
    /** @param string $server The name of the server's connection. */
    public function __construct(
        public LockRefusal $refusal,
        public string $server,
    ) {}
}
