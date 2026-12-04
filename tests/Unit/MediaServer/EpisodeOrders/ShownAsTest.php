<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Library\EpisodeGuard\HeldEpisode;
use App\MediaServer\EpisodeOrders\OrderResult;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ShownAs;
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
