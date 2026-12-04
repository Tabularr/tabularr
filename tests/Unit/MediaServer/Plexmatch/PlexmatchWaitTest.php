<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Plexmatch;

use App\Config\SettingsRegistry;
use App\MediaServer\Plexmatch\PlexmatchEpisode;
use App\MediaServer\Plexmatch\PlexmatchWait;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/** How long a run waits for Plex, and what it answers. */
final class PlexmatchWaitTest extends TestCase
{
    private SettableMonotonicClock $clock;

    protected function setUp(): void
    {
        $this->clock = new SettableMonotonicClock(0.0);
    }

    public function testItEndsWhenEveryFileIsInPlaceAndMatched(): void
    {
        $asked = 0;
        $seen = $this->wait()->until(static function () use (&$asked): array {
            $asked++;

            return ['a' => new PlexmatchEpisode($asked < 3 ? 2 : 1, 1, $asked >= 4)];
        }, ['a' => '1:1'], true);

        self::assertSame(['placed' => true, 'unmatched' => 0], $seen);
        self::assertSame(4, $asked);
    }

    public function testAMatchIsNotWaitedForWhenNoneIsNeeded(): void
    {
        $asked = 0;
        $seen = $this->wait()->until(static function () use (&$asked): array {
            $asked++;

            return ['a' => new PlexmatchEpisode(2, 1, false)];
        }, ['a' => '2:1'], false);

        self::assertSame([['placed' => true, 'unmatched' => 1], 1], [$seen, $asked]);
    }

    public function testEpisodesThatStayUnmatchedEndTheWaitSoon(): void
    {
        $seen = $this->wait()->until(static fn(): array => ['a' => new PlexmatchEpisode(1, 1, false)], ['a' => '1:1'], true);

        self::assertSame(['placed' => true, 'unmatched' => 1], $seen);
        self::assertSame((float) SettingsRegistry::PLEXMATCH_MATCH_WAIT_SECONDS, $this->clock->now());
    }

    public function testAFileThatIsNotSeenInPlaceEndsItAtTheLimit(): void
    {
        $seen = $this->wait()->until(static fn(): array => [], ['a' => '1:1'], true);

        self::assertSame(['placed' => false, 'unmatched' => 1], $seen);
        self::assertSame((float) SettingsRegistry::PLEXMATCH_READ_WAIT_SECONDS, $this->clock->now());
    }

    public function testAServerThatStopsAnsweringIsNotInPlace(): void
    {
        self::assertFalse($this->wait()->until(static fn(): null => null, [], false)['placed']);
    }

    private function wait(): PlexmatchWait
    {
        return new PlexmatchWait($this->clock, fn() => $this->clock->advance(1.0));
    }
}
