<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrCatalog;
use PHPUnit\Framework\TestCase;

/** Covers {@see ServarrCatalog}: an item comes back as it went in, one at a time. */
final class ServarrCatalogTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function movie(): array
    {
        return [
            'id' => 7,
            'path' => '/media/Movies/Amélie (2001)',
            'title' => 'Le Fabuleux Destin d’Amélie Poulain',
            'overview' => "A \"quoted\" line\nwith a slash / and a backslash \\.",
            'year' => 2001,
            'monitored' => true,
            'certification' => null,
            'runtime' => 0,
            'ratings' => ['imdb' => ['votes' => 812345, 'value' => 8.3, 'type' => 'user'], 'tmdb' => ['value' => 7.0]],
            'originalLanguage' => ['id' => 2, 'name' => 'French'],
            'alternateTitles' => ['Amelie', 'アメリ'],
            'images' => [['coverType' => 'poster'], ['coverType' => 'fanart']],
            'genres' => [],
            'tags' => [3, 11],
        ];
    }

    public function testAnItemComesBackWithEveryValueAndTypeItWentInWith(): void
    {
        $catalog = ServarrCatalog::fromItems(['/media/Movies/Amélie (2001)' => self::movie()]);

        // assertSame compares types, so a 7.0 that came back as 7 fails it.
        self::assertSame(self::movie(), $catalog->get('/media/Movies/Amélie (2001)'));
    }

    public function testAKeyNothingIsStoredUnderIsNull(): void
    {
        $catalog = ServarrCatalog::fromItems(['/media/Movies/One' => ['id' => 1]]);

        self::assertNull($catalog->get('/media/Movies/Two'));
        self::assertNull((new ServarrCatalog())->get('/media/Movies/One'));
    }

    public function testAddingUnderAKeyAlreadyHeldReplacesTheItem(): void
    {
        $catalog = new ServarrCatalog();
        self::assertTrue($catalog->add('/media/Movies/One', ['id' => 1, 'title' => 'First']));
        self::assertTrue($catalog->add('/media/Movies/One', ['id' => 2, 'title' => 'Second']));

        self::assertCount(1, $catalog);
        self::assertSame(['id' => 2, 'title' => 'Second'], $catalog->get('/media/Movies/One'));
    }

    public function testKeysAndItemsKeepTheOrderTheItemsArrivedIn(): void
    {
        $catalog = new ServarrCatalog();
        $catalog->add('/media/Movies/Zeta', ['id' => 3]);
        $catalog->add('/media/Movies/Alpha', ['id' => 1]);
        $catalog->add('2001', ['id' => 2]);

        self::assertSame(['/media/Movies/Zeta', '/media/Movies/Alpha', '2001'], $catalog->pathKeys());
        self::assertSame(
            ['/media/Movies/Zeta' => ['id' => 3], '/media/Movies/Alpha' => ['id' => 1], '2001' => ['id' => 2]],
            iterator_to_array($catalog->items()),
        );
        self::assertCount(3, $catalog);
    }

    public function testAnItemThatCannotBeEncodedIsRefusedAndNothingIsStored(): void
    {
        $catalog = ServarrCatalog::fromItems(['/media/Movies/Kept' => ['id' => 1]]);

        self::assertFalse($catalog->add('/media/Movies/Broken', ['id' => 2, 'title' => "\xB1\x31"]));
        self::assertFalse($catalog->add('/media/Movies/Kept', ['id' => 3, 'runtime' => INF]));

        self::assertNull($catalog->get('/media/Movies/Broken'));
        self::assertSame(['id' => 1], $catalog->get('/media/Movies/Kept'), 'A refused replacement leaves the held item.');
        self::assertSame(['/media/Movies/Kept'], $catalog->pathKeys());
    }
}
