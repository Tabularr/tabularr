<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Web\Services\SubtitleManager\SubtitleTreeTrack;
use PHPUnit\Framework\TestCase;

final class SubtitleTreeTrackTest extends TestCase
{
    public function testAnExternalFileIsNamedByItsSuffix(): void
    {
        $track = self::track(true, '.en.srt', null, 'English');

        self::assertSame('.en.srt', $track->label());
        self::assertSame('English, .en.srt', $track->chipTitle());
    }

    public function testAnEmbeddedTrackIsNamedByItsNumberAndTitle(): void
    {
        self::assertSame('Track 7, Simplified', self::track(false, 'Simplified', 7, 'Chinese (Simplified)')->label());
        self::assertSame('Chinese (Simplified), Track 7, Simplified', self::track(false, 'Simplified', 7, 'Chinese (Simplified)')->chipTitle());
        self::assertSame('Track 3', self::track(false, '', 3, '')->label());
        self::assertSame('No language, Track 3', self::track(false, '', 3, '')->chipTitle());
        self::assertSame('Track', self::track(false, '', null, '')->label());
    }

    /** The chip of a VobSub file names two of its languages and counts the rest, and its tooltip names every one. */
    public function testAFileWithSeveralLanguagesNamesThemOnItsChip(): void
    {
        self::assertSame('??', self::track(true, '.idx', null, '')->chipCode());
        self::assertSame('en', self::track(true, '.idx', null, 'English', codes: ['en'])->chipCode());
        self::assertSame('en, fr', self::track(true, '.idx', null, 'English, French', codes: ['en', 'fr'])->chipCode());
        $many = self::track(true, '.idx', null, 'English, French, German, Dutch', codes: ['en', 'fr', 'de', 'nl']);
        self::assertSame('en, fr +2', $many->chipCode());
        self::assertSame('English, French, German, Dutch, .idx', $many->chipTitle());
    }

    public function testTheSdhTooltipSaysWhereTheMarkComesFrom(): void
    {
        self::assertSame('Hearing Impaired (SDH), read from the file name', self::track(true, '.en.sdh.srt', null, 'English')->hearingImpairedSource());
        self::assertSame('Hearing Impaired (SDH), read from the track title', self::track(false, 'English SDH', 3, 'English')->hearingImpairedSource());
        self::assertSame('Hearing Impaired (SDH), set by the track\'s flag', self::track(false, 'English', 3, 'English', true)->hearingImpairedSource());
    }

    /** @param list<string>|null $codes */
    private static function track(bool $external, string $name, ?int $number, string $languageName, bool $flag = false, ?array $codes = null): SubtitleTreeTrack
    {
        return new SubtitleTreeTrack(
            key: 'k',
            id: '1-a',
            external: $external,
            name: $name,
            trackNumber: $number,
            fileName: '',
            languageCodes: $codes ?? ($languageName === '' ? [] : ['xx']),
            languageName: $languageName,
            default: false,
            forced: false,
            hearingImpaired: false,
            commentary: false,
            formatLabel: 'SRT',
            cueCount: null,
            imageBased: false,
            readsAsWarning: false,
            statuses: [],
            refusals: [],
            hearingImpairedFlag: $flag,
        );
    }
}
