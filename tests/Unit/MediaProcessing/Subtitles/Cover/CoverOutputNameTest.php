<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cover;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Cover\CoverOutputName;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CoverOutputNameTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'two-letter code' => ['/tv/Show/Show - S01E01.en.srt', '/tv/Show/Show - S01E01.en.ass'];
        yield 'three-letter code' => ['/tv/Show/Show - S01E01.eng.srt', '/tv/Show/Show - S01E01.en.ass'];
        yield 'flags kept in the namer\'s order' => ['/tv/Show/Show - S01E01.en.sdh.forced.srt', '/tv/Show/Show - S01E01.en.forced.sdh.ass'];
        yield 'forced kept' => ['/tv/Show/Show - S01E01.en.forced.srt', '/tv/Show/Show - S01E01.en.forced.ass'];
        yield 'commentary kept' => ['/tv/Show/Show - S01E01.en.commentary.srt', '/tv/Show/Show - S01E01.en.commentary.ass'];
        yield 'default dropped' => ['/tv/Show/Show - S01E01.en.default.srt', '/tv/Show/Show - S01E01.en.ass'];
        yield 'region kept' => ['/tv/Show/Show - S01E01.pt-BR.srt', '/tv/Show/Show - S01E01.pt-BR.ass'];
        yield 'dotted stem' => ['/tv/Show/Show.S01E01.1080p.en.srt', '/tv/Show/Show.S01E01.1080p.en.ass'];
        yield 'no language' => ['/tv/Show/Show - S01E01.srt', '/tv/Show/Show - S01E01.ass'];
        yield 'a flag alone' => ['/tv/Show/Show - S01E01.sdh.srt', '/tv/Show/Show - S01E01.sdh.ass'];
    }

    #[DataProvider('names')]
    public function testTheCoverIsNamedAfterTheVideoTheLanguageAndTheFlags(string $subtitle, string $cover): void
    {
        self::assertSame($cover, (new CoverOutputName(new SubtitleNameParser(new LanguageUtils())))->pathFor($subtitle));
    }

    /** A full and a forced subtitle of one language write two covers, not one after the other. */
    public function testAFullAndAForcedSubtitleOfOneLanguageWriteTwoCovers(): void
    {
        $names = new CoverOutputName(new SubtitleNameParser(new LanguageUtils()));

        self::assertNotSame($names->pathFor('/tv/Show/Show - S01E01.en.srt'), $names->pathFor('/tv/Show/Show - S01E01.en.forced.srt'));
    }
}
