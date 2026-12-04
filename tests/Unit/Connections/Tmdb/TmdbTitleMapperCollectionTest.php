<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tmdb;

use App\Config\Model\MediaKind;
use App\Connections\Tmdb\TmdbTitleMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The collection a TMDB answer puts a movie in, which a series and a movie outside any have none of. */
final class TmdbTitleMapperCollectionTest extends TestCase
{
    #[DataProvider('answers')]
    public function testTheCollectionIsTheOneTheAnswerNames(MediaKind $kind, mixed $collection, string $expected): void
    {
        $answer = ['id' => 11, 'title' => 'Film', 'name' => 'Show', 'belongs_to_collection' => $collection];

        self::assertSame($expected, TmdbTitleMapper::title($answer, $kind, 'US')->collection);
    }

    /** @return iterable<string, array{MediaKind, mixed, string}> */
    public static function answers(): iterable
    {
        $named = ['id' => 10, 'name' => ' Star Wars Collection ', 'poster_path' => '/a.jpg', 'backdrop_path' => null];
        yield 'a movie in one' => [MediaKind::Movie, $named, 'Star Wars Collection'];
        yield 'a movie in none' => [MediaKind::Movie, null, ''];
        yield 'one with no name' => [MediaKind::Movie, ['id' => 10, 'name' => null], ''];
        yield 'not an object' => [MediaKind::Movie, 'Star Wars Collection', ''];
        yield 'a series' => [MediaKind::Series, $named, ''];
    }
}
