<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\EpisodeGuard\ShownEpisodeRow;
use App\Notifications\NotificationEvent;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationFlusher;
use App\Notifications\NotificationOutbox;

/**
 * Raises `episode.mismatch` for the files a media server shows wrong that no event has named,
 * one event per media server. A task that merged a media server's rows calls it once at its end.
 * A file marked a moment ago waits, because a server that has not matched a new file yet shows it
 * wrong for a short time.
 *
 * A file holds its event's id from before the event is kept until it is, and counts as named only
 * afterward. A process that ends in between loses nothing: the next one raises the same event.
 */
class EpisodeMismatchNotifier
{
    /** The files one event names. */
    private const int NAMED_FILES = 3;

    public function __construct(
        private readonly NotificationOutbox $outbox,
        private readonly NotificationFlusher $flusher,
        private readonly ShownEpisodeRepository $shown,
        private readonly MediaServersReadAgain $readAgain,
        private readonly Config $config,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @param list<string> $readWhole The config keys of the connections the caller walked whole.
     * @param string $startedAt When that walk began.
     */
    public function notify(array $readWhole = [], string $startedAt = ''): void
    {
        $this->readAgain->judge($readWhole, $startedAt);
        if (!$this->outbox->wants(NotificationEventType::EpisodeMismatch)) {
            return;
        }
        $kinds = ShownEpisodeKind::enabled($this->config);
        $markedBy = DbClock::fromTimestamp((int) DbClock::parse(DbClock::now()) - SettingsRegistry::EPISODE_GUARD_ANNOUNCE_AFTER_SECONDS);
        $this->shown->assignEvents($kinds, $markedBy, NotificationEvent::newId(...))->log($this->resultHandler, __METHOD__);
        $found = $this->shown->unannounced($kinds)->log($this->resultHandler, __METHOD__);
        foreach ($found->isSuccess() ? $found->getValue() : [] as $server) {
            $named = $this->shown->page($kinds, self::NAMED_FILES, 0, eventId: $server['eventId'])->log($this->resultHandler, __METHOD__);
            $kept = $this->flusher->keep(NotificationEvent::episodeMismatch(
                $server['eventId'],
                $server['server'],
                $server['another'],
                $server['unmatched'],
                $server['titles'],
                array_map(static fn(ShownEpisodeRow $row): string => $row->title . ' ' . $row->numberLabel(), $named->isSuccess() ? $named->getValue() : []),
            ));
            if ($kept) {
                $this->shown->announced($kinds, $server['eventId'])->log($this->resultHandler, __METHOD__);
            }
        }
    }
}
