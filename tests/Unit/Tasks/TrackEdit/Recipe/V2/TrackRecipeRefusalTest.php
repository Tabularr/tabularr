<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeRefusal;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A refused recipe says which control it means, in the builder's words, and what to do.
 *
 * Every value of a whole recipe is replaced in turn by ones the parser refuses, so a new refusal
 * is held to the rule without a case of its own.
 */
final class TrackRecipeRefusalTest extends TestCase
{
    /** A key as the recipe spells it: dotted, indexed, or with an underscore. */
    private const string RAW_KEY = '/\w+\.\w|\w\[\d|[a-z]_[a-z]/';

    /** @var list<mixed> What each value is replaced by. */
    private const array WRONG = [null, 0, 1.5, 100000, '', 'zz-9', '(', '{nonsense}', true, [], ['x'], ['x' => 1], [[]], 'LONG', 'MANY'];

    #[DataProvider('places')]
    public function testAPathNamesItsControl(string $path, string $place): void
    {
        self::assertSame($place, TrackRecipeRefusal::place($path));
    }

    /** @return iterable<string, array{string, string}> */
    public static function places(): iterable
    {
        yield 'a setting' => ['text.names.template', 'Track Names under Subtitles'];
        yield 'an exception' => ['text.names.exceptions[1].template', 'Exception 2 of Track Names under Subtitles'];
        yield 'a sort rule' => ['audio.order.rules[0].values[3]', 'Sort rule 1 of Order under Audio'];
        yield 'a track type' => ['video.tracks', 'Video'];
        yield 'the recipe' => ['track_recipe.version', 'This preset'];
        yield 'the rules' => ['custom_rules', 'Custom Rules'];
        yield 'a rule' => ['custom_rules[2].timing', 'Custom rule 3'];
        yield 'a condition' => ['custom_rules[0].match.children[1].value', 'A condition of custom rule 1'];
        yield 'an action' => ['custom_rules[0].edits.flags.forced', 'An action of custom rule 1'];
    }

    public function testAnEmptyTemplateSaysWhatToDo(): void
    {
        $refused = $this->parser()->parse(['version' => 2, 'text' => ['names' => ['mode' => 'template', 'template' => '']]]);

        self::assertTrue($refused->isFailure());
        self::assertSame('Track Names under Subtitles has no template. Type one, or choose another mode.', $refused->getMessage());
        self::assertSame('text.names.template is empty.', $refused->getCause()?->getMessage(), 'The log keeps the path.');
    }

    public function testNoReasonHoldsARawKey(): void
    {
        $reasons = [];
        foreach ($this->broken($this->recipe()) as $recipe) {
            $parsed = $this->parser()->parse(Cast::toStringKeyedArray($recipe));
            if ($parsed->isFailure()) {
                $reasons[$parsed->getMessage()] = $parsed->getCause()?->getMessage() ?? '';
            }
        }

        self::assertGreaterThan(40, count($reasons), 'The recipe reaches most refusals.');
        foreach ($reasons as $reason => $technical) {
            // What a person typed is theirs to read back.
            $own = str_replace(['{nonsense}', 'zz-9'], '', $reason);
            self::assertDoesNotMatchRegularExpression(self::RAW_KEY, $own, $technical);
            self::assertMatchesRegularExpression('/^[A-Z].*\. [A-Z][^.]*\.$/', $reason, 'It says what is wrong, then what to do.');
        }
    }

    /**
     * The recipe with each value replaced, and with an unknown key in each object.
     *
     * @param array<array-key, mixed> $recipe
     * @return iterable<array<array-key, mixed>>
     */
    private function broken(array $recipe): iterable
    {
        foreach ($recipe as $key => $value) {
            foreach (self::WRONG as $wrong) {
                yield [$key => match ($wrong) {
                    'LONG' => str_repeat('a', 2000),
                    'MANY' => array_fill(0, 120, is_array($value) ? ($value[0] ?? 'en') : 'en'),
                    default => $wrong,
                }] + $recipe;
            }
            if (is_array($value)) {
                foreach ($this->broken($value) as $inner) {
                    yield [$key => $this->inOrder($value, $inner)] + $recipe;
                }
            }
        }
        yield $recipe + ['nope' => 1];
        yield [...$recipe, ...$recipe];
    }

    /**
     * A broken list stays a list where the one it came from is one.
     *
     * @param array<array-key, mixed> $was
     * @param array<array-key, mixed> $now
     * @return array<array-key, mixed>
     */
    private function inOrder(array $was, array $now): array
    {
        if (array_is_list($was) && !array_key_exists('nope', $now)) {
            ksort($now);
        }

        return $now;
    }

    /** @return array<string, mixed> A recipe that uses every setting and every kind of rule. */
    private function recipe(): array
    {
        $tracks = [
            'keep' => ['mode' => 'only', 'languages' => ['en', 'ja'], 'remove_no_language' => false, 'one_per_language' => true, 'if_none_match' => 'keep_all'],
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['en']], ['by' => 'commentary', 'direction' => 'last'], ['by' => 'format', 'values' => ['AAC']]]],
            'default' => ['mode' => 'language', 'language' => 'en'],
            'missing_language' => ['mode' => 'language', 'language' => 'en'],
            'names' => ['mode' => 'template', 'template' => '{language_name}', 'exceptions' => [['role' => 'commentary', 'template' => 'Commentary'], ['role' => 'forced', 'template' => 'Forced']]],
        ];
        $text = $tracks;
        $text['order']['rules'] = [$tracks['order']['rules'][0]];
        $text['default'] = ['mode' => 'position', 'position' => 1];
        $condition = static fn(string $field, string $operator, mixed $value): array => ['kind' => 'condition', 'field' => $field, 'operator' => $operator, 'value' => $value];
        $rule = static fn(string $id, array $edits, string $timing): array => [
            'id' => "11111111-1111-4111-8111-11111111111$id", 'enabled' => true, 'timing' => $timing,
            'match' => ['kind' => 'group', 'combinator' => 'any', 'negated' => false, 'children' => [
                $condition('channels', 'equals', 6), $condition('title', 'contains', 'x'), $condition('title', 'matches_regex', 'x'),
                $condition('language', 'one_of', ['en']), $condition('default', 'is_true', null), $condition('language', 'equals_field', 'file_original_language'),
                ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [$condition('title', 'is_blank', null)]],
            ]],
            'edits' => $edits,
        ];

        return [
            'version' => 2,
            'audio' => ['names' => ['exceptions' => [['role' => 'commentary', 'template' => 'C']]] + $tracks['names']] + $tracks,
            'text' => ['forced' => ['mode' => 'from_title'], 'sdh' => ['mode' => 'clear'], 'names' => ['exceptions' => [['role' => 'forced', 'template' => 'F']]] + $tracks['names']] + $text,
            'video' => ['default' => $text['default'], 'missing_language' => $tracks['missing_language'], 'names' => ['mode' => 'template', 'template' => 'V']],
            'custom_rules' => [
                $rule('1', ['disposition' => 'leave', 'language' => ['operation' => 'set', 'value' => 'en'], 'base_title' => ['operation' => 'template', 'value' => '{language_name}'], 'title_transforms' => [
                    ['operation' => 'append_if_missing', 'value' => 'x'], ['operation' => 'regex_replace', 'pattern' => 'a', 'replacement' => 'b', 'flags' => 'i'],
                ], 'flags' => ['forced' => 'on']], 'before'),
                $rule('2', ['base_title' => ['operation' => 'set', 'value' => 'x'], 'flags' => ['commentary' => 'on']], 'after'),
            ],
        ];
    }

    private function parser(): TrackRecipeV2Parser
    {
        return new TrackRecipeV2Parser(new TrackLanguageNormalizer(new LanguageUtils()), new TrackCustomRuleParser());
    }
}
