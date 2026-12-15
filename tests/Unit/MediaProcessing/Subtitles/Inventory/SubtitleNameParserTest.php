<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\SubtitleLanguageFromName;
use App\Core\Utils\SubtitleNameLabels;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameTags;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubtitleNameParserTest extends TestCase
{
    private const string STEM = 'Harbor Lights - S01E04 - The Tide Table';

    /** @return iterable<string, array{string, string, string, bool, bool}> */
    public static function stemCases(): iterable
    {
        yield 'language' => [self::STEM . '.en.srt', 'en', 'en', false, false];
        yield 'forced after language' => [self::STEM . '.en.forced.srt', 'en', 'en', true, false];
        yield 'forced before language' => [self::STEM . '.forced.en.srt', 'en', 'en', true, false];
        yield 'three-letter code' => [self::STEM . '.eng.srt', 'eng', 'en', false, false];
        yield 'region kept' => [self::STEM . '.pt-br.srt', 'pt-BR', 'pt', false, false];
        yield 'region after an underscore' => [self::STEM . '.pt_BR.forced.srt', 'pt-BR', 'pt', true, false];
        yield 'script kept' => [self::STEM . '.zh-hans.ass', 'zh-Hans', 'zh', false, false];
        yield 'language name' => [self::STEM . '.Spanish.srt', 'es', 'es', false, false];
        yield 'hi is hearing impaired, not Hindi' => [self::STEM . '.en.hi.srt', 'en', 'en', false, true];
        yield 'sdh' => [self::STEM . '.en.sdh.srt', 'en', 'en', false, true];
        yield 'cc' => [self::STEM . '.cc.srt', '', '', false, true];
        yield 'no tags' => [self::STEM . '.srt', '', '', false, false];
        yield 'unknown tag is not a language' => [self::STEM . '.hdr.srt', '', '', false, false];
        yield 'ice is a word and no language' => [self::STEM . '.ice.srt', '', '', false, false];
        yield 'the other code of Icelandic' => [self::STEM . '.isl.srt', 'isl', 'is', false, false];
        yield 'stem in another case' => [strtoupper(self::STEM) . '.FR.srt', 'fr', 'fr', false, false];
    }

    #[DataProvider('stemCases')]
    public function testReadsTagsAfterTheVideoStem(string $name, string $language, string $code, bool $forced, bool $hearing): void
    {
        $tags = $this->parser()->parse($name, self::STEM);

        self::assertSame($language, $tags->language);
        self::assertSame($code, $tags->languageCode);
        self::assertSame($forced, $tags->forced);
        self::assertSame($hearing, $tags->hearingImpaired);
        self::assertSame('srt' === pathinfo($name, PATHINFO_EXTENSION) ? 'srt' : 'ass', $tags->extension);
    }

    public function testReadsCommentaryAndDefault(): void
    {
        $tags = $this->parser()->parse(self::STEM . '.en.commentary.default.srt', self::STEM);

        self::assertTrue($tags->commentary);
        self::assertTrue($tags->default);
        self::assertSame('en', $tags->languageCode);
    }

    /** @return iterable<string, array{string, string, string, bool, bool}> */
    public static function nameOnlyCases(): iterable
    {
        yield 'trailing code' => ['Harbor.Lights.S01E06.720p.eng.srt', 'eng', 'en', false, false];
        yield 'name and sdh' => ['Harbor.Lights.S01E04.English.SDH.srt', 'en', 'en', false, true];
        yield 'three letter spanish' => ['harbor.lights.s01e08.spa.srt', 'spa', 'es', false, false];
        yield 'bracketed name' => ['Harbor Lights 1x03 [English].srt', 'en', 'en', false, false];
        yield 'flag in words' => ['HL_07_forced.srt', '', '', true, false];
        yield 'title only' => ['subs_final.srt', '', '', false, false];
        yield 'a title spelled like a code is a title' => ['en.srt', '', '', false, false];
        yield 'roman numeral is not a language' => ['Movie.Part.II.srt', '', '', false, false];
        yield 'a title that ends in ice' => ['Black.Ice.srt', '', '', false, false];
        yield 'a release tag stops the search' => ['Movie.2019.1080p.srt', '', '', false, false];
        yield 'a two-letter word is not read from words' => ['Stephen King It.srt', '', '', false, false];
        yield 'a language behind a descriptor' => ['Show.S01E06.en.signs.ass', 'en', 'en', false, false];
        yield 'a language behind the full label' => ['Show.S01E06.eng.full.srt', 'eng', 'en', false, false];
        yield 'a language behind a descriptor and a flag' => ['Show.S01E06.fr.songs.forced.ass', 'fr', 'fr', true, false];
    }

    #[DataProvider('nameOnlyCases')]
    public function testReadsTheEndOfANameThatDoesNotFollowAVideo(string $name, string $language, string $code, bool $forced, bool $hearing): void
    {
        $tags = $this->parser()->parse($name);

        self::assertSame($language, $tags->language);
        self::assertSame($code, $tags->languageCode);
        self::assertSame($forced, $tags->forced);
        self::assertSame($hearing, $tags->hearingImpaired);
    }

    public function testANameThatDoesNotStartWithTheStemIsReadFromItsEnd(): void
    {
        $tags = $this->parser()->parse('Other.Show.S01E04.de.srt', self::STEM);

        self::assertSame('de', $tags->languageCode);
    }

    public function testTheStemNeedsADotAfterIt(): void
    {
        // `Film 2.en.srt` starts with `Film` but belongs to `Film 2`, so it is read alone.
        $tags = $this->parser()->parse('Film 2.en.srt', 'Film');

        self::assertInstanceOf(SubtitleNameTags::class, $tags);
        self::assertSame('en', $tags->languageCode);
    }

    public function testTheTitlePartIsTheNameWithoutItsTags(): void
    {
        self::assertSame(self::STEM, $this->parser()->titlePart(self::STEM . '.en.forced.srt', self::STEM));
        self::assertSame('Show.S01E06.720p', $this->parser()->titlePart('Show.S01E06.720p.eng.sdh.srt'));
        self::assertSame('Part.II', $this->parser()->titlePart('Part.II.srt'), 'A segment that names no language stays.');
        self::assertSame('HL_07_forced', $this->parser()->titlePart('HL_07_forced.srt'), 'A tag written as a word inside a segment stays.');
        self::assertSame('en', $this->parser()->titlePart('en.srt'), 'The first segment is the title.');
        self::assertSame('Show.S01E06.signs', $this->parser()->titlePart('Show.S01E06.en.signs.ass'), 'A descriptor stays and the language behind it goes.');
        self::assertSame('Show.S01E06.full', $this->parser()->titlePart('Show.S01E06.full.srt'), 'A descriptor with no language behind it stays where it is.');
    }

    /** The suffix a rename keeps holds a descriptor with the language and the flags. */
    public function testTheTagSuffixHoldsADescriptor(): void
    {
        self::assertSame('.en.signs', $this->parser()->tagSuffix('Show.S01E06.en.signs.ass'));
        self::assertSame('.en.forced', $this->parser()->tagSuffix('Show.S01E06.en.forced.srt'));
        self::assertContains('songs', $this->parser()->flagWords());
    }

    /**
     * Both readers of a subtitle's name skip one list of sub-labels, so a name behind any of
     * them reads as the same language to the New Subtitles page and to the Subtitle Manager.
     */
    public function testBothReadersSkipEverySubLabel(): void
    {
        $fromName = new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils()));
        foreach (SubtitleNameLabels::all() as $label) {
            $name = 'Show.S01E06.de.' . $label . '.srt';
            self::assertSame('DE', $fromName->resolve($name), $name);
            self::assertSame('de', $this->parser()->parse($name)->languageCode, $name);
        }
    }

    public function testTheDescriptorPartIsWhatFollowsTheStemBesideTheTags(): void
    {
        self::assertSame('Signs & Songs', $this->parser()->descriptorPart(self::STEM . '.en.Signs & Songs.ass', self::STEM));
        self::assertSame('2', $this->parser()->descriptorPart(self::STEM . '.2.en.forced.srt', self::STEM));
        self::assertSame('', $this->parser()->descriptorPart(self::STEM . '.en.commentary.srt', self::STEM));
        self::assertSame('', $this->parser()->descriptorPart('Show.S01E06.720p.Signs.eng.srt', self::STEM), 'A name without the stem keeps it in its title part.');
    }

    private function parser(): SubtitleNameParser
    {
        return new SubtitleNameParser(new LanguageUtils());
    }
}
