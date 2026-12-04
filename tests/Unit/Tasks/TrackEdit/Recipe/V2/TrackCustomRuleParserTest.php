<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\TrackCondition;
use App\Tasks\TrackEdit\Recipe\TrackConditionGroup;
use App\Tasks\TrackEdit\Recipe\V2\CustomRuleTiming;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\TrackFlagEdit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrackCustomRuleParserTest extends TestCase
{
    public function testRuleAndChildLimitsAcceptTheBoundaryAndRejectTheNextItem(): void
    {
        $condition = ['kind' => 'condition', 'field' => 'title', 'operator' => 'equals', 'value' => 'Dialogue'];
        $group = ['kind' => 'group', 'combinator' => 'all', 'children' => array_fill(0, 50, $condition)];
        $rules = [];
        for ($index = 1; $index <= 100; $index++) {
            $rules[] = ['id' => sprintf('00000000-0000-4000-8000-%012d', $index), 'match' => $group, 'edits' => []];
        }
        $parser = new TrackCustomRuleParser();
        $accepted = $parser->parse($rules);
        self::assertTrue($accepted->isSuccess(), $accepted->getMessage());
        self::assertCount(100, $accepted->getValue());
        self::assertCount(50, $accepted->getValue()[0]->match->children);
        $tooMany = $parser->parse([...$rules, $rules[0]]);
        self::assertTrue($tooMany->isInvalidArgumentFailure());
        self::assertSame('custom_rules holds more than 100 rules.', $tooMany->getCause()?->getMessage());
        $group['children'][] = $condition;
        $tooManyChildren = $parser->parse([$this->rule($group, [])]);
        self::assertTrue($tooManyChildren->isInvalidArgumentFailure());
        self::assertSame('custom_rules[0].match.children must be a list of at most 50 items.', $tooManyChildren->getCause()?->getMessage());
    }

    public function testLiteralAndRegexEditsAcceptTheirByteLimits(): void
    {
        $literal = str_repeat('a', 1024);
        $pattern = str_repeat('a', 512);
        $group = ['kind' => 'group', 'combinator' => 'all', 'children' => [['kind' => 'condition', 'field' => 'title', 'operator' => 'equals', 'value' => $literal]]];
        $edits = ['language' => ['operation' => 'set', 'value' => 'en'], 'base_title' => ['operation' => 'set', 'value' => $literal], 'title_transforms' => [['operation' => 'append_if_missing', 'value' => $literal], ['operation' => 'regex_replace', 'pattern' => $pattern, 'replacement' => 'b', 'flags' => '']]];
        $result = (new TrackCustomRuleParser())->parse([$this->rule($group, $edits)]);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($literal, $result->getValue()[0]->edits->baseTitleValue);
    }

    private const string ID = '0b9a8c7d-6e5f-4a3b-9c2d-1e0f9a8b7c6d';

    public function testParsesTheTrueHdRuleOfTheMockup(): void
    {
        $raw = [$this->rule(
            match: ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                ['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => 'audio'],
                ['kind' => 'condition', 'field' => 'format', 'operator' => 'equals', 'value' => 'MLP FBA'],
                ['kind' => 'condition', 'field' => 'channels', 'operator' => 'greater_or_equal', 'value' => '8'],
            ]],
            edits: ['disposition' => 'remove'],
        )];

        $result = (new TrackCustomRuleParser())->parse($raw);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $rule = $result->getValue()[0];
        self::assertSame(self::ID, $rule->id);
        self::assertTrue($rule->enabled);
        self::assertCount(3, $rule->match->children);
        $channels = $rule->match->children[2];
        self::assertInstanceOf(TrackCondition::class, $channels);
        self::assertSame(8, $channels->value);
        self::assertSame('remove', $rule->edits->disposition);
        self::assertSame(TrackFlagEdit::Leave, $rule->edits->flag('default'));
    }

    public function testRoundTripsEveryEditAndANestedGroup(): void
    {
        $rule = [
            'id' => self::ID,
            'enabled' => false,
            'timing' => 'before',
            'match' => ['kind' => 'group', 'combinator' => 'any', 'negated' => true, 'children' => [
                ['kind' => 'condition', 'field' => 'commentary', 'operator' => 'is_true'],
                ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                    ['kind' => 'condition', 'field' => 'language', 'operator' => 'one_of', 'value' => ['en', 'es-419']],
                    ['kind' => 'condition', 'field' => 'language', 'operator' => 'not_equals_field', 'value' => 'file_original_language'],
                    ['kind' => 'condition', 'field' => 'title', 'operator' => 'matches_regex', 'value' => '^Commentary'],
                    ['kind' => 'condition', 'field' => 'stream_kind_order', 'operator' => 'one_of', 'value' => [0, 1]],
                ]],
            ]],
            'edits' => [
                'disposition' => 'keep',
                'language' => ['operation' => 'set', 'value' => 'es-419'],
                'base_title' => ['operation' => 'template', 'value' => '{language_name} {codec}'],
                'title_transforms' => [
                    ['operation' => 'append_if_missing', 'value' => ' (Dub)'],
                    ['operation' => 'regex_replace', 'pattern' => '\s+', 'replacement' => ' ', 'flags' => 'u'],
                ],
                'flags' => ['default' => 'off', 'forced' => 'on'],
            ],
        ];

        $result = (new TrackCustomRuleParser())->parse([$rule]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($rule, $result->getValue()[0]->toArray());
        self::assertInstanceOf(TrackConditionGroup::class, $result->getValue()[0]->match->children[1]);
    }

    public function testAnEmptyListIsNoRule(): void
    {
        $result = (new TrackCustomRuleParser())->parse([]);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    /**
     * @param array<string, mixed> $match
     * @param array<string, mixed> $edits
     */
    #[DataProvider('refusals')]
    public function testRefusesAnInvalidRuleWithItsPath(array $match, array $edits, string $message): void
    {
        $result = (new TrackCustomRuleParser())->parse([$this->rule($match, $edits)]);

        self::assertTrue($result->isFailure(), 'Expected a refusal: ' . $message);
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame($message, $result->getCause()?->getMessage());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, string}>
     */
    public static function refusals(): iterable
    {
        $all = ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => []];
        $with = static fn(array $condition): array => ['kind' => 'group', 'combinator' => 'all', 'children' => [['kind' => 'condition'] + $condition]];

        yield 'an output position field' => [$with(['field' => 'output_order', 'operator' => 'equals', 'value' => 0]), [], 'custom_rules[0].match.children[0].field is not a field a custom rule can test.'];
        yield 'an output kind position field' => [$with(['field' => 'output_kind_order', 'operator' => 'equals', 'value' => 0]), [], 'custom_rules[0].match.children[0].field is not a field a custom rule can test.'];
        yield 'an operator the field does not offer' => [$with(['field' => 'channels', 'operator' => 'contains', 'value' => '6']), [], 'custom_rules[0].match.children[0].operator is not an operator the field channels offers.'];
        yield 'a flag test with a value' => [$with(['field' => 'forced', 'operator' => 'is_true', 'value' => true]), [], 'custom_rules[0].match.children[0].value must be absent, because a flag test takes no value.'];
        yield 'a whole number field with text' => [$with(['field' => 'channels', 'operator' => 'equals', 'value' => 'six']), [], 'custom_rules[0].match.children[0].value must be a whole number for the field channels.'];
        yield 'an empty list' => [$with(['field' => 'language', 'operator' => 'one_of', 'value' => []]), [], 'custom_rules[0].match.children[0].value must be a list of at least one value.'];
        yield 'a list for a single value' => [$with(['field' => 'title', 'operator' => 'equals', 'value' => ['a']]), [], 'custom_rules[0].match.children[0].value must be a single value.'];
        yield 'a field comparison with another target' => [$with(['field' => 'language', 'operator' => 'equals_field', 'value' => 'title']), [], 'custom_rules[0].match.children[0].value must be file_original_language.'];
        yield 'an invalid regular expression' => [$with(['field' => 'title', 'operator' => 'matches_regex', 'value' => '(']), [], 'custom_rules[0].match.children[0].value is not a valid regular expression.'];
        yield 'a blank text to contain' => [$with(['field' => 'title', 'operator' => 'contains', 'value' => ' ']), [], 'custom_rules[0].match.children[0].value must not be blank for contains, because every track contains it.'];
        yield 'a blank text not to contain' => [$with(['field' => 'format', 'operator' => 'not_contains', 'value' => '']), [], 'custom_rules[0].match.children[0].value must not be blank for not_contains, because every track contains it.'];
        yield 'an unknown node kind' => [['kind' => 'group', 'combinator' => 'all', 'children' => [['kind' => 'rule']]], [], 'custom_rules[0].match.children[0].kind must be group or condition.'];
        yield 'an empty any group' => [['kind' => 'group', 'combinator' => 'any', 'children' => []], [], 'custom_rules[0].match is an any group with no condition, which matches nothing.'];
        yield 'an unknown combinator' => [['kind' => 'group', 'combinator' => 'xor', 'children' => []], [], 'custom_rules[0].match.combinator must be all or any.'];
        yield 'negated must be a boolean' => [['kind' => 'group', 'combinator' => 'all', 'negated' => 'no', 'children' => []], [], 'custom_rules[0].match.negated must be true or false.'];
        yield 'groups nested too deep' => [self::nested(7), [], 'custom_rules[0].match.children[0].children[0].children[0].children[0].children[0].children[0] nests groups deeper than 5 levels.'];
        yield 'a phase key' => [$all + ['phase' => 'source'], [], 'custom_rules[0].match.phase is not a known key.'];
        yield 'an unknown disposition' => [$all, ['disposition' => 'delete'], 'custom_rules[0].edits.disposition must be leave, keep, or remove.'];
        yield 'an unknown edit' => [$all, ['position' => 0], 'custom_rules[0].edits.position is not a known key.'];
        yield 'a language that is not a code' => [$all, ['language' => ['operation' => 'set', 'value' => 'English']], 'custom_rules[0].edits.language.value must be a language code such as en or es-419.'];
        yield 'a set without a value' => [$all, ['language' => ['operation' => 'set']], 'custom_rules[0].edits.language.value is required for set.'];
        yield 'a leave with a value' => [$all, ['base_title' => ['operation' => 'leave', 'value' => 'x']], 'custom_rules[0].edits.base_title.value must be absent for leave.'];
        yield 'an unknown title operation' => [$all, ['base_title' => ['operation' => 'clear']], 'custom_rules[0].edits.base_title.operation must be one of leave, set, language_name, template.'];
        yield 'an unknown template token' => [$all, ['base_title' => ['operation' => 'template', 'value' => '{nope}']], 'custom_rules[0].edits.base_title.value uses the unknown title token {nope}.'];
        yield 'an unknown transform' => [$all, ['title_transforms' => [['operation' => 'uppercase']]], 'custom_rules[0].edits.title_transforms[0].operation must be append_if_missing, prepend_if_missing, or regex_replace.'];
        yield 'an invalid transform pattern' => [$all, ['title_transforms' => [['operation' => 'regex_replace', 'pattern' => '[', 'replacement' => '']]], 'custom_rules[0].edits.title_transforms[0].pattern is not a valid regular expression.'];
        yield 'an unknown flag' => [$all, ['flags' => ['sdh' => 'on']], 'custom_rules[0].edits.flags.sdh is not a known key.'];
        yield 'an unknown flag decision' => [$all, ['flags' => ['default' => 'yes']], 'custom_rules[0].edits.flags.default must be leave, on, or off.'];
    }

    /** A missing timing reads as before, and an After rule keeps its title and other flag edits. */
    public function testATimingReadsAsBeforeUnlessItIsAfter(): void
    {
        $parser = new TrackCustomRuleParser();
        $all = ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => []];

        $missing = $parser->parse([$this->rule($all, [])]);
        self::assertSame(CustomRuleTiming::Before, $missing->getValue()[0]->timing);

        $edits = [
            'base_title' => ['operation' => 'set', 'value' => 'Signs'],
            'title_transforms' => [['operation' => 'append_if_missing', 'value' => '(Songs)']],
            'flags' => ['hearing_impaired' => 'off', 'commentary' => 'on'],
        ];
        $after = $parser->parse([['timing' => 'after'] + $this->rule($all, $edits)]);
        self::assertTrue($after->isSuccess(), $after->getMessage());
        self::assertSame(CustomRuleTiming::After, $after->getValue()[0]->timing);
        self::assertSame('after', $after->getValue()[0]->toArray()['timing']);

        $unknown = $parser->parse([['timing' => 'later'] + $this->rule($all, [])]);
        self::assertSame('custom_rules[0].timing must be before or after.', $unknown->getCause()?->getMessage());
    }

    /**
     * @param array<string, mixed> $edits
     */
    #[DataProvider('afterRefusals')]
    public function testAnAfterRuleRefusesWhatTheStandardRulesDecided(array $edits, string $message): void
    {
        $all = ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => []];
        $result = (new TrackCustomRuleParser())->parse([['timing' => 'after'] + $this->rule($all, $edits)]);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame($message, $result->getCause()?->getMessage());
        self::assertTrue((new TrackCustomRuleParser())->parse([$this->rule($all, $edits)])->isSuccess(), 'A Before rule takes the same edit.');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function afterRefusals(): iterable
    {
        $tail = ' must be leave in a rule that runs after the standard rules.';
        yield 'remove' => [['disposition' => 'remove'], 'custom_rules[0].edits.disposition' . $tail];
        yield 'keep' => [['disposition' => 'keep'], 'custom_rules[0].edits.disposition' . $tail];
        yield 'a language' => [['language' => ['operation' => 'set', 'value' => 'en']], 'custom_rules[0].edits.language.operation' . $tail];
        yield 'the default flag' => [['flags' => ['default' => 'on']], 'custom_rules[0].edits.flags.default' . $tail];
        yield 'the forced flag' => [['flags' => ['forced' => 'off']], 'custom_rules[0].edits.flags.forced' . $tail];
    }

    public function testRefusesABadIdARepeatedIdAndAnEnabledThatIsNotABoolean(): void
    {
        $parser = new TrackCustomRuleParser();
        $all = ['kind' => 'group', 'combinator' => 'all', 'children' => []];

        $badId = $parser->parse([['id' => 'uuid', 'match' => $all, 'edits' => []]]);
        self::assertSame('custom_rules[0].id must be a UUID v4.', $badId->getCause()?->getMessage());

        $repeated = $parser->parse([$this->rule($all, []), $this->rule($all, [])]);
        self::assertSame('custom_rules[1].id repeats the ID of an earlier rule.', $repeated->getCause()?->getMessage());

        $enabled = $parser->parse([['id' => self::ID, 'enabled' => 1, 'match' => $all, 'edits' => []]]);
        self::assertSame('custom_rules[0].enabled must be true or false.', $enabled->getCause()?->getMessage());

        $phase = $parser->parse([['id' => self::ID, 'phase' => 'output', 'match' => $all, 'edits' => []]]);
        self::assertSame('custom_rules[0].phase is not a known key.', $phase->getCause()?->getMessage());

        $missingMatch = $parser->parse([['id' => self::ID, 'edits' => []]]);
        self::assertSame('custom_rules[0].match must be an object.', $missingMatch->getCause()?->getMessage());
    }

    /**
     * @param array<string, mixed> $match
     * @param array<string, mixed> $edits
     * @return array<string, mixed>
     */
    private function rule(array $match, array $edits): array
    {
        return ['id' => self::ID, 'enabled' => true, 'match' => $match, 'edits' => $edits];
    }

    /** @return array<string, mixed> */
    private static function nested(int $depth): array
    {
        $group = ['kind' => 'group', 'combinator' => 'all', 'children' => []];
        for ($level = 1; $level < $depth; $level++) {
            $group = ['kind' => 'group', 'combinator' => 'all', 'children' => [$group]];
        }

        return $group;
    }
}
