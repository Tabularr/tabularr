<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Config\SettingsRegistry;
use App\Core\Utils\MonotonicClock;

/** Waits until a Plex server shows a series' files where they are expected, and has matched them. */
class PlexmatchWait
{
    /** @var (callable(): void)|null */
    private $pause;

    /** @param (callable(): void)|null $pause Stands in for the sleep between two questions, so a test drives the loop. */
    public function __construct(private readonly MonotonicClock $clock, ?callable $pause = null)
    {
        $this->pause = $pause;
    }

    /**
     * @param callable(): (array<string, PlexmatchEpisode>|null) $ask Where the server shows each file, or null when it does not answer.
     * @param array<string, string> $expected The place each of the server's files is to be at, by path.
     * @param bool $needsMatch Whether each is to have an episode too. One Plex has no episode for never gets one, so this wait is short.
     * @return array{placed: bool, unmatched: int} Whether every file was seen in place, and how many had no episode at the end.
     */
    public function until(callable $ask, array $expected, bool $needsMatch): array
    {
        $deadline = $this->clock->now() + SettingsRegistry::PLEXMATCH_READ_WAIT_SECONDS;
        $fewest = null;
        $since = 0.0;
        while (true) {
            $shown = $ask();
            $placed = $shown !== null;
            $unmatched = 0;
            foreach ($expected as $path => $place) {
                $episode = $shown[$path] ?? null;
                $placed = $placed && $episode?->place() === $place;
                $unmatched += $episode?->matched === true ? 0 : 1;
            }
            $now = $this->clock->now();
            if ($fewest === null || !$placed || $unmatched < $fewest) {
                $fewest = $unmatched;
                $since = $now;
            }
            $settled = $placed && (!$needsMatch || $unmatched === 0 || $now - $since >= SettingsRegistry::PLEXMATCH_MATCH_WAIT_SECONDS);
            if ($settled || $now >= $deadline) {
                return ['placed' => $placed, 'unmatched' => $unmatched];
            }
            if ($this->pause !== null) {
                ($this->pause)();
            } else {
                usleep(SettingsRegistry::PLEXMATCH_POLL_MILLISECONDS * 1000);
            }
        }
    }
}
