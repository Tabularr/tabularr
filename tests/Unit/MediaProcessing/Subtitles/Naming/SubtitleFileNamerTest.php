<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Naming;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNameChoice;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNamer;
use App\MediaProcessing\Subtitles\Naming\SubtitleFlagChoice;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameChange;
use App\MediaProcessing\Subtitles\Naming\SubtitleRoleChoice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubtitleFileNamerTest extends TestCase
{
    private const string VIDEO = 'Harbor Lights - S01E04 - The Tide Table [WEBDL-1080p]';

    public function testComposeWritesTheLanguageThenTheTagsInTheOrderMediaServersRead(): void
    {
        self::assertSame('Show.en.forced.sdh.commentary.default.srt', SubtitleFileNamer::compose('Show', 'en', true, true, true, true, 'srt'));
        self::assertSame('Show.srt', SubtitleFileNamer::compose('Show', '', false, false, false, false, 'srt'));
    }

    public function testKeepBothPutsTheCounterAfterTheStemAndBeforeTheTags(): void
    {
        self::assertSame('Show.1.en.sdh.srt', SubtitleFileNamer::numbered('Show.en.sdh.srt', 'Show', 1));
        self::assertSame('Show.12.srt', SubtitleFileNamer::numbered('Show.srt', 'Show', 12));
    }

    /** @return iterable<string, array{string, SubtitleNameChange, string}> */
    public static function renames(): iterable
    {
        $sdh = new SubtitleNameChange(sdh: SubtitleFlagChoice::On);
        yield 'SDH added after the language' => [self::VIDEO . '.en.srt', $sdh, self::VIDEO . '.en.sdh.srt'];
        yield 'None clears forced and leaves SDH' => [self::VIDEO . '.en.forced.sdh.srt', new SubtitleNameChange(role: SubtitleRoleChoice::None), self::VIDEO . '.en.sdh.srt'];
        yield 'Forced keeps SDH' => [self::VIDEO . '.en.sdh.srt', new SubtitleNameChange(role: SubtitleRoleChoice::Forced), self::VIDEO . '.en.forced.sdh.srt'];
        yield 'SDH off clears the tag' => [self::VIDEO . '.en.sdh.srt', new SubtitleNameChange(sdh: SubtitleFlagChoice::Off), self::VIDEO . '.en.srt'];
        yield 'a new language' => [self::VIDEO . '.en.srt', new SubtitleNameChange(language: 'es'), self::VIDEO . '.es.srt'];
        yield 'Default writes no tag' => [self::VIDEO . '.en.srt', new SubtitleNameChange(role: SubtitleRoleChoice::Default), self::VIDEO . '.en.srt'];
        yield 'a default tag kept' => [self::VIDEO . '.en.default.srt', new SubtitleNameChange(language: 'fr'), self::VIDEO . '.fr.default.srt'];
        yield 'Forced drops the default tag' => [self::VIDEO . '.en.default.srt', new SubtitleNameChange(role: SubtitleRoleChoice::Forced), self::VIDEO . '.en.forced.srt'];
        yield 'a region kept' => [self::VIDEO . '.pt-BR.srt', $sdh, self::VIDEO . '.pt-BR.sdh.srt'];
        yield 'a release name matched to the video' => ['Harbor.Lights.S01E04.720p.eng.srt', $sdh, self::VIDEO . '.en.sdh.srt'];
        yield 'a release name kept' => ['Harbor.Lights.S01E04.720p.eng.srt', new SubtitleNameChange(sdh: SubtitleFlagChoice::On, fileName: SubtitleFileNameChoice::Keep), 'Harbor.Lights.S01E04.720p.en.sdh.srt'];
        yield 'a commentary tag kept' => [self::VIDEO . '.en.commentary.srt', new SubtitleNameChange(language: 'fr'), self::VIDEO . '.fr.commentary.srt'];
        yield 'commentary off drops the tag' => [self::VIDEO . '.en.commentary.srt', new SubtitleNameChange(commentary: SubtitleFlagChoice::Off), self::VIDEO . '.en.srt'];
        yield 'commentary on adds no tag' => [self::VIDEO . '.en.srt', new SubtitleNameChange(commentary: SubtitleFlagChoice::On, fileName: SubtitleFileNameChoice::Keep), self::VIDEO . '.en.srt'];
        yield 'AD, original and a title leave a kept name alone' => ['Harbor.Lights.S01E04.720p.eng.srt', new SubtitleNameChange(ad: SubtitleFlagChoice::On, original: SubtitleFlagChoice::On, title: 'English', fileName: SubtitleFileNameChoice::Keep), 'Harbor.Lights.S01E04.720p.eng.srt'];
        yield 'nothing asked on a kept name' => ['Harbor.Lights.S01E04.720p.eng.srt', new SubtitleNameChange(fileName: SubtitleFileNameChoice::Keep), 'Harbor.Lights.S01E04.720p.eng.srt'];
        yield 'the extension spelled as it was' => [self::VIDEO . '.en.SRT', $sdh, self::VIDEO . '.en.sdh.SRT'];
        yield 'a descriptor kept before the language' => [self::VIDEO . '.en.Signs & Songs.ass', new SubtitleNameChange(), self::VIDEO . '.Signs & Songs.en.ass'];
        yield 'a Keep Both counter kept' => [self::VIDEO . '.2.en.srt', $sdh, self::VIDEO . '.2.en.sdh.srt'];
        yield 'a descriptor kept on a kept name' => [self::VIDEO . '.Signs.en.ass', new SubtitleNameChange(role: SubtitleRoleChoice::Forced, fileName: SubtitleFileNameChoice::Keep), self::VIDEO . '.Signs.en.forced.ass'];
    }

    #[DataProvider('renames')]
    public function testRename(string $fileName, SubtitleNameChange $change, string $expected): void
    {
        self::assertSame($expected, $this->namer()->rename($fileName, self::VIDEO, $change));
    }

    public function testTheStemAKeepBothCounterFollows(): void
    {
        self::assertSame(self::VIDEO, $this->namer()->stem('x.en.srt', self::VIDEO, SubtitleFileNameChoice::MatchVideo));
        self::assertSame('Harbor.Lights.S01E04.720p', $this->namer()->stem('Harbor.Lights.S01E04.720p.eng.srt', self::VIDEO, SubtitleFileNameChoice::Keep));
    }

    private function namer(): SubtitleFileNamer
    {
        return new SubtitleFileNamer(new SubtitleNameParser(new LanguageUtils()));
    }
}
