<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PlexProvider;

use App\MetadataProvider\EpisodeText\SeriesKey;
use App\Web\PlexProvider\PlexProviderItemKey;
use App\Web\PlexProvider\PlexProviderKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlexProviderItemKeyTest extends TestCase
{
    public function testAKeyIsReadBackAsItWasMade(): void
    {
        foreach ([[null, null], [0, null], [2, null], [2, 13]] as [$season, $episode]) {
            $item = PlexProviderItemKey::of($this->series(7), $this->key(), $season, $episode);
            $read = PlexProviderItemKey::parse($item->text());

            self::assertNotNull($read);
            self::assertSame([$item->type, 7, $season, $episode], [$read->type, $read->titleId, $read->season, $read->episode]);
            self::assertTrue($read->isOf($this->series(7), $this->key()));
        }
    }

    public function testAKeyOfAMovieIsReadBackAndIsNoKeyOfAShow(): void
    {
        $movie = PlexProviderItemKey::of($this->series(7), $this->key(), movie: true);
        $read = PlexProviderItemKey::parse($movie->text());

        self::assertNotNull($read);
        self::assertSame(['movie', 7, null, null, true], [$read->type, $read->titleId, $read->season, $read->episode, $read->isMovie()]);
        self::assertTrue($read->isOf($this->series(7), $this->key()));
        self::assertFalse(PlexProviderItemKey::of($this->series(7), $this->key())->isMovie());

        $show = PlexProviderItemKey::parse('show-' . substr($movie->text(), strlen('movie-')));
        self::assertNotNull($show);
        self::assertFalse($show->isOf($this->series(7), $this->key()), "A movie's signature signs no show.");
        self::assertNull(PlexProviderItemKey::parse($movie->text() . '-1'), 'A movie has no season.');
    }

    public function testAKeyOfAnotherSeriesOrAnotherDatabaseIsNotTaken(): void
    {
        $read = PlexProviderItemKey::parse(PlexProviderItemKey::of($this->series(7), $this->key())->text());

        self::assertNotNull($read);
        self::assertFalse($read->isOf($this->series(8), $this->key()));
        self::assertFalse($read->isOf(new SeriesKey(7, '2031-01-01 00:00:00', null, null), $this->key()), 'A database made anew gives ids out again.');
        self::assertFalse($read->isOf($this->series(7), new PlexProviderKey(str_repeat('s', 43), str_repeat('b', 64))));
    }

    public function testCountingUpFindsNoSeries(): void
    {
        $read = PlexProviderItemKey::parse('show-8-' . substr(PlexProviderItemKey::of($this->series(7), $this->key())->text(), -20));

        self::assertNotNull($read);
        self::assertFalse($read->isOf($this->series(8), $this->key()));
    }

    /** @return iterable<array{string}> */
    public static function otherTexts(): iterable
    {
        $signature = str_repeat('a', 20);
        foreach (['', 'show', 'show-1', 'show-0-' . $signature, 'show-1-' . $signature . '-1', 'season-1-' . $signature, 'season-1-' . $signature . '-1-2', 'episode-1-' . $signature . '-1',
            'artist-1-' . $signature, 'show-1-' . strtoupper($signature), 'show-1-' . $signature . "\n", 'show-99999999999999999999-' . $signature, 'season-1-' . $signature . '--1'] as $text) {
            yield [$text];
        }
    }

    #[DataProvider('otherTexts')]
    public function testAnyOtherTextIsNoKey(string $text): void
    {
        self::assertNull(PlexProviderItemKey::parse($text));
    }

    private function series(int $id): SeriesKey
    {
        return new SeriesKey($id, '2026-11-24 12:00:00', null, null);
    }

    private function key(): PlexProviderKey
    {
        return new PlexProviderKey(str_repeat('s', 43), str_repeat('a', 64));
    }
}
