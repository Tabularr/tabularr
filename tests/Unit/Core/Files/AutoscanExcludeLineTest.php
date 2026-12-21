<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TrashDirectoryNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The exclude line the manual's Staged Files page and docs/MEDIA_SERVERS.md give for Autoscan leaves out
 * every hidden folder Tabularr writes in a library, and nothing of a person's own.
 *
 * A person copies the line into Autoscan's `config.yml`, and Autoscan matches each pattern against the
 * whole path of a file that appears, so a folder the line misses makes Autoscan ask the media server for a
 * library scan of the title's folder each time a task writes there. Go's regular expressions and PHP's
 * agree on everything the line uses, which is a group of alternatives, a class, a count, and an anchor.
 */
final class AutoscanExcludeLineTest extends TestCase
{
    private const string MANUAL = 'site/content/manual/tasks/staged-files.md';

    private const string GUIDE = 'docs/MEDIA_SERVERS.md';

    public function testTheManualAndTheGuideGiveTheSameLine(): void
    {
        self::assertSame(self::lineIn(self::MANUAL), self::lineIn(self::GUIDE));
    }

    /** @return iterable<string, array{string}> */
    public static function tabularrsHiddenFolders(): iterable
    {
        $title = '/mnt/media/Series/Show (2020)/Season 01';
        $video = 'Show - S01E01.mkv';
        yield 'a file that waits in .tmp' => [$title . '/' . TempDirectoryNames::OUTPUT . '/' . TempDirectoryNames::waitingName('Show - S01E01', '.' . TempDirectoryNames::uniqueSegment() . '.mkv')];
        yield 'the .tmp folder itself' => [$title . '/' . TempDirectoryNames::OUTPUT];
        yield 'a file in the trash' => [$title . '/' . TrashDirectoryNames::DIRECTORY . '/SplitMultiEpisodeFile/' . $video];
        yield 'the trash folder itself' => [$title . '/' . TrashDirectoryNames::DIRECTORY];
        $trading = TempDirectoryNames::tradingNamesFolder($title, TempDirectoryNames::uniqueSegment());
        yield 'a file that waits while files trade names' => [$trading . '/' . TempDirectoryNames::waitingNameOf($title . '/' . $video)];
        yield 'the folder files wait in while they trade names' => [$trading];
        yield 'a trading names folder whose mark is all digits' => [TempDirectoryNames::tradingNamesFolder($title, '01234567') . '/' . $video];
    }

    #[DataProvider('tabularrsHiddenFolders')]
    public function testTheLineLeavesOutEveryHiddenFolderTabularrWrites(string $path): void
    {
        self::assertSame(1, preg_match(self::pattern(), $path), $path);
    }

    /** @return iterable<string, array{string}> */
    public static function aPersonsOwnNames(): iterable
    {
        $title = '/mnt/media/Series/Show (2020)/Season 01';
        yield 'a video' => [$title . '/Show - S01E01.mkv'];
        yield 'a folder whose name ends with tmp' => ['/mnt/media/Movies/Laptmp (2020)/Laptmp (2020).mkv'];
        yield 'a folder whose name is tmp without a dot' => ['/mnt/media/tmp/Movie (2020)/Movie (2020).mkv'];
        yield 'a hidden folder whose name starts with tmp' => ['/mnt/media/Movies/.tmpfiles/Movie (2020).mkv'];
        yield 'a file whose name ends with .tmp' => ['/mnt/media/Movies/Movie (2020)/Movie (2020).tmp'];
        yield 'a folder whose name holds .trash after other letters' => ['/mnt/media/Movies/Movie.trash (2020)/Movie.trash (2020).mkv'];
        yield 'a folder whose name ends with trading-names' => ['/mnt/media/Movies/My.trading-names/Movie (2020).mkv'];
        yield 'a folder of other letters before .trading-names' => ['/mnt/media/Movies/.notamark.trading-names/Movie (2020).mkv'];
        yield 'a hidden folder of eight hex characters and more' => ['/mnt/media/Movies/.0123abcd.trading-namesx/Movie (2020).mkv'];
        yield 'a file named for trading names' => ['/mnt/media/Movies/Movie (2020)/.0123abcd.trading-names.mkv'];
    }

    #[DataProvider('aPersonsOwnNames')]
    public function testTheLineKeepsEveryNameOfAPersonsOwn(string $path): void
    {
        self::assertSame(0, preg_match(self::pattern(), $path), $path);
    }

    /** The line's regular expression as PHP reads it, with the delimiters Go does not take. */
    private static function pattern(): string
    {
        return '#' . str_replace('#', '\#', self::lineIn(self::MANUAL)) . '#';
    }

    /** The one pattern in single quotes that starts with a slash and a dot, as the exclude line does, in the file. */
    private static function lineIn(string $file): string
    {
        $text = (string) file_get_contents(dirname(__DIR__, 4) . '/' . $file);
        self::assertSame(1, preg_match_all("#'(/\\\\\\.\\([^'\\n]+)'#", $text, $match), $file . ' holds one exclude line.');

        return $match[1][0];
    }
}
