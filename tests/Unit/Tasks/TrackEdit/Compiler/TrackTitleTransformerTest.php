<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;
use App\Tasks\TrackEdit\Compiler\TrackTitleTransformer;
use App\Tasks\TrackEdit\Recipe\TrackEdits;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use PHPUnit\Framework\TestCase;

final class TrackTitleTransformerTest extends TestCase
{
    public function testLeaveOperationDoesNotTouchTitle(): void
    {
        $track = $this->stream(['title' => 'Original']);
        $this->transformer()->applyBaseTitle($track, new TrackEdits(baseTitleOperation: 'leave'), []);
        self::assertSame('Original', $track->title);
    }

    public function testLanguageNameOperationUsesProvidedName(): void
    {
        $track = $this->stream(['language' => 'en', 'title' => 'x']);
        $this->transformer()->applyBaseTitle(
            $track,
            new TrackEdits(baseTitleOperation: 'language_name'),
            ['en' => 'English'],
        );
        self::assertSame('English', $track->title);
    }

    public function testLanguageNameFallsBackToUppercaseKeyThenUndefined(): void
    {
        $upper = $this->stream(['language' => 'de']);
        $this->transformer()->applyBaseTitle(
            $upper,
            new TrackEdits(baseTitleOperation: 'language_name'),
            ['DE' => 'German'],
        );
        self::assertSame('German', $upper->title);

        $und = $this->stream(['language' => 'und']);
        $this->transformer()->applyBaseTitle($und, new TrackEdits(baseTitleOperation: 'language_name'), []);
        self::assertSame('Undefined', $und->title);
    }

    /** A token with no value is empty, as in Edit Tracks' own title formats, so a chain passes it by. */
    public function testATrackWithNoLanguageGivesTheTokenNoName(): void
    {
        $named = $this->stream(['language' => 'und', 'channels' => 6]);
        $this->applyTemplate($named, '{language_name} {channels}', ['EN' => 'English']);
        self::assertSame('5.1', $named->title);

        $chained = $this->stream(['language' => 'und', 'title' => 'Main']);
        $this->applyTemplate($chained, '{language_name|source_title}', ['EN' => 'English']);
        self::assertSame('Main', $chained->title);
    }

    public function testSetOperationIsLiteralAndDoesNotSubstituteTokens(): void
    {
        $track = $this->stream(['channels' => 6, 'channelLayout' => '5.1']);
        $this->transformer()->applyBaseTitle(
            $track,
            new TrackEdits(baseTitleOperation: 'set', baseTitleValue: 'Literal {channels}'),
            [],
        );
        self::assertSame('Literal {channels}', $track->title);
    }

    public function testTemplateOperationSubstitutesTokens(): void
    {
        $track = $this->stream(['language' => 'en', 'channels' => 6, 'channelLayout' => '5.1']);
        $this->transformer()->applyBaseTitle(
            $track,
            new TrackEdits(baseTitleOperation: 'template', baseTitleValue: '{language_name} {channel_summary}'),
            ['en' => 'English'],
        );
        self::assertSame('English 5.1', $track->title);
    }

    public function testTemplateChannelSummaryFallsBackToChannelCountWhenNoLayout(): void
    {
        $track = $this->stream(['channels' => 2, 'channelLayout' => '']);
        $this->transformer()->applyBaseTitle(
            $track,
            new TrackEdits(baseTitleOperation: 'template', baseTitleValue: '{channel_summary}'),
            [],
        );
        self::assertSame('2.0', $track->title);
    }

    public function testTemplateCollapsesWhitespace(): void
    {
        $track = $this->stream(['language' => 'en']);
        $this->transformer()->applyBaseTitle(
            $track,
            new TrackEdits(baseTitleOperation: 'template', baseTitleValue: '  {language_code}   tail  '),
            [],
        );
        self::assertSame('en tail', $track->title);
    }

    public function testAppendIfMissingAppendsOnlyWhenAbsent(): void
    {
        $track = $this->stream(['title' => 'Movie']);
        $this->transformer()->applyTransforms(
            $track,
            [['operation' => 'append_if_missing', 'value' => 'Commentary']],
            [],
        );
        self::assertSame('Movie Commentary', $track->title);

        // Case-insensitive presence check to no duplicate append.
        $this->transformer()->applyTransforms(
            $track,
            [['operation' => 'append_if_missing', 'value' => 'commentary']],
            [],
        );
        self::assertSame('Movie Commentary', $track->title);
    }

    public function testPrependIfMissingPrependsOnlyWhenAbsent(): void
    {
        $track = $this->stream(['title' => 'Movie']);
        $this->transformer()->applyTransforms(
            $track,
            [['operation' => 'prepend_if_missing', 'value' => '[EN]']],
            [],
        );
        self::assertSame('[EN] Movie', $track->title);

        $this->transformer()->applyTransforms(
            $track,
            [['operation' => 'prepend_if_missing', 'value' => '[en]']],
            [],
        );
        self::assertSame('[EN] Movie', $track->title);
    }

    public function testRegexReplaceAppliesPatternAndResolvesTokensInReplacement(): void
    {
        $track = $this->stream(['language' => 'en', 'title' => 'Track 01']);
        $this->transformer()->applyTransforms(
            $track,
            [['operation' => 'regex_replace', 'pattern' => '\\d+', 'replacement' => '{language_code_upper}', 'flags' => '']],
            [],
        );
        self::assertSame('Track EN', $track->title);
    }

    /** A replacement is inserted as typed, so a space replaces the text it stands for. */
    public function testRegexReplaceInsertsTheReplacementAsTyped(): void
    {
        foreach (['_' => ['English_Dub', ' ', 'English Dub'], ';' => ['English;Stereo', ', ', 'English, Stereo'], ':' => ['English:Stereo', ' - ', 'English - Stereo']] as $pattern => [$title, $replacement, $expected]) {
            $track = $this->stream(['title' => $title]);
            $this->transformer()->applyTransforms($track, [['operation' => 'regex_replace', 'pattern' => $pattern, 'replacement' => $replacement, 'flags' => '']], []);
            self::assertSame($expected, $track->title);
        }
    }

    /** A token's value is text, so a dollar sign in it names no group. */
    public function testATokenInAReplacementIsInsertedAsText(): void
    {
        $track = $this->stream(['title' => 'A$1B']);
        $this->transformer()->applyTransforms($track, [['operation' => 'regex_replace', 'pattern' => '^(.).*$', 'replacement' => '$1 {source_title}', 'flags' => '']], []);
        self::assertSame('A A$1B', $track->title);
    }

    /** A title that is not valid UTF-8 keeps its text when a pattern cannot run on it. */
    public function testATitleThatIsNotUtf8IsNotEmptied(): void
    {
        $replaced = $this->stream(['title' => "Director\x92s Cut"]);
        $this->transformer()->applyTransforms($replaced, [['operation' => 'regex_replace', 'pattern' => 'Cut', 'replacement' => 'Version', 'flags' => 'u']], []);
        self::assertSame("Director\x92s Cut", $replaced->title);

        $appended = $this->stream(['title' => "Director\x92s Cut"]);
        $this->transformer()->applyTransforms($appended, [['operation' => 'append_if_missing', 'value' => '5.1']], []);
        self::assertSame("Director\x92s Cut 5.1", $appended->title);
    }

    public function testTemplateResolvesPropertiesInFixedOrderFromProjectedFlags(): void
    {
        $track = $this->stream(['language' => 'en', 'flags' => ['forced' => true, 'hearing_impaired' => true, 'commentary' => true]]);
        $this->applyTemplate($track, '{language_name} ({properties})', ['en' => 'English']);
        self::assertSame('English (Forced SDH Commentary)', $track->title);
    }

    public function testTemplateCleansEmptyPropertiesFromParentheses(): void
    {
        $track = $this->stream(['language' => 'en', 'flags' => []]);
        $this->applyTemplate($track, '{language_name} ({properties})', ['en' => 'English']);
        self::assertSame('English', $track->title);
    }

    public function testTemplateResolvesCodecThroughTheDisplayMap(): void
    {
        $track = $this->stream(['format' => 'UTF-8']);
        $this->applyTemplate($track, '{codec}', []);
        self::assertSame('SRT', $track->title);
    }

    public function testTemplateResolvesCodecFullAndAudioSpecTokens(): void
    {
        $track = $this->stream([
            'format' => 'MLP FBA', 'formatCommercial' => 'Dolby TrueHD with Dolby Atmos',
            'channels' => 8, 'bitRate' => 640000, 'samplingRate' => 48000, 'bitDepth' => 24,
        ]);
        $this->applyTemplate($track, '{codec_full} {channels} {channel_mode} {bitrate} {sample_rate} {bit_depth}', []);
        self::assertSame('TrueHD Atmos 7.1 Surround 640 kbps 48 kHz 24-bit', $track->title);
    }

    public function testTemplateResolvesVideoTokens(): void
    {
        $track = $this->stream(['kind' => StreamKind::Video, 'format' => 'HEVC', 'height' => 2160, 'hdrFormat' => 'Dolby Vision', 'bitDepth' => 10]);
        $this->applyTemplate($track, '{resolution} {hdr} {bit_depth} {codec}', []);
        self::assertSame('4K Dolby Vision 10-bit HEVC', $track->title);
    }

    public function testCleanupLeavesPlainAndNonEmptyBracketedTitlesUnchanged(): void
    {
        $plain = $this->stream(['title' => 'Director Commentary']);
        $this->applyTemplate($plain, '{source_title}', []);
        self::assertSame('Director Commentary', $plain->title);

        $bracketed = $this->stream(['language' => 'en', 'format' => 'PGS']);
        $this->applyTemplate($bracketed, '{language_name} ({codec})', ['en' => 'English']);
        self::assertSame('English (PGS)', $bracketed->title);
    }

    public function testCleanupStripsDanglingSeparators(): void
    {
        $track = $this->stream(['format' => 'AAC']);
        $this->applyTemplate($track, '{codec} - {hdr}', []);
        self::assertSame('AAC', $track->title);
    }

    public function testApplyBaseTitleOperationTakesTheOperationDirectly(): void
    {
        $template = $this->stream(['language' => 'en', 'channels' => 6]);
        $this->transformer()->applyBaseTitleOperation($template, 'template', '{language_name} {channels}', ['EN' => 'English']);
        self::assertSame('English 5.1', $template->title);

        $cleared = $this->stream(['title' => 'English SDH']);
        $this->transformer()->applyBaseTitleOperation($cleared, 'set', '', []);
        self::assertSame('', $cleared->title);

        $left = $this->stream(['title' => 'Kept']);
        $this->transformer()->applyBaseTitleOperation($left, 'leave', 'ignored', []);
        self::assertSame('Kept', $left->title);
    }

    // --- helpers -----------------------------------------------------------

    private function transformer(): TrackTitleTransformer
    {
        return new TrackTitleTransformer();
    }

    /** @param array<string, string> $languageNames */
    private function applyTemplate(TrackCompiledStream $track, string $template, array $languageNames): void
    {
        $this->transformer()->applyBaseTitle(
            $track,
            new TrackEdits(baseTitleOperation: 'template', baseTitleValue: $template),
            $languageNames,
        );
    }

    /**
 * @param array{language?: string, title?: string, channels?: int|null, channelLayout?: string, kind?: StreamKind, format?: string, formatCommercial?: string|null, bitRate?: int|null, samplingRate?: int|null, bitDepth?: int|null, height?: int|null, hdrFormat?: string|null, flags?: array<string, bool>} $overrides
 */
    private function stream(array $overrides): TrackCompiledStream
    {
        $flags = [];
        foreach ($overrides['flags'] ?? [] as $name => $on) {
            $flags[$name] = $on ? TrackFlagState::KnownTrue : TrackFlagState::KnownFalse;
        }
        $snapshot = TrackSnapshotFactory::create(
            'a',
            $overrides['kind'] ?? StreamKind::Audio,
            0,
            0,
            $overrides['language'] ?? 'en',
            'en',
            $overrides['title'] ?? '',
            $overrides['format'] ?? 'AAC',
            $overrides['channels'] ?? 2,
            $overrides['channelLayout'] ?? 'stereo',
            '',
            $flags,
            formatCommercial: $overrides['formatCommercial'] ?? null,
            bitRate: $overrides['bitRate'] ?? null,
            samplingRate: $overrides['samplingRate'] ?? null,
            bitDepth: $overrides['bitDepth'] ?? null,
            height: $overrides['height'] ?? null,
            hdrFormat: $overrides['hdrFormat'] ?? null,
        );
        return new TrackCompiledStream($snapshot);
    }
}
