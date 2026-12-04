<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Core\Utils\LanguageUtils;
use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;
use App\Tasks\TrackEdit\Compiler\TrackConditionEvaluator;
use App\Tasks\TrackEdit\Compiler\TrackConditionMatch;
use App\Tasks\TrackEdit\Recipe\TrackCondition;
use App\Tasks\TrackEdit\Recipe\TrackConditionGroup;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `fieldValue()`'s dispatch table and the operator families that read it.
 *
 * An Infection run left 36 escaped mutants here, twelve of them arms of the one `match`:
 * a field wired to the wrong property, or dropped so it falls to `default => null`,
 * changes which tracks a recipe selects and therefore which files get edited. And
 * nothing downstream re-derives it. {@see TrackConditionEvaluatorTest} covers the
 * operators against a handful of fields. This file covers the whole table, each field
 * carrying a value distinct from every other, read from the source even where an
 * edit differs.
 */
final class TrackConditionEvaluatorFieldsTest extends TestCase
{
    // The field table

    /**
 * Every field, each reading a value no other field on the same track carries.
 * A swapped or dropped arm cannot produce the right answer for both members of
 * any pair here.
 *
 * @return iterable<string, array{string, mixed}>
 */
    public static function fieldValues(): iterable
    {
        yield 'stream_kind' => ['stream_kind', 'text'];
        yield 'stream_order' => ['stream_order', 7];
        yield 'stream_kind_order' => ['stream_kind_order', 3];
        yield 'format' => ['format', 'PGS'];
        yield 'channels' => ['channels', 6];
        yield 'channel_layout' => ['channel_layout', '5.1'];
        yield 'service_kind' => ['service_kind', 'CM'];
        yield 'file_original_language' => ['file_original_language', 'ja'];
    }

    #[DataProvider('fieldValues')]
    public function testEachPhaseIndependentFieldReadsItsOwnProperty(string $field, mixed $expected): void
    {
        $track = $this->distinctStream();

        self::assertSame(
            TrackConditionMatch::Match,
            $this->evaluate($this->cond($field, 'equals', $expected), $track),
            $field . ' must equal its own source value',
        );
    }

    /**
 * Language and title read the source even where the compiled track carries an edit,
 * because custom rules run before any edit.
 *
 * @return iterable<string, array{string, string, string}>
 */
    public static function editableFields(): iterable
    {
        // field, source value, edited value
        yield 'language' => ['language', 'ja', 'de'];
        yield 'title' => ['title', 'Source Title', 'Edited Title'];
    }

    #[DataProvider('editableFields')]
    public function testAnEditableFieldReadsTheSourceValue(string $field, string $sourceValue, string $editedValue): void
    {
        $track = $this->distinctStream();

        self::assertSame(TrackConditionMatch::Match, $this->evaluate($this->cond($field, 'equals', $sourceValue), $track));
        self::assertSame(TrackConditionMatch::NoMatch, $this->evaluate($this->cond($field, 'equals', $editedValue), $track));
    }

    /**
 * The seven flags share one `match` arm, so a name dropped from that list falls
 * to `default => null` and reads as *unknown*. Which silently turns every
 * "subtitle is forced" style rule into a no-op. Each flag is given the opposite
 * source state from its neighbors so a swap is visible too.
 *
 * @return iterable<string, array{string, bool}>
 */
    public static function flagFields(): iterable
    {
        yield 'default' => ['default', true];
        yield 'forced' => ['forced', false];
        yield 'enabled' => ['enabled', true];
        yield 'hearing_impaired' => ['hearing_impaired', false];
        yield 'visual_impaired' => ['visual_impaired', true];
        yield 'commentary' => ['commentary', false];
        yield 'original' => ['original', true];
    }

    #[DataProvider('flagFields')]
    public function testEachFlagFieldReadsItsOwnSourceState(string $flag, bool $sourceState): void
    {
        $track = $this->distinctStream();

        self::assertSame(
            $sourceState ? TrackConditionMatch::Match : TrackConditionMatch::NoMatch,
            $this->evaluate($this->cond($flag, 'is_true'), $track),
        );
    }

    /** A flag reads the source state even where the compiled track carries an edit. */
    public function testAFlagReadsTheSourceRatherThanAnEdit(): void
    {
        $track = $this->distinctStream();
        $track->flags['forced'] = TrackFlagEdit::On;

        self::assertSame(TrackConditionMatch::NoMatch, $this->evaluate($this->cond('forced', 'is_true'), $track));
    }

    /** A kind the counts array does not mention has zero streams, not one. */
    public function testAnUncountedStreamKindReadsAsZero(): void
    {
        $track = $this->distinctStream();

        self::assertSame(
            TrackConditionMatch::Match,
            $this->evaluate($this->cond('stream_kind_count', 'equals', 0), $track, kindCounts: ['audio' => 2]),
        );
        self::assertSame(
            TrackConditionMatch::Match,
            $this->evaluate($this->cond('stream_kind_count', 'equals', 5), $track, kindCounts: ['text' => 5]),
        );
    }

    // Operator families

    /**
 * `is_true`/`is_false` coerce, because most fields are not booleans: a non-empty
 * title is "true". Comparing the raw value instead makes every non-boolean field
 * answer `is_false`, silently.
 */
    public function testIsTrueCoercesANonBooleanField(): void
    {
        $track = $this->distinctStream();

        self::assertSame(TrackConditionMatch::Match, $this->evaluate($this->cond('title', 'is_true'), $track));
        self::assertSame(TrackConditionMatch::NoMatch, $this->evaluate($this->cond('title', 'is_false'), $track));
    }

    /** Whitespace is blank. A title of three spaces is not a title. */
    public function testAWhitespaceOnlyValueIsBlank(): void
    {
        $track = $this->stream(['title' => '   ']);

        self::assertSame(TrackConditionMatch::Match, $this->evaluate($this->cond('title', 'is_blank'), $track));
        self::assertSame(TrackConditionMatch::NoMatch, $this->evaluate($this->cond('title', 'is_not_blank'), $track));
    }

    /**
 * "und" counts as blank for a *language* and only for a language. A title of
 * "und" is a title. Treating it as blank would make a rule for untitled tracks
 * fire on a real one.
 */
    public function testUndIsBlankForALanguageAndNotForAnyOtherField(): void
    {
        $language = $this->stream(['language' => 'UND']);
        self::assertSame(
            TrackConditionMatch::Match,
            $this->evaluate($this->cond('language', 'is_blank'), $language),
            'The und check folds case.',
        );

        $title = $this->stream(['title' => 'und']);
        self::assertSame(
            TrackConditionMatch::NoMatch,
            $this->evaluate($this->cond('title', 'is_blank'), $title),
        );
    }

    /**
 * A numeric operator needs integers on both sides. A recipe comparing a stream
 * order against a string is a broken rule, and "no match" is the answer. Not a
 * PHP string comparison that happens to order `3` before `x`.
 *
 * @return iterable<string, array{string}>
 */
    public static function orderingOperators(): iterable
    {
        yield 'greater_than' => ['greater_than'];
        yield 'greater_or_equal' => ['greater_or_equal'];
        yield 'less_than' => ['less_than'];
        yield 'less_or_equal' => ['less_or_equal'];
    }

    #[DataProvider('orderingOperators')]
    public function testANonIntegerOperandNeverMatchesAnOrderingOperator(string $operator): void
    {
        $track = $this->distinctStream();

        self::assertSame(
            TrackConditionMatch::NoMatch,
            $this->evaluate($this->cond('stream_order', $operator, 'x'), $track),
            'an integer field against a string operand',
        );
        self::assertSame(
            TrackConditionMatch::NoMatch,
            $this->evaluate($this->cond('format', $operator, 3), $track),
            'a string field against an integer operand',
        );
    }

    /**
 * `~` is the delimiter this class wraps every recipe pattern in, so a `~` inside
 * the user's own pattern is escaped. Unescaped it closes the pattern early and
 * the remainder becomes modifier characters. A different match, not an error.
 */
    public function testATildeInsideARegexIsEscapedRatherThanClosingThePattern(): void
    {
        $track = $this->stream(['title' => 'Audio ~ Commentary']);

        self::assertSame(
            TrackConditionMatch::Match,
            $this->evaluate($this->cond('title', 'matches_regex', 'o ~ C'), $track),
        );
        self::assertSame(
            TrackConditionMatch::NoMatch,
            $this->evaluate($this->cond('title', 'not_matches_regex', 'o ~ C'), $track),
        );
    }

    /**
 * Each operator family answers and stops. Falling through to the next block
 * re-answers the same condition under a different rule, which is how a
 * `matches_regex` ends up decided by string equality.
 *
 * @return iterable<string, array{string, mixed, TrackConditionMatch}>
 */
    public static function operatorFamiliesThatMustNotFallThrough(): iterable
    {
        // A value that is neither equal to the field nor a substring of it, so a
        // fall-through to the equals/contains rule below would answer differently.
        yield 'is_known' => ['is_known', null, TrackConditionMatch::Match];
        yield 'is_unknown' => ['is_unknown', null, TrackConditionMatch::NoMatch];
        yield 'is_true' => ['is_true', null, TrackConditionMatch::Match];
        yield 'is_false' => ['is_false', null, TrackConditionMatch::NoMatch];
        yield 'is_blank' => ['is_blank', null, TrackConditionMatch::NoMatch];
        yield 'is_not_blank' => ['is_not_blank', null, TrackConditionMatch::Match];
        yield 'matches_regex' => ['matches_regex', '^Source', TrackConditionMatch::Match];
        yield 'not_matches_regex' => ['not_matches_regex', '^Source', TrackConditionMatch::NoMatch];
        yield 'contains' => ['contains', 'source', TrackConditionMatch::Match];
        yield 'not_contains' => ['not_contains', 'source', TrackConditionMatch::NoMatch];
        yield 'one_of' => ['one_of', ['Other Title', 'Source Title'], TrackConditionMatch::Match];
        yield 'not_one_of' => ['not_one_of', ['Other Title', 'Source Title'], TrackConditionMatch::NoMatch];
        yield 'equals' => ['equals', 'Source Title', TrackConditionMatch::Match];
        yield 'not_equals' => ['not_equals', 'Source Title', TrackConditionMatch::NoMatch];
    }

    #[DataProvider('operatorFamiliesThatMustNotFallThrough')]
    public function testEachOperatorFamilyAnswersOnItsOwnTerms(string $operator, mixed $operand, TrackConditionMatch $expected): void
    {
        $track = $this->distinctStream();

        self::assertSame(
            $expected,
            $this->evaluate($this->cond('title', $operator, $operand), $track),
        );
    }

    /**
 * `one_of` stops at the first hit. But only the answer is observable, so the
 * list must still be searched past its first element. A list whose match is last
 * is the case a truncated search gets wrong.
 */
    public function testOneOfSearchesTheWholeCandidateList(): void
    {
        $track = $this->distinctStream();

        self::assertSame(
            TrackConditionMatch::Match,
            $this->evaluate($this->cond('title', 'one_of', ['a', 'b', 'c', 'Source Title']), $track),
        );
        self::assertSame(
            TrackConditionMatch::NoMatch,
            $this->evaluate($this->cond('title', 'one_of', ['a', 'b', 'c']), $track),
        );
    }

    /** A `one_of` whose operand is not a list matches nothing rather than throwing. */
    public function testOneOfWithANonListOperandMatchesNothing(): void
    {
        $track = $this->distinctStream();

        self::assertSame(
            TrackConditionMatch::NoMatch,
            $this->evaluate($this->cond('title', 'one_of', 'Source Title'), $track),
        );
    }

    /**
 * Equality folds case whenever *either* side is a string, so an integer field
 * compared against its own value written as text still matches. Requiring both
 * to be strings drops back to a strict `===` that no int/string pair can pass.
 */
    public function testEqualityFoldsWhenEitherSideIsAString(): void
    {
        $track = $this->distinctStream();

        self::assertSame(
            TrackConditionMatch::Match,
            $this->evaluate($this->cond('channels', 'equals', '6'), $track),
            'an integer field against a string operand',
        );
        self::assertSame(
            TrackConditionMatch::Match,
            $this->evaluate($this->cond('stream_kind', 'equals', 'TEXT'), $track),
            'a string field against a string operand, folded',
        );
    }

    /**
 * The fold is `mb_strtolower`, not `strtolower`: the latter is ASCII-only, so a
 * recipe written in lower case would stop matching an accented title.
 */
    public function testTheFoldReachesBeyondAscii(): void
    {
        $track = $this->stream(['title' => 'VERSION FRANÇAISE']);

        self::assertSame(
            TrackConditionMatch::Match,
            $this->evaluate($this->cond('title', 'equals', 'version française'), $track),
        );
        self::assertSame(
            TrackConditionMatch::Match,
            $this->evaluate($this->cond('title', 'contains', 'française'), $track),
        );
    }

    // Fixtures

    /** @param array<string, int> $kindCounts */
    private function evaluate(
        TrackConditionGroup $group,
        TrackCompiledStream $track,
        string $originalLanguage = 'ja',
        array $kindCounts = [],
    ): TrackConditionMatch {
        return (new TrackConditionEvaluator(new TrackLanguageNormalizer(new LanguageUtils())))->evaluate($group, $track, $originalLanguage, $kindCounts);
    }

    private function cond(string $field, string $operator, mixed $value = null): TrackConditionGroup
    {
        return new TrackConditionGroup('all', false, [new TrackCondition($field, $operator, $value)]);
    }

    /**
 * A text stream on which every readable field carries a value no other field
 * carries, and whose edited language and title differ from their source. The seven
 * flags alternate so a swapped pair is visible.
 */
    private function distinctStream(): TrackCompiledStream
    {
        $track = new TrackCompiledStream(TrackSnapshotFactory::create(
            'uid-1',
            StreamKind::Text,
            7,
            3,
            'ja',
            'ja-JP',
            'Source Title',
            'PGS',
            6,
            '5.1',
            'CM',
            [
                'default' => TrackFlagState::KnownTrue,
                'forced' => TrackFlagState::KnownFalse,
                'enabled' => TrackFlagState::KnownTrue,
                'hearing_impaired' => TrackFlagState::KnownFalse,
                'visual_impaired' => TrackFlagState::KnownTrue,
                'commentary' => TrackFlagState::KnownFalse,
                'original' => TrackFlagState::KnownTrue,
            ],
        ));
        $track->language = 'de';
        $track->title = 'Edited Title';

        return $track;
    }

    /**
 * @param array{language?: string, title?: string} $overrides
 */
    private function stream(array $overrides): TrackCompiledStream
    {
        return new TrackCompiledStream(TrackSnapshotFactory::create(
            'a',
            StreamKind::Audio,
            0,
            0,
            $overrides['language'] ?? 'en',
            'en',
            $overrides['title'] ?? '',
            'AAC',
            2,
            'stereo',
            '',
            [],
        ));
    }
}
