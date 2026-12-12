<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Library\EpisodeGuard\HeldEpisode;
use App\MediaServer\EpisodeOrders\OrderResult;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ShownAs;
use App\MetadataProvider\EpisodeMap\EpisodeName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** How a file is shown, and what a change does to it. */
final class ShownAsTest extends TestCase
{
    /** @return iterable<string, array{ShownAs, ?HeldEpisode, ?ServerEpisode}> */
    public static function shown(): iterable
    {
        $deep = new HeldEpisode('Deep Water', ['Deep Water'], ['2019-05-01'], ['tmdb' => ['11']]);
        yield 'the name agrees' => [ShownAs::Right, $deep, self::episode('Deep Water', '2020-01-01', [])];
        yield 'the id agrees' => [ShownAs::Right, $deep, self::episode('Tiefes Wasser', '2019-05-01', ['tmdb' => ['11']])];
        yield 'an id that name and date contradict is no proof' => [ShownAs::Unknown, $deep, self::episode('Landfall', '2021-01-01', ['tmdb' => ['11']])];
        yield 'id, name, and date contradict' => [ShownAs::Another, $deep, self::episode('Landfall', '2021-01-01', ['tmdb' => ['12']])];
        yield 'a date that agrees says nothing' => [ShownAs::Unknown, $deep, self::episode('Landfall', '2019-05-01', [])];
        yield 'nothing is known of the file' => [ShownAs::Unknown, null, self::episode('Landfall', '2021-01-01', [])];
        yield 'the server matched it to nothing' => [ShownAs::Unmatched, $deep, new ServerEpisode('1', 1, 1, 'local://1', 'Episode 1')];
        yield 'the order has nothing at the number' => [ShownAs::Unmatched, $deep, null];
        // Happy Endings: Bo Fight and The Quicksand Girlfriend aired on nights of two episodes.
        $series = self::keys('Pilot', 'The Quicksand Girlfriend', 'Your Couples Friends & Neighbors', 'Bo Fight', 'Barefoot Pedaler');
        $quicksand = new HeldEpisode('The Quicksand Girlfriend', ['The Quicksand Girlfriend'], ['2011-04-13'], ['tmdb' => ['770728'], 'tvdb' => ['2922691']], seriesKeys: $series);
        yield 'an id that agrees beside the name of another episode of the series' => [ShownAs::Unknown, $quicksand, self::episode('Bo Fight', '2011-04-13', ['tvdb' => ['2922691']])];
        yield 'an id that agrees beside a name in another language' => [ShownAs::Right, $quicksand, self::episode('Die Treibsand-Freundin', '2011-04-13', ['tvdb' => ['2922691']])];
        yield 'another episode of the series under its own ids' => [ShownAs::Another, $quicksand, self::episode('Bo Fight', '2011-05-18', ['tmdb' => ['770735'], 'tvdb' => ['4093028']])];
        $neighbors = new HeldEpisode('Your Couples Friends & Neighbors', ['Your Couples Friends & Neighbors'], ['2011-04-20'], ['tmdb' => ['770727']], seriesKeys: $series);
        yield 'a name spelled otherwise' => [ShownAs::Right, $neighbors, self::episode('Your Couples Friends and Neighbours', '2011-04-20', [])];
        $bo = new HeldEpisode('Bo Fight', ['Bo Fight'], ['2011-05-18'], ['tmdb' => ['770735']], true, $series);
        yield "the file's own name is proof on a night of two episodes" => [ShownAs::Another, $bo, self::episode('Barefoot Pedaler', '2011-05-18', ['tmdb' => ['770736']])];
    }

    /** @return array<string, true> */
    private static function keys(string ...$names): array
    {
        return array_fill_keys(array_map(static fn(string $name): string => EpisodeName::read($name)->key, $names), true);
    }

    #[DataProvider('shown')]
    public function testHowAFileIsShown(ShownAs $expected, ?HeldEpisode $held, ?ServerEpisode $shown): void
    {
        self::assertSame($expected, ShownAs::of($held, $shown));
    }

    public function testAFileThatTurnsWrongIsAResultOfItsOwn(): void
    {
        self::assertSame(OrderResult::BecomesWrong, OrderResult::of(ShownAs::Right, ShownAs::Another));
        self::assertSame(OrderResult::BecomesUnmatched, OrderResult::of(ShownAs::Right, ShownAs::Unmatched));
        self::assertSame(OrderResult::StaysWrong, OrderResult::of(ShownAs::Another, ShownAs::Another));
        self::assertSame(OrderResult::StaysUnmatched, OrderResult::of(ShownAs::Unmatched, ShownAs::Unmatched));
        self::assertSame(OrderResult::BecomesRight, OrderResult::of(ShownAs::Unmatched, ShownAs::Right));
        self::assertSame(
            [OrderResult::BecomesWrong, OrderResult::BecomesUnmatched, OrderResult::StaysWrong, OrderResult::StaysUnmatched],
            array_values(array_filter(OrderResult::cases(), static fn(OrderResult $result): bool => $result->notRight())),
        );
        self::assertSame([OrderResult::BecomesWrong, OrderResult::BecomesUnmatched], array_values(array_filter(OrderResult::cases(), static fn(OrderResult $result): bool => $result->worse())));
    }

    public function testAnEpisodeUnderAnOlderGuidIsTheSameOne(): void
    {
        $listed = new ServerEpisode('', 1, 1, 'plex://episode/new', 'Act 1', ids: ['tvdb' => ['181895']]);

        self::assertTrue((new ServerEpisode('5', 1, 1, 'plex://episode/old', 'Ahiru', ids: ['tvdb' => ['181895']]))->isSameAs($listed));
        self::assertFalse((new ServerEpisode('5', 1, 1, 'plex://episode/old', 'Ahiru', ids: ['tvdb' => ['2']]))->isSameAs($listed));
        self::assertFalse((new ServerEpisode('5', 1, 1, 'local://5', 'Episode 1'))->isSameAs($listed));
        self::assertTrue((new ServerEpisode('5', 1, 1, 'local://5', 'Episode 1'))->isSameAs(null));
        self::assertFalse($listed->isSameAs(null));
    }

    /** @param array<string, list<string>> $ids */
    private static function episode(string $title, string $date, array $ids): ServerEpisode
    {
        return new ServerEpisode('1', 1, 1, 'plex://episode/1', $title, $date, $ids);
    }
}
