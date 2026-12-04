<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\EpisodeGuard;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\MediaServer\Repositories\MediaServerLibraryFillRepository;

/**
 * Judges a media server that was turned on again once a sync or a scan has read it. Until then its
 * rows are what it showed before it was off, so the guard leaves them and no count holds them. Its
 * marks stand meanwhile, so a file an event named is not named again.
 */
class MediaServersReadAgain
{
    public function __construct(
        private readonly ShownEpisodeRepository $shown,
        private readonly MediaServerLibraryFillRepository $fills,
        private readonly EpisodeGuard $guard,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * A server has been read when a sync walked it whole without a failure, or when a scan settled
     * every library it serves.
     *
     * @param list<string> $readWhole The config keys of the connections the caller walked whole.
     * @param string $startedAt When that walk began, since a server turned on meanwhile waits for the next.
     */
    public function judge(array $readWhole, string $startedAt): void
    {
        $waiting = $this->shown->unreadServers()->log($this->resultHandler, __METHOD__);
        foreach ($waiting->isSuccess() ? $waiting->getValue() : [] as ['id' => $connectionId, 'key' => $key, 'since' => $since]) {
            if (!in_array($key, $readWhole, true) || $since > $startedAt) {
                $settled = $this->fills->settledSince($connectionId, $since)->log($this->resultHandler, __METHOD__);
                if ($settled->isFailure() || !$settled->getValue()) {
                    continue;
                }
            }
            if ($this->shown->markRead($connectionId, $since)->log($this->resultHandler, __METHOD__)->isFailure()) {
                continue;
            }
            $titles = $this->shown->seriesOn($connectionId)->log($this->resultHandler, __METHOD__);
            if ($titles->isSuccess()) {
                $this->guard->check($titles->getValue())->log($this->resultHandler, __METHOD__);
            }
        }
    }
}
