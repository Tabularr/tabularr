<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Core\Utils\LanguageUtils;
use App\Tasks\TrackEdit\Compiler\TrackCompileContext;
use App\Tasks\TrackEdit\Compiler\TrackCompileContextFactory;
use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;
use App\Tasks\TrackEdit\Recipe\V2\NamesRole;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrackCompileContextTest extends TestCase
{
    public function testFormatAliasesAreTrimmedUniqueAndSequential(): void
    {
        $track = $this->stream(format: ' AAC ', commercial: ' ');
        self::assertSame(['AAC'], TrackCompileContext::formatNames($track->source));
        self::assertTrue($this->context()->matchesFormat($track, '  aac  '));
        $unicode = $this->stream(format: 'ÉCLAIR');
        self::assertTrue($this->context()->matchesFormat($unicode, 'éclair'));
        self::assertTrue($this->context()->matchesFormat($unicode, 'ÉCLAIR'));
    }

    public function testLanguageCodeReadsTheCurrentLanguage(): void
    {
        $track = $this->stream(language: 'jpn');
        $context = $this->context();

        self::assertSame('ja', $context->languageCode($track));
        $track->language = 'eng';
        self::assertSame('en', $context->languageCode($track));
    }

    public function testHasNoLanguageMeansBlankOrUnd(): void
    {
        $context = $this->context();

        self::assertTrue($context->hasNoLanguage($this->stream(language: 'und')));
        self::assertTrue($context->hasNoLanguage($this->stream(language: '')));
        self::assertFalse($context->hasNoLanguage($this->stream(language: 'zxx')));
    }

    public function testOriginalMatchesTheTitlesOriginalLanguage(): void
    {
        $japanese = $this->stream(language: 'ja');

        self::assertTrue($this->context('ja')->matchesLanguage($japanese, 'original'));
        self::assertFalse($this->context('en')->matchesLanguage($japanese, 'original'));
        self::assertFalse($this->context(null)->matchesLanguage($japanese, 'original'), 'An unknown original language matches nothing.');
        self::assertTrue($this->context(null)->matchesLanguage($japanese, 'ja'));
    }

    public function testATrackWithNoLanguageMatchesNoItem(): void
    {
        self::assertFalse($this->context('en')->matchesLanguage($this->stream(language: 'und'), 'original'));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function formatNames(): iterable
    {
        yield 'the MediaInfo format' => ['MLP FBA', true];
        yield 'the commercial name' => ['Dolby TrueHD with Dolby Atmos', true];
        yield 'the codec a title shows' => ['TrueHD', true];
        yield 'the full codec a title shows' => ['truehd atmos', true];
        yield 'another format' => ['DTS', false];
    }

    #[DataProvider('formatNames')]
    public function testMatchesFormatByAnyNameOfTheFormat(string $item, bool $expected): void
    {
        $track = $this->stream(format: 'MLP FBA', commercial: 'Dolby TrueHD with Dolby Atmos');

        self::assertSame($expected, $this->context()->matchesFormat($track, $item));
    }

    public function testRolesComeFromTheDetector(): void
    {
        $context = $this->context();

        self::assertTrue($context->isCommentary($this->stream(title: 'Director Commentary')));
        self::assertTrue($context->isSdh($this->stream(title: 'English [CC]')));
        self::assertTrue($context->isForced($this->stream(title: 'Signs')));
        self::assertTrue($context->isForced($this->stream(flags: ['forced' => true])));
        self::assertFalse($context->isForcedByTitle($this->stream(flags: ['forced' => true])));
    }

    /** A flag an earlier step set decides the role. */
    public function testAnEditedFlagDecidesTheRole(): void
    {
        $context = $this->context();
        $commentary = $this->stream(title: 'Commentary');
        $commentary->flags['commentary'] = TrackFlagEdit::Off;
        $sdh = $this->stream();
        $sdh->flags['hearing_impaired'] = TrackFlagEdit::On;
        $forced = $this->stream(title: 'Forced');
        $forced->flags['forced'] = TrackFlagEdit::Off;

        self::assertFalse($context->isCommentary($commentary));
        self::assertTrue($context->isSdh($sdh));
        self::assertFalse($context->isForced($forced));
        self::assertTrue($context->isForcedByTitle($forced), 'The title still says forced.');
    }

    /** Forced, SDH and commentary read the title too, and audio description and original the flag alone. */
    public function testHasRoleReadsTheRoleOfEachTrackNamesException(): void
    {
        $context = $this->context();

        self::assertTrue($context->hasRole($this->stream(title: 'Signs & Songs'), NamesRole::Forced));
        self::assertFalse($context->hasRole($this->stream(title: 'Signs & Dialogue'), NamesRole::Forced));
        self::assertTrue($context->hasRole($this->stream(title: 'English SDH'), NamesRole::Sdh));
        self::assertTrue($context->hasRole($this->stream(title: 'Director Commentary'), NamesRole::Commentary));
        self::assertFalse($context->hasRole($this->stream(title: 'Audio Description'), NamesRole::AudioDescription));
        self::assertTrue($context->hasRole($this->stream(flags: ['visual_impaired' => true]), NamesRole::AudioDescription));
        self::assertFalse($context->hasRole($this->stream(title: 'Original'), NamesRole::Original));
        self::assertTrue($context->hasRole($this->stream(flags: ['original' => true]), NamesRole::Original));

        $cleared = $this->stream(flags: ['original' => true]);
        $cleared->flags['original'] = TrackFlagEdit::Off;
        self::assertFalse($context->hasRole($cleared, NamesRole::Original), 'A flag an earlier step cleared decides it.');
        $set = $this->stream();
        $set->flags['visual_impaired'] = TrackFlagEdit::On;
        self::assertTrue($context->hasRole($set, NamesRole::AudioDescription));
    }

    public function testWritableCodeFollowsTheContainer(): void
    {
        self::assertSame('en', $this->context(null, 'mkv')->writableCode('en'));
        self::assertSame('eng', $this->context(null, 'mp4')->writableCode('en'));
    }

    public function testCodeIsStableAcrossCalls(): void
    {
        $context = $this->context();

        self::assertSame('de', $context->code('German'));
        self::assertSame('de', $context->code('German'));
        self::assertNull($context->code('mul'));
    }

    private function context(?string $originalLanguage = null, string $container = 'mkv'): TrackCompileContext
    {
        return TrackCompileContextFactory::create(
            new TrackLanguageNormalizer(new LanguageUtils()),
            new TrackRoleDetector(),
            $originalLanguage,
            $container,
        );
    }

    /** @param array<string, bool> $flags */
    private function stream(string $language = 'en', string $title = '', string $format = 'AAC', ?string $commercial = null, array $flags = []): TrackCompiledStream
    {
        $states = array_map(static fn(bool $value): TrackFlagState => TrackFlagState::fromNullable($value), $flags);

        return new TrackCompiledStream(TrackSnapshotFactory::create('a', StreamKind::Audio, 1, 0, $language, $language, $title, $format, 2, '', '', $states, formatCommercial: $commercial));
    }
}
