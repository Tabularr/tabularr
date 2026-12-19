<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Checks;

use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Checks\ExistingSubtitlesListed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The line under List Existing Subtitles says how many external and embedded subtitles of the
 * library are listed and which ones were left out, in whole sentences for one subtitle and for
 * many.
 */
final class ExistingSubtitlesListedTest extends TestCase
{
    /** @return iterable<string, array{0: ExistingSubtitlesListed, 1: string}> */
    public static function answers(): iterable
    {
        yield 'one library with external subtitles listed and embedded ones left out' => [
            new ExistingSubtitlesListed('Chinese Shows', 40, 0, 0, 0, 51806),
            NameMark::fromStars('40 external subtitles of Chinese Shows are listed on the *New Subtitles* page. 51,806 embedded subtitles were left out.'),
        ];
        yield 'files and tracks listed, and two reasons' => [
            new ExistingSubtitlesListed('Anime Shows', 1284, 12, 1000, 0, 0),
            NameMark::fromStars('1,284 external and 12 embedded subtitles of Anime Shows are listed on the *New Subtitles* page. 1,000 subtitles in other languages were left out.'),
        ];
        yield 'one of each' => [
            new ExistingSubtitlesListed('Movies', 1, 0, 0, 1, 0),
            NameMark::fromStars('1 external subtitle of Movies is listed on the *New Subtitles* page. 1 subtitle that names no language was left out.'),
        ];
        yield 'one in another language' => [
            new ExistingSubtitlesListed('Movies', 0, 1, 1, 0, 0),
            NameMark::fromStars('1 embedded subtitle of Movies is listed on the *New Subtitles* page. 1 subtitle in another language was left out.'),
        ];
        yield 'three reasons' => [
            new ExistingSubtitlesListed('Movies', 2, 1, 2, 3, 4),
            NameMark::fromStars('2 external and 1 embedded subtitles of Movies are listed on the *New Subtitles* page. 2 subtitles in other languages, 3 subtitles that name no language, and 4 embedded subtitles were left out.'),
        ];
        yield 'two reasons of one each' => [
            new ExistingSubtitlesListed('Movies', 3, 0, 1, 0, 1),
            NameMark::fromStars('3 external subtitles of Movies are listed on the *New Subtitles* page. 1 subtitle in another language and 1 embedded subtitle were left out.'),
        ];
        yield 'nothing new' => [
            new ExistingSubtitlesListed('Movies', 0, 0, 0, 0, 0),
            NameMark::fromStars('No new subtitle of Movies is listed, because the *New Subtitles* page lists every one of them already or the settings above leave them out.'),
        ];
        yield 'every library' => [
            new ExistingSubtitlesListed('', 7, 0, 0, 0, 2, everyLibrary: true),
            NameMark::fromStars('7 external subtitles of all libraries are listed on the *New Subtitles* page. 2 embedded subtitles were left out.'),
        ];
    }

    /** All Libraries adds up what each library listed and left out. */
    public function testEveryLibraryAddsUpEachLibrary(): void
    {
        $sum = ExistingSubtitlesListed::ofEveryLibrary([
            new ExistingSubtitlesListed('Movies', 1, 2, 3, 4, 5),
            new ExistingSubtitlesListed('Series', 10, 20, 30, 40, 50),
        ]);

        self::assertEquals(new ExistingSubtitlesListed('', 11, 22, 33, 44, 55, everyLibrary: true), $sum);
        self::assertEquals(new ExistingSubtitlesListed('', 0, 0, 0, 0, 0, everyLibrary: true), ExistingSubtitlesListed::ofEveryLibrary([]));
    }

    #[DataProvider('answers')]
    public function testTheLineUnderTheButton(ExistingSubtitlesListed $listed, string $sentence): void
    {
        self::assertSame($sentence, $listed->sentence());
    }
}
