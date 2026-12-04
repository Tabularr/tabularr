<?php

declare(strict_types=1);

namespace Tests\Integration\Nfo;

use App\Nfo\Writing\NfoWriteOptions;
use Tests\Support\NfoWriterDatabaseTest;

/** Poster Addresses writes the public poster of a title, its seasons, and its episodes, from the providers alone. */
final class NfoPosterTest extends NfoWriterDatabaseTest
{
    /** @param list<string> $without */
    private static function posters(array $without = []): NfoWriteOptions
    {
        return new NfoWriteOptions(without: $without, expiring: ['themoviedb', 'thetvdb'], posters: true);
    }

    public function testTheTitleTheSeasonsAndTheEpisodesGetTheirs(): void
    {
        $this->sonarr();
        $this->artwork = [
            'title'    => [['type' => 'themoviedb', 'poster_path' => '/show.jpg']],
            'seasons'  => [1 => [['type' => 'thetvdb', 'path' => '/season1.jpg']]],
            'episodes' => ['s1e1' => [['type' => 'themoviedb', 'path' => '/still.jpg']]],
        ];

        $this->write($this->planSeries(self::posters()));
        $series = (string) file_get_contents($this->seriesFile());
        self::assertStringContainsString('<thumb aspect="poster">https://image.example/p/show.jpg</thumb>', $series);
        self::assertStringContainsString('<thumb aspect="poster" type="season" season="1">https://image.example/p/season1.jpg</thumb>', $series);
        $this->write($this->planEpisode(1, self::posters()));
        self::assertStringContainsString('<thumb>https://image.example/p/still.jpg</thumb>', (string) file_get_contents($this->episodeFile()));

        self::assertStringNotContainsString('<thumb', (string) $this->planSeries(new NfoWriteOptions(expiring: ['themoviedb', 'thetvdb']))->bytes, 'Turned off, the next run takes them out.');
        $without = $this->planSeries(self::posters(['themoviedb']));
        self::assertStringNotContainsString('show.jpg', $without->bytes, 'A provider left out takes its poster along.');
        self::assertStringContainsString('season1.jpg', $without->bytes);
    }

    public function testAPathTheHostWouldNotServeIsNoAddress(): void
    {
        $this->sonarr();
        $this->artwork = ['title' => [['type' => 'themoviedb', 'poster_path' => '/x.jpg?api_key=secret'], ['type' => 'thetvdb', 'poster_path' => 'http://192.168.1.2:32400/photo']]];

        self::assertStringNotContainsString('<thumb', $this->planSeries(self::posters())->bytes);
    }
}
