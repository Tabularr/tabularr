<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\SubtitleLanguageFromName;
use App\MediaProcessing\Subtitles\Fixing\OcrMisreadings;
use App\MediaProcessing\Subtitles\Fixing\RepairLanguageFromName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The language a subtitle's file name claims, which Fix Subtitles repairs a text by where the text
 * cannot say its own, and which the New Subtitles page reads from a row's file name, so both give
 * one file the same list of repairs.
 */
final class RepairLanguageFromNameTest extends TestCase
{
    /** @return iterable<string, array{string, ?string, string}> */
    public static function names(): iterable
    {
        yield 'English' => ['Movie (2020).en.srt', 'eng', 'eng'];
        yield 'Middle English, which release writers tag English with' => ['Movie (2020).enm.srt', 'eng', 'eng'];
        yield 'French' => ['Movie (2020).fr.srt', 'fra', 'fra'];
        yield 'Spanish' => ['Movie (2020).es.forced.srt', 'spa', 'spa'];
        yield 'Italian, which has no list' => ['Movie (2020).it.srt', 'ita', ''];
        yield 'no language' => ['Movie (2020).srt', null, ''];
        yield 'a track Fix Embedded Subtitles copies, by its three-letter tag' => ['Movie (2020)_track3_[swe].srt', 'swe', 'swe'];
        yield 'a track the page names, by its two-letter tag' => ['video_track3_[en].srt', 'eng', 'eng'];
        yield 'a track with no tag' => ['video_track3_[].srt', null, ''];
    }

    #[DataProvider('names')]
    public function testTheNameGivesTheLanguageAndItsList(string $name, ?string $language, string $list): void
    {
        $languages = new LanguageUtils();
        $fromName = new RepairLanguageFromName(new SubtitleLanguageFromName($languages, new LanguageMatcher($languages)), $languages);

        self::assertSame($language, $fromName->languageOf($name));
        self::assertSame($list, OcrMisreadings::listLanguage($fromName->languageOf($name)));
    }
}
