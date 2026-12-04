<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Exclusions;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Model\TitleFolderException;
use App\Library\Exclusions\HiddenPathRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HiddenPathRuleTest extends TestCase
{
    private function rule(): HiddenPathRule
    {
        return new HiddenPathRule([
            new Library('tv', 'TV', '', [new LibraryPath('/media/tv', 'tv', 1, null, false)]),
            new Library('music', 'Music', '', [new LibraryPath('/media/music', 'music', 2, null, false)]),
            new Library('anime', 'Anime', '', [new LibraryPath('/home/me/.media/Anime', 'tv', 1, null, false)]),
            new Library('drive', 'Drive', '', [new LibraryPath('T:/', 'movie', 1, null, false)]),
        ]);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function files(): iterable
    {
        yield 'a dot-named title' => ['/media/tv/.hack SIGN/Season 01/ep.mkv', false];
        yield 'a title of dots' => ['/media/tv/...And Justice for All (1979)/film.mkv', false];
        yield 'a library under a dot folder' => ['/home/me/.media/Anime/Show/ep.mkv', false];
        yield 'a dot folder inside a title' => ['/media/tv/Show/.actors/actor.jpg', true];
        yield 'a dot file inside a title' => ['/media/tv/Show/._ep.mkv', true];
        yield 'a dot file at the title level' => ['/media/tv/.DS_Store', true];
        yield 'a dot artist at a grouping level' => ['/media/music/.38 Special/Album/track.flac', false];
        yield 'a dot album at the title level' => ['/media/music/Artist/.5: The Gray Chapter/track.flac', false];
        yield 'a dot folder inside an album' => ['/media/music/Artist/Album/.covers/front.jpg', true];
        yield 'a dot title at a drive root' => ['T:/.45 (2006)/film.mkv', false];
        yield 'a file no library owns' => ['/elsewhere/.cache/file.mkv', true];
        yield 'no dot at all' => ['/media/tv/Show/ep.mkv', false];
    }

    #[DataProvider('files')]
    public function testAFileIsHiddenOnlyForADotNameBelowTheTitleLevel(string $path, bool $hidden): void
    {
        $this->assertSame($hidden, $this->rule()->hidesFile($path));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function directories(): iterable
    {
        yield 'a dot-named title' => ['/media/tv/.hack SIGN', false];
        yield 'a folder inside a dot-named title' => ['/media/tv/.hack SIGN/Season 01', false];
        yield 'a dot folder inside a title' => ['/media/tv/Show/.actors', true];
        yield 'a dot artist at a grouping level' => ['/media/music/.38 Special', false];
        yield 'the root under a dot folder' => ['/home/me/.media/Anime', false];
        yield 'a dot folder no library owns' => ['/elsewhere/.cache', true];
    }

    #[DataProvider('directories')]
    public function testADirectoryIsHiddenOnlyInsideATitle(string $path, bool $hidden): void
    {
        $this->assertSame($hidden, $this->rule()->hidesDirectory($path));
    }

    /** One owner memo serves a folder's files, and a sibling in another library is not misread. */
    public function testTheOwnerOfOneFolderIsNotReusedForAnother(): void
    {
        $rule = $this->rule();

        $this->assertFalse($rule->hidesFile('/media/tv/.hack SIGN/ep1.mkv'));
        $this->assertFalse($rule->hidesFile('/media/tv/.hack SIGN/ep2.mkv'));
        $this->assertTrue($rule->hidesFile('/elsewhere/.hack SIGN/ep1.mkv'));
    }

    /**
     * A title folder exception moves the title level the rule judges from.
     *
     * Under `Kids`, a dot-named show is a title. In a "This folder" exception on a path set one
     * folder down, a dot folder directly inside it is inside the title.
     */
    public function testATitleFolderExceptionMovesTheTitleLevel(): void
    {
        $rule = new HiddenPathRule([
            new Library('tv', 'TV', '', [
                new LibraryPath('/media/tv', 'tv', 1, null, false, titleFolderExceptions: [new TitleFolderException('Kids', 1)]),
                new LibraryPath('/media/deep', 'tv', 2, null, false, titleFolderExceptions: [new TitleFolderException('Loose', 0)]),
            ]),
        ]);

        $this->assertSame(
            [false, true, false, true, false],
            [
                $rule->hidesFile('/media/tv/Kids/.hack SIGN/Season 01/ep.mkv'),
                $rule->hidesFile('/media/tv/Show/.hack SIGN/ep.mkv'),
                $rule->hidesDirectory('/media/tv/Kids/.hack SIGN'),
                $rule->hidesFile('/media/deep/Loose/.actors/actor.jpg'),
                $rule->hidesFile('/media/deep/Drama/.hack SIGN/ep.mkv'),
            ],
        );
    }
}
