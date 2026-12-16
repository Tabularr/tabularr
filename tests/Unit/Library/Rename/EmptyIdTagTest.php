<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Library\Rename\EmptyIdTag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** {@see EmptyIdTag} leaves out an ID tag that holds no ID, with its space, and changes no other name. */
final class EmptyIdTagTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'a tag that ends the name' => ['Hunter x Hunter (1999) {tvdb-79076} {tmdb-}', 'Hunter x Hunter (1999) {tvdb-79076}'];
        yield 'a tag between two others' => ['Show (2020) {tvdb-1} {tmdb-} {imdb-tt0111161}', 'Show (2020) {tvdb-1} {imdb-tt0111161}'];
        yield 'every tag empty' => ['Show (2020) {tvdb-} {tmdb-}', 'Show (2020)'];
        yield 'a tag that opens the name' => ['{imdb-} Film (2020)', 'Film (2020)'];
        yield 'the spelling of Jellyfin' => ['Film (2020) [tmdbid-]', 'Film (2020)'];
        yield 'the spelling of Emby' => ['Film (2020) [imdbid=]', 'Film (2020)'];
        yield 'parentheses and capitals' => ['Film (2020) (TMDb-)', 'Film (2020)'];
        yield 'the ID of another site' => ['Show (2020) {tvmaze-} [anidb-]', 'Show (2020)'];
        yield 'a space where the ID stands' => ['Show (2020) {tmdb- }', 'Show (2020)'];
        yield 'no dot is left at the end, which Windows keeps in no folder name' => ['S.W.A.T. {tmdb-}', 'S.W.A.T'];
        yield 'a name that is only the tag stays, because a folder needs a name' => ['{tmdb-}', '{tmdb-}'];
        yield 'a tag that holds an ID' => ['Show (2020) {tvdb-1} [tmdbid=2] (imdb-tt0111161)', 'Show (2020) {tvdb-1} [tmdbid=2] (imdb-tt0111161)'];
        yield 'a name with no tag keeps its ending' => ['S.W.A.T.', 'S.W.A.T.'];
        yield 'another tag' => ['Show (2020) {edition-} [1080p]', 'Show (2020) {edition-} [1080p]'];
        yield 'a tag that closes as another opens' => ['Show {tmdb-]', 'Show {tmdb-]'];
    }

    #[DataProvider('names')]
    public function testOnlyATagWithNoIdIsLeftOut(string $name, string $expected): void
    {
        self::assertSame($expected, EmptyIdTag::leftOut($name));
    }
}
