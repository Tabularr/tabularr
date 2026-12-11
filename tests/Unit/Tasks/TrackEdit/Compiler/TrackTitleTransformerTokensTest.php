<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;
use App\Tasks\TrackEdit\Compiler\TrackTitleTransformer;
use App\Tasks\TrackEdit\Recipe\TrackEdits;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TitleFormat\TrackTitleDisplay;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The token table and the numeric formatters behind it, graded by mutation.
 *
 * `tokens()` is an eighteen-entry map feeding {@see \App\Tasks\TrackEdit\TitleFormat\TrackTitleTemplate::render()},
 * and every helper it calls is a guard plus a rounding decision. An Infection run left
 * 61 escaped mutants in this class: no test varied enough fields at once for a
 * token wired to the wrong source property to change any assertion, and none of
 * the guards had its boundary case. A token resolving from the wrong property is
 * a wrong title written into the user's file, which no later step re-derives.
 *
 * {@see TrackTitleTransformerTest} covers the operations; this file covers what they
 * substitute and how the numbers are printed.
 */
final class TrackTitleTransformerTokensTest extends TestCase
{
    /**
     * The resolution token names the label VideoResolution gives, so a height a line or two
     * from a tier takes that tier, and a height inside the DVD band with no frame rate is 480p.
     */
    public function testTheResolutionTokenIsTheAuthoritysLabel(): void
    {
        $expected = [
            479 => '480p', 480 => '480p', 481 => '480p', 575 => '480p', 576 => '576p', 577 => '576p',
            719 => '720p', 720 => '720p', 721 => '720p', 1079 => '1080p', 1080 => '1080p', 1081 => '1080p',
            1439 => '1440p', 1440 => '1440p', 1441 => '1440p',
        ];
        foreach ($expected as $height => $label) {
            $values = (new TrackTitleTransformer())->tokenValues($this->stream(['height' => $height]), []);
            self::assertSame($label, $values['resolution'], 'height ' . $height);
        }
    }

    /**
     * A file's track holds the language alone and its whole tag apart, such as pt and pt-BR, and
     * the language name of a track is the name of its whole tag where one is known, so {language_name}
     * and Track Names on Language Name write Portuguese (Brazil). A tag with no name of its own takes
     * its language's name, and a language changed by the edit names the new language.
     */
    public function testTheLanguageNameNamesTheRegionalTagOfTheTrack(): void
    {
        $names = ['PT' => 'Portuguese', 'PT-BR' => 'Portuguese (Brazil)', 'EN' => 'English', 'EN-US' => 'English (United States)'];
        $transformer = new TrackTitleTransformer();

        self::assertSame('Portuguese (Brazil)', $transformer->tokenValues($this->stream(['language' => 'pt', 'rawLanguage' => 'pt-BR']), $names)['language_name']);
        self::assertSame('English (United States)', $transformer->tokenValues($this->stream(['language' => 'en', 'rawLanguage' => 'en-US']), $names)['language_name']);
        self::assertSame('Portuguese', $transformer->tokenValues($this->stream(['language' => 'pt', 'rawLanguage' => 'pt-AO']), $names)['language_name']);
        self::assertSame('Portuguese', $transformer->tokenValues($this->stream(['language' => 'pt', 'rawLanguage' => '']), $names)['language_name']);

        $edited = $this->stream(['language' => 'pt', 'rawLanguage' => 'pt-BR']);
        $edited->language = 'en';
        self::assertSame('English', $transformer->tokenValues($edited, $names)['language_name']);

        $named = $this->stream(['language' => 'pt', 'rawLanguage' => 'pt-BR']);
        $transformer->applyBaseTitleOperation($named, 'language_name', null, $names);
        self::assertSame('Portuguese (Brazil)', $named->title);
        $templated = $this->stream(['language' => 'en', 'rawLanguage' => 'en-US']);
        $transformer->applyBaseTitleOperation($templated, 'template', '{language_name} {channels}', $names);
        self::assertSame('English (United States) 2.0', $templated->title);
    }

    public function testSampleRateRoundsFractionalKilohertzToOneDecimal(): void
    {
        $values = (new TrackTitleTransformer())->tokenValues($this->stream(['samplingRate' => 44123]), []);
        self::assertSame('44.1 kHz', $values['sample_rate']);
    }

    // The token table

    /**
 * Every token in one template, each fed a distinct value, compared as one
 * string. Two tokens sharing a source property, or a swapped pair, cannot
 * survive this.
 */
    public function testEveryTokenResolvesFromItsOwnSourceProperty(): void
    {
        $track = $this->stream([
            'language' => 'de',
            'title' => 'Source Title',
            'format' => 'E-AC-3',
            'formatCommercial' => 'Dolby Digital Plus',
            'channels' => 6,
            'channelLayout' => '5.1',
            'bitRate' => 640000,
            'samplingRate' => 44100,
            'bitDepth' => 24,
            'height' => 1080,
            'hdrFormat' => 'HDR10',
            'flags' => ['forced' => true, 'commentary' => true],
        ]);
        $track->outputKindOrder = 2;

        $this->applyTemplate(
            $track,
            '{language_code}|{language_code_upper}|{language_name}|{properties}|{codec}|{codec_full}'
            . '|{channel_layout}|{channels}|{channel_mode}|{channel_summary}|{bitrate}|{sample_rate}'
            . '|{bit_depth}|{resolution}|{hdr}|{position}|{source_title}',
            ['de' => 'German'],
        );

        self::assertSame(
            'de|DE|German|Forced Commentary|E-AC-3|DD+'
            . '|5.1|5.1|Surround|5.1|640 kbps|44.1 kHz'
            . '|24-bit|1080p|HDR10|3|Source Title',
            $track->title,
        );
    }

    /**
     * `{channels}` is the summary Edit tracks shows, so a preset and a title format write the
     * same text. A stereo track with a raw layout of `L R` still reads `2.0`.
     */
    public function testChannelsIsTheChannelSummaryEditTracksShows(): void
    {
        foreach ([1 => '1.0', 2 => '2.0', 6 => '5.1', 8 => '7.1', 10 => '10ch'] as $count => $expected) {
            $values = (new TrackTitleTransformer())->tokenValues($this->stream(['channels' => $count, 'channelLayout' => 'L R']), []);

            self::assertSame($expected, $values['channels'], "$count channels");
            self::assertSame(TrackTitleDisplay::channelSummary($count), $values['channels']);
        }
        $unknown = (new TrackTitleTransformer())->tokenValues($this->stream(['channels' => null]), []);
        self::assertSame('', $unknown['channels']);
    }

    public function testTokenValuesAreWhatATemplateReads(): void
    {
        $track = $this->stream(['language' => 'de', 'title' => 'Source Title', 'channels' => 6, 'channelLayout' => '5.1']);

        $values = (new TrackTitleTransformer())->tokenValues($track, ['DE' => 'German']);

        self::assertSame('German', $values['language_name']);
        self::assertSame('5.1', $values['channels']);
        self::assertSame('Source Title', $values['source_title']);
        $this->applyTemplate($track, '{language_name} {channels}', ['DE' => 'German']);
        self::assertSame($values['language_name'] . ' ' . $values['channels'], $track->title);
    }

    public function testCodecTokenResolvesMpegAudioByLayer(): void
    {
        $track = $this->stream([
            'format' => 'MPEG Audio',
            'formatProfile' => 'Layer 2',
        ]);
        $this->applyTemplate($track, '{codec}', []);

        self::assertSame('MP2', $track->title);
    }

    /**
 * `{properties|language_name}` is first-non-empty. Properties win when a
 * flag is on; the language name fills in when none are.
 */
    public function testPropertiesOrLanguagePicksTheFirstNonEmptyAlternative(): void
    {
        $flagged = $this->stream([
            'language' => 'en',
            'flags' => ['hearing_impaired' => true],
        ]);
        $this->applyTemplate($flagged, '{properties|language_name}', ['en' => 'English']);
        self::assertSame('SDH', $flagged->title);

        $plain = $this->stream(['language' => 'en']);
        $this->applyTemplate($plain, '{properties|language_name}', ['en' => 'English']);
        self::assertSame('English', $plain->title);
    }

    /**
 * `{channel_summary}` prefers the layout and falls back to the channel count;
 * `{channel_layout}` is the raw value and may legitimately be empty. Collapsing
 * the two loses the fallback on files mediainfo gives no layout for.
 */
    public function testChannelLayoutAndSummaryAreDistinctTokens(): void
    {
        $withLayout = $this->stream(['channels' => 8, 'channelLayout' => '7.1']);
        $this->applyTemplate($withLayout, '[{channel_layout}] [{channel_summary}]', []);
        self::assertSame('[7.1] [7.1]', $withLayout->title);

        $withoutLayout = $this->stream(['channels' => 8, 'channelLayout' => '']);
        $this->applyTemplate($withoutLayout, '[{channel_layout}] [{channel_summary}]', []);
        self::assertSame('[7.1]', $withoutLayout->title, 'The empty bracket pair is what clean() drops.');
    }

    /**
 * `{position}` is the output ordinal, one-based. Off by one and every track in a
 * library is labeled with its neighbor's number.
 *
 * @return iterable<string, array{int, string}>
 */
    public static function positionOrdinals(): iterable
    {
        yield 'first' => [0, '1'];
        yield 'second' => [1, '2'];
        yield 'fifth' => [4, '5'];
    }

    #[DataProvider('positionOrdinals')]
    public function testPositionIsTheOneBasedOutputOrdinal(int $outputKindOrder, string $expected): void
    {
        $track = $this->stream([]);
        $track->outputKindOrder = $outputKindOrder;
        $this->applyTemplate($track, 'Track {position}', []);
        self::assertSame('Track ' . $expected, $track->title);
    }

    // The numeric formatters

    /**
 * Zero is not "absent" for any of the four optional specs. It is what mediainfo
 * reports for a stream it could not measure, and "0 kbps" or "0-bit" in a title
 * is worse than nothing at all.
 *
 * @return iterable<string, array{string, string, int|null}>
 */
    public static function zeroValuedSpecs(): iterable
    {
        foreach (['bitRate' => '{bitrate}', 'samplingRate' => '{sample_rate}', 'bitDepth' => '{bit_depth}', 'height' => '{resolution}'] as $field => $token) {
            yield $field . ' zero' => [$field, $token, 0];
            yield $field . ' absent' => [$field, $token, null];
        }
    }

    #[DataProvider('zeroValuedSpecs')]
    public function testAZeroOrAbsentSpecResolvesToNothing(string $field, string $token, ?int $value): void
    {
        $track = $this->stream(match ($field) {
            'bitRate' => ['bitRate' => $value],
            'samplingRate' => ['samplingRate' => $value],
            'bitDepth' => ['bitDepth' => $value],
            default => ['height' => $value],
        });
        $this->applyTemplate($track, 'x' . $token, []);
        self::assertSame('x', $track->title);
    }

    /**
 * The bitrate is rounded to the nearest kbps, not truncated and not raised.
 * Both alternatives are off by one on ordinary streams.
 *
 * @return iterable<string, array{int, string}>
 */
    public static function bitrateRoundings(): iterable
    {
        yield 'rounds down' => [640400, '640 kbps'];
        yield 'rounds up' => [640600, '641 kbps'];
        yield 'exact' => [128000, '128 kbps'];
    }

    #[DataProvider('bitrateRoundings')]
    public function testTheBitrateIsRoundedToTheNearestKilobit(int $bitRate, string $expected): void
    {
        $track = $this->stream(['bitRate' => $bitRate]);
        $this->applyTemplate($track, '{bitrate}', []);
        self::assertSame($expected, $track->title);
    }

    /**
 * The sample rate keeps one decimal only where the rate is not a whole number of
 * kHz. "44.1 kHz" and "48 kHz", never "44 kHz" or "48.0 kHz". 352.8 kHz (8× the
 * CD rate, and a real PCM rate) is the case large enough to separate dividing by
 * 1000 from dividing by anything adjacent to it.
 *
 * @return iterable<string, array{int, string}>
 */
    public static function sampleRateFormats(): iterable
    {
        yield 'whole kHz' => [48000, '48 kHz'];
        yield 'fractional kHz' => [44100, '44.1 kHz'];
        yield 'high fractional kHz' => [352800, '352.8 kHz'];
        yield 'whole kHz, high' => [192000, '192 kHz'];
    }

    #[DataProvider('sampleRateFormats')]
    public function testTheSampleRateKeepsADecimalOnlyWhenItNeedsOne(int $samplingRate, string $expected): void
    {
        $track = $this->stream(['samplingRate' => $samplingRate]);
        $this->applyTemplate($track, '{sample_rate}', []);
        self::assertSame($expected, $track->title);
    }

    /**
 * Bit depth is printed verbatim with its suffix, for every depth in use.
 *
 * @return iterable<string, array{int, string}>
 */
    public static function bitDepths(): iterable
    {
        yield '8-bit' => [8, '8-bit'];
        yield '10-bit' => [10, '10-bit'];
        yield '24-bit' => [24, '24-bit'];
    }

    #[DataProvider('bitDepths')]
    public function testTheBitDepthCarriesItsOwnValue(int $bitDepth, string $expected): void
    {
        $track = $this->stream(['bitDepth' => $bitDepth]);
        $this->applyTemplate($track, '{bit_depth}', []);
        self::assertSame($expected, $track->title);
    }

    /**
 * The named resolutions, plus one that is not in the map. 2160 and 4320 are the
 * two map entries that decide anything: the five "<n>p" entries produce exactly
 * what the `$height . 'p'` fallback already would.
 *
 * @return iterable<string, array{int, string}>
 */
    public static function resolutionNames(): iterable
    {
        yield '480' => [480, '480p'];
        yield '576' => [576, '576p'];
        yield '720' => [720, '720p'];
        yield '1080' => [1080, '1080p'];
        yield '1440' => [1440, '1440p'];
        yield '2160' => [2160, '4K'];
        yield '4320' => [4320, '8K'];
        yield 'between two tiers' => [1200, '1080p'];
    }

    #[DataProvider('resolutionNames')]
    public function testEachKnownHeightGetsItsOwnName(int $height, string $expected): void
    {
        $track = $this->stream(['kind' => StreamKind::Video, 'height' => $height]);
        $this->applyTemplate($track, '{resolution}', []);
        self::assertSame($expected, $track->title);
    }

    // Control flow

    /**
 * `leave` returns before the cleanup runs. Without that early return a recipe
 * that says "do not touch the title" still rewrites every title in the library,
 * silently and only in the ways clean() happens to change.
 */
    public function testLeaveDoesNotEvenRunTheCleanup(): void
    {
        $track = $this->stream(['title' => 'Spaced   Out  -']);
        (new TrackTitleTransformer())->applyBaseTitle($track, new TrackEdits(baseTitleOperation: 'leave'), []);
        self::assertSame('Spaced   Out  -', $track->title);
    }

    /** An operation the compiler does not know keeps the current title rather than throwing. */
    public function testAnUnrecognizedBaseTitleOperationKeepsTheCurrentTitle(): void
    {
        $track = $this->stream(['title' => 'Kept']);
        (new TrackTitleTransformer())->applyBaseTitle($track, new TrackEdits(baseTitleOperation: 'no_such_operation'), []);
        self::assertSame('Kept', $track->title);
    }

    /**
 * Transforms are a pipeline: each one sees what the previous one left. Stopping
 * at the first would apply a recipe's opening step and drop the rest.
 */
    public function testEveryTransformInTheListIsApplied(): void
    {
        $track = $this->stream(['title' => 'Movie']);
        (new TrackTitleTransformer())->applyTransforms($track, [
            ['operation' => 'append_if_missing', 'value' => 'Commentary'],
            ['operation' => 'prepend_if_missing', 'value' => '[EN]'],
            ['operation' => 'regex_replace', 'pattern' => 'Movie', 'replacement' => 'Film', 'flags' => ''],
        ], []);
        self::assertSame('[EN] Film Commentary', $track->title);
    }

    /**
 * A `~` inside a user's pattern is escaped, because `~` is the delimiter this
 * class wraps every pattern in. Unescaped it closes the pattern early and the
 * rest becomes modifier characters. A silently different match, not an error.
 */
    public function testATildeInsideAPatternIsEscapedRatherThanClosingIt(): void
    {
        $track = $this->stream(['title' => 'Audio ~ Commentary']);
        (new TrackTitleTransformer())->applyTransforms(
            $track,
            [['operation' => 'regex_replace', 'pattern' => 'o ~ C', 'replacement' => 'o - C', 'flags' => '']],
            [],
        );
        self::assertSame('Audio - Commentary', $track->title);
    }

    /** The transform's own flags reach the pattern. `i` is the one recipes use. */
    public function testTheTransformFlagsAreAppliedToThePattern(): void
    {
        $insensitive = $this->stream(['title' => 'FORCED subtitles']);
        (new TrackTitleTransformer())->applyTransforms(
            $insensitive,
            [['operation' => 'regex_replace', 'pattern' => 'forced', 'replacement' => 'Forced', 'flags' => 'i']],
            [],
        );
        self::assertSame('Forced subtitles', $insensitive->title);

        $sensitive = $this->stream(['title' => 'FORCED subtitles']);
        (new TrackTitleTransformer())->applyTransforms(
            $sensitive,
            [['operation' => 'regex_replace', 'pattern' => 'forced', 'replacement' => 'Forced', 'flags' => '']],
            [],
        );
        self::assertSame('FORCED subtitles', $sensitive->title);
    }

    /**
 * The presence check folds case with `mb_strtolower`, not `strtolower`: the
 * latter is ASCII-only, so an accented title would fail its own duplicate check
 * and grow a second copy of the word on every run.
 */
    public function testTheDuplicateCheckFoldsCaseBeyondAscii(): void
    {
        $track = $this->stream(['title' => 'VERSION ORIGINALE FRANÇAISE']);
        (new TrackTitleTransformer())->applyTransforms(
            $track,
            [['operation' => 'append_if_missing', 'value' => 'française']],
            [],
        );
        self::assertSame('VERSION ORIGINALE FRANÇAISE', $track->title);
    }

    // Fixtures

    /** @param array<string, string> $languageNames */
    private function applyTemplate(TrackCompiledStream $track, string $template, array $languageNames): void
    {
        (new TrackTitleTransformer())->applyBaseTitle(
            $track,
            new TrackEdits(baseTitleOperation: 'template', baseTitleValue: $template),
            $languageNames,
        );
    }

    /**
 * @param array{language?: string, title?: string, channels?: int|null, channelLayout?: string, kind?: StreamKind, format?: string, formatCommercial?: string|null, formatProfile?: string|null, bitRate?: int|null, samplingRate?: int|null, bitDepth?: int|null, height?: int|null, hdrFormat?: string|null, flags?: array<string, bool>} $overrides
 */
    private function stream(array $overrides): TrackCompiledStream
    {
        $flags = [];
        foreach ($overrides['flags'] ?? [] as $name => $on) {
            $flags[$name] = $on ? TrackFlagState::KnownTrue : TrackFlagState::KnownFalse;
        }

        return new TrackCompiledStream(TrackSnapshotFactory::create(
            'a',
            $overrides['kind'] ?? StreamKind::Audio,
            0,
            0,
            $overrides['language'] ?? 'en',
            $overrides['rawLanguage'] ?? 'en',
            $overrides['title'] ?? '',
            $overrides['format'] ?? 'AAC',
            array_key_exists('channels', $overrides) ? $overrides['channels'] : 2,
            $overrides['channelLayout'] ?? 'stereo',
            '',
            $flags,
            formatCommercial: $overrides['formatCommercial'] ?? null,
            bitRate: $overrides['bitRate'] ?? null,
            samplingRate: $overrides['samplingRate'] ?? null,
            bitDepth: $overrides['bitDepth'] ?? null,
            height: $overrides['height'] ?? null,
            hdrFormat: $overrides['hdrFormat'] ?? null,
            formatProfile: $overrides['formatProfile'] ?? null,
        ));
    }
}
