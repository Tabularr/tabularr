<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\NfoIds;

use App\MetadataProvider\NfoIds\NfoIdConflict;
use App\MetadataProvider\NfoIds\NfoIdJudgment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which ids of an NFO file may anchor, against what the managers and servers name. */
final class NfoIdJudgmentTest extends TestCase
{
    /** @return iterable<string, array{array<string, array<string, string>>, array<string, string>, array<string, string>, list<string>}> */
    public static function judgments(): iterable
    {
        $file = ['tmdb' => '1', 'tvdb' => '2', 'imdb' => 'tt3'];
        yield 'no source names anything' => [[], $file, $file, []];
        yield 'the manager names other kinds alone' => [['servarr' => ['imdb' => 'tt3']], $file, $file, []];
        yield 'an IMDb id in another case agrees' => [['servarr' => ['imdb' => 'TT3']], $file, $file, []];
        yield 'the manager differs' => [['servarr' => ['tvdb' => '9']], $file, [], ['tvdb 2 servarr 9']];
        yield 'the manager differs and a server agrees' => [['servarr' => ['tvdb' => '9'], 'plex' => ['tmdb' => '1', 'tvdb' => '2']], $file, [], ['tvdb 2 servarr 9']];
        yield 'the manager agrees in one kind and differs in another' => [['servarr' => ['tvdb' => '2', 'tmdb' => '8']], $file, ['tvdb' => '2', 'imdb' => 'tt3'], ['tmdb 1 servarr 8']];
        yield 'the manager agrees and a server differs' => [['servarr' => ['tvdb' => '2'], 'plex' => ['tmdb' => '8']], $file, ['tvdb' => '2', 'imdb' => 'tt3'], ['tmdb 1 plex 8']];
        yield 'a server differs' => [['plex' => ['tmdb' => '8']], $file, [], ['tmdb 1 plex 8']];
        yield 'one server differs and another agrees in another kind' => [['plex' => ['tmdb' => '8'], 'emby' => ['tvdb' => '2']], $file, ['tvdb' => '2', 'imdb' => 'tt3'], ['tmdb 1 plex 8']];
        yield 'a later server that agrees does not outweigh the first' => [['plex' => ['tmdb' => '8'], 'emby' => ['tmdb' => '1']], $file, ['tvdb' => '2', 'imdb' => 'tt3'], ['tmdb 1 plex 8']];
        yield 'a later server that differs does not outweigh the first' => [['plex' => ['tmdb' => '1'], 'emby' => ['tmdb' => '8']], $file, $file, []];
    }

    public function testTheFoldersTokenIsShownWhereItDiffersAndNoSourceNamesItsKind(): void
    {
        self::assertSame(['tmdb 1 folder 8', 'imdb TT3 folder tt9'], self::withFolder([], '/movies/Film {tmdb-8} {imdb-tt9}'));
        self::assertSame(['imdb TT3 folder tt9'], self::withFolder(['plex' => ['tmdb' => '1']], '/movies/Film {tmdb-8} {imdb-tt9}'));
        self::assertSame([], self::withFolder([], '/movies/Film {tmdb-1} {imdb-tt3} {tvdb-5}'));
        self::assertSame([], self::withFolder([], '/movies/Film'));
    }

    /**
     * @param array<string, array<string, string>> $idsBySource
     * @param array<string, string> $fileIds
     * @param array<string, string> $usable
     * @param list<string> $conflicts
     */
    #[DataProvider('judgments')]
    public function testWhatMayAnchorAndWhatIsShown(array $idsBySource, array $fileIds, array $usable, array $conflicts): void
    {
        $judgment = NfoIdJudgment::of($idsBySource, $fileIds);

        self::assertSame($usable, $judgment->usable);
        self::assertSame($conflicts, self::told($judgment->conflicts));
    }

    /**
     * @param array<string, array<string, string>> $idsBySource
     * @return list<string>
     */
    private static function withFolder(array $idsBySource, string $path): array
    {
        return self::told(NfoIdJudgment::withFolder($idsBySource, ['tmdb' => '1', 'imdb' => 'TT3'], $path));
    }

    /**
     * @param list<NfoIdConflict> $conflicts
     * @return list<string>
     */
    private static function told(array $conflicts): array
    {
        return array_map(
            static fn(NfoIdConflict $conflict): string => implode(' ', [$conflict->scheme->value, $conflict->fileId, $conflict->source, $conflict->sourceId]),
            $conflicts,
        );
    }
}
