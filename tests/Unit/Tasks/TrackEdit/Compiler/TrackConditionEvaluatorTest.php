<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Core\Utils\LanguageUtils;
use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;
use App\Tasks\TrackEdit\Compiler\TrackConditionEvaluator;
use App\Tasks\TrackEdit\Compiler\TrackConditionMatch;
use App\Tasks\TrackEdit\Recipe\TrackCondition;
use App\Tasks\TrackEdit\Recipe\TrackConditionGroup;
use App\Tasks\TrackEdit\Recipe\V2\CustomRuleTiming;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrackConditionEvaluatorTest extends TestCase
{
    public function testEqualsFoldsCaseBeforeComparing(): void
    {
        $track = $this->stream(['format' => 'AAC']);
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('format', 'equals', 'aac'), $track),
        );
    }

    public function testEqualsReportsNoMatchWhenDifferent(): void
    {
        $track = $this->stream(['format' => 'AAC']);
        self::assertSame(
            TrackConditionMatch::NoMatch,
            $this->eval($this->cond('format', 'equals', 'AC3'), $track),
        );
    }

    public function testNotEqualsInvertsEquals(): void
    {
        $track = $this->stream(['format' => 'AAC']);
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('format', 'not_equals', 'AC3'), $track),
        );
    }

    public function testGreaterThanComparesIntegers(): void
    {
        $track = $this->stream(['streamOrder' => 3]);
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('stream_order', 'greater_than', 2), $track),
        );
        self::assertSame(
            TrackConditionMatch::NoMatch,
            $this->eval($this->cond('stream_order', 'greater_than', 3), $track),
        );
    }

    public function testGreaterOrEqualAndLessOperators(): void
    {
        $track = $this->stream(['streamOrder' => 3]);
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('stream_order', 'greater_or_equal', 3), $track),
        );
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('stream_order', 'less_or_equal', 3), $track),
        );
        self::assertSame(
            TrackConditionMatch::NoMatch,
            $this->eval($this->cond('stream_order', 'less_than', 3), $track),
        );
    }

    public function testNumericComparisonAgainstNonIntValueIsNoMatch(): void
    {
        $track = $this->stream(['streamOrder' => 3]);
        // A non-int right-hand value can never satisfy an ordered comparison.
        self::assertSame(
            TrackConditionMatch::NoMatch,
            $this->eval($this->cond('stream_order', 'greater_than', 'x'), $track),
        );
    }

    public function testIsTrueAndIsFalseOnKnownFlag(): void
    {
        $track = $this->stream([], ['default' => TrackFlagState::KnownTrue]);
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('default', 'is_true'), $track),
        );
        self::assertSame(
            TrackConditionMatch::NoMatch,
            $this->eval($this->cond('default', 'is_false'), $track),
        );
    }

    public function testUnknownFlagWithIsUnknownMatchesAndIsKnownDoesNot(): void
    {
        $track = $this->stream([], ['commentary' => TrackFlagState::Unknown]);
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('commentary', 'is_unknown'), $track),
        );
        self::assertSame(
            TrackConditionMatch::NoMatch,
            $this->eval($this->cond('commentary', 'is_known'), $track),
        );
    }

    public function testKnownFlagWithIsKnownMatches(): void
    {
        $track = $this->stream([], ['forced' => TrackFlagState::KnownFalse]);
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('forced', 'is_known'), $track),
        );
    }

    public function testUnknownFlagWithBooleanOperatorIsUnknown(): void
    {
        $track = $this->stream([], ['commentary' => TrackFlagState::Unknown]);
        self::assertSame(
            TrackConditionMatch::Unknown,
            $this->eval($this->cond('commentary', 'is_true'), $track),
        );
    }

    public function testUndLanguageCountsAsBlank(): void
    {
        $track = $this->stream(['language' => 'und']);
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('language', 'is_blank'), $track),
        );
        self::assertSame(
            TrackConditionMatch::NoMatch,
            $this->eval($this->cond('language', 'is_not_blank'), $track),
        );
    }

    public function testNonBlankTitleIsNotBlank(): void
    {
        $track = $this->stream(['title' => 'Commentary']);
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('title', 'is_not_blank'), $track),
        );
    }

    public function testContainsFoldsCase(): void
    {
        $track = $this->stream(['title' => 'Director Commentary']);
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('title', 'contains', 'commentary'), $track),
        );
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('title', 'not_contains', 'forced'), $track),
        );
    }

    public function testOneOfMatchesAnyCandidate(): void
    {
        $track = $this->stream(['format' => 'AC3']);
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('format', 'one_of', ['AAC', 'AC3', 'DTS']), $track),
        );
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('format', 'not_one_of', ['AAC', 'DTS']), $track),
        );
    }

    public function testMatchesRegex(): void
    {
        $track = $this->stream(['title' => 'Episode 12']);
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('title', 'matches_regex', '\\d+'), $track),
        );
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('title', 'not_matches_regex', '^Movie'), $track),
        );
    }

    public function testEqualsFieldComparesAgainstOriginalLanguage(): void
    {
        $track = $this->stream(['language' => 'en']);
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('language', 'equals_field', 'file_original_language'), $track, originalLanguage: 'EN'),
        );
        self::assertSame(
            TrackConditionMatch::NoMatch,
            $this->eval($this->cond('language', 'not_equals_field', 'file_original_language'), $track, originalLanguage: 'en'),
        );
    }

    /** A format test reads every name a setting reads, so the mockup's Format = TrueHD matches. */
    public function testAFormatMatchesByItsCommercialNameAndCodecToo(): void
    {
        $trueHd = $this->stream(['format' => 'MLP FBA', 'formatCommercial' => 'Dolby TrueHD', 'channels' => 8]);
        foreach (['TrueHD', 'truehd', 'MLP FBA', 'Dolby TrueHD'] as $name) {
            self::assertSame(TrackConditionMatch::Match, $this->eval($this->cond('format', 'equals', $name), $trueHd), $name);
            self::assertSame(TrackConditionMatch::NoMatch, $this->eval($this->cond('format', 'not_equals', $name), $trueHd), $name);
        }
        self::assertSame(TrackConditionMatch::Match, $this->eval($this->cond('format', 'contains', 'truehd'), $trueHd));
        self::assertSame(TrackConditionMatch::Match, $this->eval($this->cond('format', 'one_of', ['DTS', 'TrueHD']), $trueHd));
        self::assertSame(TrackConditionMatch::NoMatch, $this->eval($this->cond('format', 'not_one_of', ['DTS', 'TrueHD']), $trueHd));
        self::assertSame(TrackConditionMatch::Match, $this->eval($this->cond('format', 'matches_regex', '^Dolby'), $trueHd));
        self::assertSame(TrackConditionMatch::NoMatch, $this->eval($this->cond('format', 'equals', 'DTS'), $trueHd));
        self::assertSame(TrackConditionMatch::Match, $this->eval($this->cond('format', 'not_contains', 'DTS'), $trueHd));
    }

    /** A language compares as an ISO 639-1 code on both sides, so jpn, ja and Japanese agree. */
    public function testALanguageComparesAsACode(): void
    {
        $japanese = $this->stream(['language' => 'jpn']);
        foreach (['ja', 'JPN', 'Japanese'] as $value) {
            self::assertSame(TrackConditionMatch::Match, $this->eval($this->cond('language', 'equals', $value), $japanese), $value);
        }
        self::assertSame(TrackConditionMatch::NoMatch, $this->eval($this->cond('language', 'not_equals', 'ja'), $japanese));
        self::assertSame(TrackConditionMatch::Match, $this->eval($this->cond('language', 'one_of', ['en', 'ja']), $japanese));
        self::assertSame(TrackConditionMatch::Match, $this->eval($this->cond('language', 'equals_field', 'file_original_language'), $japanese, originalLanguage: 'ja'));
        self::assertSame(TrackConditionMatch::Match, $this->eval($this->cond('file_original_language', 'equals', 'jpn'), $japanese, originalLanguage: 'ja'));
        self::assertSame(TrackConditionMatch::NoMatch, $this->eval($this->cond('language', 'equals', 'jp'), $japanese), 'A value naming no language compares as text.');
    }

    /**
     * A region or a script in the rule compares the whole tag. A tag that states more or less than
     * the rule is never taken for another language, so a rule about every other one leaves it.
     *
     * @param array{0: TrackConditionMatch, 1: TrackConditionMatch} $expected for equals and for not_equals
     */
    #[DataProvider('regionalTags')]
    public function testARegionInARuleComparesTheWholeTag(string $named, string $tag, array $expected): void
    {
        $track = $this->stream(['language' => (string) strtok($tag, '-'), 'rawLanguage' => $tag]);

        self::assertSame($expected[0], $this->eval($this->cond('language', 'equals', $named), $track));
        self::assertSame($expected[0], $this->eval($this->cond('language', 'one_of', ['ja', $named]), $track));
        self::assertSame($expected[1], $this->eval($this->cond('language', 'not_equals', $named), $track));
        self::assertSame($expected[1], $this->eval($this->cond('language', 'not_one_of', ['ja', $named]), $track));
        $turned = new TrackConditionGroup('all', true, [new TrackCondition('language', 'equals', $named)]);
        self::assertSame($expected[1], $this->eval($turned, $track));
    }

    /** @return iterable<string, array{string, string, array{TrackConditionMatch, TrackConditionMatch}}> */
    public static function regionalTags(): iterable
    {
        $is = [TrackConditionMatch::Match, TrackConditionMatch::NoMatch];
        $isNot = [TrackConditionMatch::NoMatch, TrackConditionMatch::Match];
        $cannotSay = [TrackConditionMatch::NoMatch, TrackConditionMatch::Unknown];
        yield 'the same tag' => ['en-US', 'en-us', $is];
        yield 'the same tag of three letters' => ['pt_BR', 'por-BR', $is];
        yield 'another region' => ['en-US', 'en-GB', $isNot];
        yield 'another script' => ['zh-Hant', 'zh-Hans', $isNot];
        yield 'another language' => ['pt-BR', 'es-BR', $isNot];
        yield 'no region' => ['en-US', 'en', $cannotSay];
        yield 'no region in three letters' => ['pt-BR', 'por', $cannotSay];
        yield 'a region beside the script' => ['zh-Hant', 'zh-Hant-TW', $cannotSay];
        yield 'the script without the region' => ['zh-Hant-TW', 'zh-Hant', $cannotSay];
        yield 'a longer region' => ['es-4', 'es-419', $isNot];
        yield 'a rule with no region' => ['pt', 'pt-BR', $is];
        yield 'a rule with no region and no tag' => ['pt', 'pt', $is];
    }

    /** A title's original language is stored with no region, so a region of it changes nothing. */
    public function testARegionOfTheOriginalLanguageComparesTheLanguage(): void
    {
        $track = $this->stream([]);

        self::assertSame(TrackConditionMatch::Match, $this->eval($this->cond('file_original_language', 'equals', 'pt-BR'), $track, originalLanguage: 'pt'));
    }

    /** An After rule reads the language an edit left, and the source's whole tag where none did. */
    public function testAnAfterRuleReadsTheRegionTheStandardRulesLeft(): void
    {
        $evaluator = new TrackConditionEvaluator(new TrackLanguageNormalizer(new LanguageUtils()));
        $after = fn(TrackCompiledStream $track, string $named): TrackConditionMatch => $evaluator->evaluate($this->cond('language', 'equals', $named), $track, 'en', [], CustomRuleTiming::After);
        $track = $this->stream(['language' => 'pt', 'rawLanguage' => 'pt-BR']);

        self::assertSame(TrackConditionMatch::Match, $after($track, 'pt-BR'));
        $track->language = 'es-419';
        self::assertSame(TrackConditionMatch::NoMatch, $after($track, 'pt-BR'));
        self::assertSame(TrackConditionMatch::Match, $after($track, 'es-419'));
    }

    /** A pattern that cannot run on a title proves nothing, so neither operator matches. */
    public function testAPatternThatCannotRunIsUnknown(): void
    {
        $track = $this->stream(['title' => "Director\x92s Cut"]);
        foreach (['matches_regex', 'not_matches_regex'] as $operator) {
            self::assertSame(TrackConditionMatch::Unknown, $this->eval($this->cond('title', $operator, 'Cut'), $track), $operator);
        }
    }

    public function testAFieldWithNoValueYieldsUnknownForEquals(): void
    {
        $track = $this->stream(['streamKind' => StreamKind::Text, 'channels' => null]);
        self::assertSame(
            TrackConditionMatch::Unknown,
            $this->eval($this->cond('channels', 'equals', 2), $track),
        );
    }

    public function testAllCombinatorReportsNoMatchWhenAnyChildFails(): void
    {
        $track = $this->stream(['format' => 'AAC', 'language' => 'en']);
        $group = new TrackConditionGroup('all', false, [
            new TrackCondition('format', 'equals', 'AAC'),
            new TrackCondition('language', 'equals', 'de'),
        ]);
        self::assertSame(TrackConditionMatch::NoMatch, $this->eval($group, $track));
    }

    public function testAnyCombinatorReportsMatchWhenOneChildMatches(): void
    {
        $track = $this->stream(['format' => 'AAC', 'language' => 'en']);
        $group = new TrackConditionGroup('any', false, [
            new TrackCondition('format', 'equals', 'DTS'),
            new TrackCondition('language', 'equals', 'en'),
        ]);
        self::assertSame(TrackConditionMatch::Match, $this->eval($group, $track));
    }

    public function testAllCombinatorUnknownWhenNoFailureButUnknownPresent(): void
    {
        $track = $this->stream(['format' => 'AAC', 'channels' => null]);
        $group = new TrackConditionGroup('all', false, [
            new TrackCondition('format', 'equals', 'AAC'),
            new TrackCondition('channels', 'equals', 2),
        ]);
        self::assertSame(TrackConditionMatch::Unknown, $this->eval($group, $track));
    }

    public function testNegationFlipsMatchToNoMatch(): void
    {
        $track = $this->stream(['format' => 'AAC']);
        $group = new TrackConditionGroup('all', true, [
            new TrackCondition('format', 'equals', 'AAC'),
        ]);
        self::assertSame(TrackConditionMatch::NoMatch, $this->eval($group, $track));
    }

    public function testNegationDoesNotFlipUnknown(): void
    {
        $track = $this->stream(['channels' => null]);
        $group = new TrackConditionGroup('all', true, [
            new TrackCondition('channels', 'equals', 2),
        ]);
        self::assertSame(TrackConditionMatch::Unknown, $this->eval($group, $track));
    }

    public function testEmptyAllGroupMatchesEveryStream(): void
    {
        $track = $this->stream([]);
        $group = new TrackConditionGroup('all', false, []);
        self::assertSame(TrackConditionMatch::Match, $this->eval($group, $track));
    }

    public function testStreamKindCountReadsProvidedCounts(): void
    {
        $track = $this->stream(['streamKind' => StreamKind::Audio]);
        self::assertSame(
            TrackConditionMatch::Match,
            $this->eval($this->cond('stream_kind_count', 'equals', 3), $track, kindCounts: ['audio' => 3]),
        );
    }

    /** A Before rule reads the source, and an After rule the language, title and flags an edit left. */
    public function testAnAfterRuleReadsTheValuesTheStandardRulesLeft(): void
    {
        $track = $this->stream(['language' => 'und', 'title' => 'Signs', 'format' => 'ASS'], ['forced' => TrackFlagState::KnownFalse]);
        $track->language = 'en';
        $track->title = 'Dialogue';
        $track->flags['forced'] = TrackFlagEdit::On;
        $evaluator = new TrackConditionEvaluator(new TrackLanguageNormalizer(new LanguageUtils()));
        $after = fn(TrackConditionGroup $group): TrackConditionMatch => $evaluator->evaluate($group, $track, 'en', [], CustomRuleTiming::After);

        self::assertSame(TrackConditionMatch::NoMatch, $this->eval($this->cond('forced', 'is_true'), $track));
        self::assertSame(TrackConditionMatch::Match, $after($this->cond('forced', 'is_true')));
        self::assertSame(TrackConditionMatch::Match, $this->eval($this->cond('title', 'equals', 'Signs'), $track));
        self::assertSame(TrackConditionMatch::Match, $after($this->cond('title', 'equals', 'Dialogue')));
        self::assertSame(TrackConditionMatch::Match, $this->eval($this->cond('language', 'is_blank'), $track));
        self::assertSame(TrackConditionMatch::Match, $after($this->cond('language', 'equals', 'eng')));
        self::assertSame(TrackConditionMatch::Match, $after($this->cond('format', 'equals', 'ASS')), 'A field no step edits reads the source.');
    }

    // --- helpers -----------------------------------------------------------

    /**
 * @param array<string, int> $kindCounts
 */
    private function eval(
        TrackConditionGroup $group,
        TrackCompiledStream $track,
        string $originalLanguage = 'en',
        array $kindCounts = [],
    ): TrackConditionMatch {
        return (new TrackConditionEvaluator(new TrackLanguageNormalizer(new LanguageUtils())))->evaluate($group, $track, $originalLanguage, $kindCounts);
    }

    private function cond(string $field, string $operator, mixed $value = null): TrackConditionGroup
    {
        return new TrackConditionGroup('all', false, [new TrackCondition($field, $operator, $value)]);
    }

    /**
 * @param array{uid?: string|null, streamKind?: StreamKind, streamOrder?: int, streamKindOrder?: int, language?: string, rawLanguage?: string, title?: string, format?: string, channels?: int|null, channelLayout?: string, serviceKind?: string, formatCommercial?: string} $overrides
 * @param array<string, TrackFlagState> $flags
 */
    private function stream(array $overrides, array $flags = []): TrackCompiledStream
    {
        $snapshot = TrackSnapshotFactory::create(
            $overrides['uid'] ?? 'a',
            $overrides['streamKind'] ?? StreamKind::Audio,
            $overrides['streamOrder'] ?? 0,
            $overrides['streamKindOrder'] ?? 0,
            $overrides['language'] ?? 'en',
            $overrides['rawLanguage'] ?? 'en',
            $overrides['title'] ?? '',
            $overrides['format'] ?? 'AAC',
            array_key_exists('channels', $overrides) ? $overrides['channels'] : 2,
            $overrides['channelLayout'] ?? 'stereo',
            $overrides['serviceKind'] ?? '',
            $flags,
            formatCommercial: $overrides['formatCommercial'] ?? null,
        );
        return new TrackCompiledStream($snapshot);
    }
}
