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
        yield 'the dash before a tag that ends the name' => ['Show (2020) - {tmdb-}', 'Show (2020)'];
        yield 'one dash stays between what stands around the tag' => ['Show (2020) - {tmdb-} - {tvdb-1}', 'Show (2020) - {tvdb-1}'];
        yield 'dots between the parts of the name' => ['Show.2020.{tmdb-}.{tvdb-1}', 'Show.2020.{tvdb-1}'];
        yield 'underscores between the parts of the name' => ['Show_(2020)_{tmdb-}_{tvdb-1}_{imdb-}', 'Show_(2020)_{tvdb-1}'];
        yield 'a hyphen without spaces' => ['Show-{tmdb-}', 'Show'];
        yield 'a hyphen after a title that ends in a dot' => ['Sherlock Jr.-[imdbid=]', 'Sherlock Jr'];
        yield 'a comma' => ['Show (2020), {tmdb-}', 'Show (2020)'];
        yield 'a tag beside another keeps the space before the two' => ['Show (2020) {tmdb-}{tvdb-1}', 'Show (2020) {tvdb-1}'];
        yield 'a tag with no space around it' => ['Show (2020){tmdb-}{tvdb-1}', 'Show (2020){tvdb-1}'];
        yield 'two spaces after the tag' => ['Show (2020) {tmdb-}  {tvdb-1}', 'Show (2020) {tvdb-1}'];
        yield 'a dash after a tag that opens the name' => ['{tmdb-} - Show (2020)', 'Show (2020)'];
        yield 'two empty tags with a dash between them' => ['Show (2020) {tmdb-} - {imdb-} - 1080p', 'Show (2020) - 1080p'];
        yield 'a tag in brackets of its own' => ['Show (2020) [{tmdb-}] ({imdb-})', 'Show (2020)'];
        yield 'a dash that is part of the title' => ['Alchemists of the Dusk Sky- {tmdb-} (2014)', 'Alchemists of the Dusk Sky- (2014)'];
        yield 'a dash that opens the next part' => ['{tmdb-} -Alchemists- (2014)', '-Alchemists- (2014)'];
        yield 'the three dots of a cut title' => ['A Journey Through Another... {tmdb-} (2024)', 'A Journey Through Another... (2024)'];
        yield 'the three dots right before the tag' => ['A Journey Through Another...{tmdb-} (2024)', 'A Journey Through Another... (2024)'];
        yield 'text that only looks like a tag' => ['The MAL- Files (TMDB) [imdb] {mal-content} (2020)', 'The MAL- Files (TMDB) [imdb] {mal-content} (2020)'];
    }

    #[DataProvider('names')]
    public function testOnlyATagWithNoIdIsLeftOut(string $name, string $expected): void
    {
        self::assertSame($expected, EmptyIdTag::leftOut($name));
    }
}
