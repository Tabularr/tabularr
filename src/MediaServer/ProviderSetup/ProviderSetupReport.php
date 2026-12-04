<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

/** What adding the provider did, library by library. */
final readonly class ProviderSetupReport
{
    /**
     * @param list<string> $changed the titles of the libraries that have the agent and refresh now
     * @param array<string, string> $failed by library title, why it was left as it is
     * @param list<string> $renamed the new names of the agents that an earlier Add to Plex made under a name it no longer gives
     */
    public function __construct(
        public array $changed,
        public array $failed,
        public array $renamed = [],
    ) {}
}
