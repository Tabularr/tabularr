<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Core\Utils\LanguageUtils;
use App\Tasks\TrackEdit\Compiler\TrackCompilationPreview;
use App\Tasks\TrackEdit\Compiler\TrackConditionEvaluator;
use App\Tasks\TrackEdit\Compiler\TrackKeepSelector;
use App\Tasks\TrackEdit\Compiler\TrackRecipeV2Compiler;
use App\Tasks\TrackEdit\Compiler\TrackSafetyValidator;
use App\Tasks\TrackEdit\Compiler\TrackSortRuleSorter;
use App\Tasks\TrackEdit\Compiler\TrackTitleTransformer;
use App\Tasks\TrackEdit\Recipe\TrackRecipeCodec;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshotFactory;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use App\Web\Services\TrackEditor\TrackCustomRuleFormMapper;
use App\Web\Services\TrackEditor\TrackPresetFormMapper;
use PHPUnit\Framework\TestCase;

/**
 * The Custom rules rows of the Tracks Preset Builder, read from a stored recipe and from a
 * posted form, written back as the recipe the parser validates, and changed by the
 * structural edits the section posts.
 */
final class TrackCustomRuleFormMapperTest extends TestCase
{
    private const string RULE_ID = '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b';

    /** The rule of final.html: IF Audio Format = TrueHD AND Audio Channels ≥ 8 THEN Remove the track. */
    private const array MOCKUP_RULE_FORM = [
        'id' => self::RULE_ID,
        'enabled' => '1',
        'conditions' => [
            ['source' => 'audio', 'field' => 'format', 'operator' => 'equals', 'value' => 'TrueHD'],
            ['join' => 'and', 'source' => 'audio', 'field' => 'channels', 'operator' => 'greater_or_equal', 'value' => '8'],
        ],
        'actions' => [['type' => 'remove']],
    ];

    public function testThePostedMockupRuleIsATrackTypeTestBesideEachCondition(): void
    {
        $recipe = TrackCustomRuleFormMapper::toRecipe(TrackCustomRuleFormMapper::state([self::MOCKUP_RULE_FORM]));
        $parsed = $this->parse($recipe);

        $audio = static fn(array $condition): array => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
            ['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => 'audio'],
            ['kind' => 'condition'] + $condition,
        ]];
        self::assertSame([[
            'id' => self::RULE_ID,
            'enabled' => true,
            'timing' => 'before',
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                $audio(['field' => 'format', 'operator' => 'equals', 'value' => 'TrueHD']),
                $audio(['field' => 'channels', 'operator' => 'greater_or_equal', 'value' => 8]),
            ]],
            'edits' => ['disposition' => 'remove', 'language' => ['operation' => 'leave'], 'base_title' => ['operation' => 'leave'], 'title_transforms' => [], 'flags' => []],
        ]], $parsed);
    }

    public function testAStoredRuleReopensAsTheRowsThatWroteIt(): void
    {
        $stored = $this->parse(TrackCustomRuleFormMapper::toRecipe(TrackCustomRuleFormMapper::state([self::MOCKUP_RULE_FORM])));
        $rule = TrackCustomRuleFormMapper::state($stored)[0];

        self::assertNull($rule['kept']);
        self::assertTrue($rule['enabled']);
        self::assertSame([
            ['join' => 'and', 'source' => 'audio', 'field' => 'format', 'operator' => 'equals', 'value' => 'TrueHD'],
            ['join' => 'and', 'source' => 'audio', 'field' => 'channels', 'operator' => 'greater_or_equal', 'value' => '8'],
        ], $rule['conditions']);
        self::assertSame(['remove'], array_column($rule['actions'], 'type'));
        self::assertSame($stored, $this->parse(TrackCustomRuleFormMapper::toRecipe([$rule])));
    }

    public function testOrStartsAGroupAndTheGroupsReopen(): void
    {
        $form = [
            'id' => self::RULE_ID,
            'enabled' => '1',
            'conditions' => [
                ['source' => 'text', 'field' => 'title', 'operator' => 'contains', 'value' => 'SDH'],
                ['join' => 'and', 'source' => 'text', 'field' => 'forced', 'operator' => 'is_false'],
                ['join' => 'or', 'source' => 'any', 'field' => 'language', 'operator' => 'is_blank', 'value' => 'ignored'],
                ['join' => 'or', 'source' => 'file', 'field' => 'file_original_language', 'operator' => 'equals', 'value' => 'ja'],
            ],
            'actions' => [['type' => 'remove']],
        ];
        $stored = $this->parse(TrackCustomRuleFormMapper::toRecipe(TrackCustomRuleFormMapper::state([$form])));
        $match = $stored[0]['match'];

        self::assertSame('any', self::dig($match, 'combinator'));
        self::assertCount(3, (array) self::dig($match, 'children'));
        self::assertSame(['kind' => 'condition', 'field' => 'language', 'operator' => 'is_blank'], self::dig($match, 'children', 1, 'children', 0));
        self::assertSame(['kind' => 'condition', 'field' => 'file_original_language', 'operator' => 'equals', 'value' => 'ja'], self::dig($match, 'children', 2, 'children', 0));

        $rows = TrackCustomRuleFormMapper::state($stored)[0]['conditions'];
        self::assertSame(['and', 'and', 'or', 'or'], array_column($rows, 'join'));
        self::assertSame(['text', 'text', 'any', 'file'], array_column($rows, 'source'));
        self::assertSame($stored, $this->parse(TrackCustomRuleFormMapper::toRecipe(TrackCustomRuleFormMapper::state($stored))));
    }

    public function testEveryActionSurvivesTheRows(): void
    {
        $stored = $this->parse([
            $this->storedRule('11111111-1111-4111-8111-111111111111', [
                'disposition' => 'keep',
                'language' => ['operation' => 'set', 'value' => 'es-419'],
                'base_title' => ['operation' => 'template', 'value' => '{language_name} {channels}'],
                'title_transforms' => [
                    ['operation' => 'append_if_missing', 'value' => ' SDH'],
                    ['operation' => 'regex_replace', 'pattern' => '\s*\(.*\)$', 'replacement' => '', 'flags' => 'i'],
                    ['operation' => 'prepend_if_missing', 'value' => 'Signs '],
                ],
                'flags' => ['default' => 'on', 'forced' => 'off', 'hearing_impaired' => 'on'],
            ]),
            $this->storedRule('22222222-2222-4222-8222-222222222222', ['disposition' => 'remove', 'base_title' => ['operation' => 'language_name']]),
            $this->storedRule('33333333-3333-4333-8333-333333333333', ['base_title' => ['operation' => 'set', 'value' => '']]),
        ]);

        $state = TrackCustomRuleFormMapper::state($stored);

        self::assertSame(['keep', 'language', 'title_template', 'append', 'replace', 'prepend', 'flag', 'flag', 'flag'], array_column($state[0]['actions'], 'type'));
        self::assertSame(['title_language_name', 'remove'], array_reverse(array_column($state[1]['actions'], 'type')));
        self::assertSame($stored, $this->parse(TrackCustomRuleFormMapper::toRecipe($state)));
    }

    public function testARuleTheRowsCannotShowIsKeptWholeWithTheFormsCheckbox(): void
    {
        $stored = $this->parse([[
            'id' => self::RULE_ID,
            'enabled' => true,
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => true, 'children' => [
                ['kind' => 'condition', 'field' => 'stream_order', 'operator' => 'one_of', 'value' => [1, 2]],
            ]],
            'edits' => ['disposition' => 'remove'],
        ]]);
        $rule = TrackCustomRuleFormMapper::state($stored)[0];
        self::assertSame($stored[0], $rule['kept']);

        $posted = TrackCustomRuleFormMapper::state([['id' => self::RULE_ID, 'kept' => json_encode($stored[0])]]);
        $saved = $this->parse(TrackCustomRuleFormMapper::toRecipe($posted));

        self::assertFalse($saved[0]['enabled']);
        self::assertSame($stored[0]['match'], $saved[0]['match']);
    }

    public function testAPostedRowReadsAsOneTheFormOffers(): void
    {
        $rule = TrackCustomRuleFormMapper::state([[
            'id' => self::RULE_ID,
            'conditions' => [
                ['join' => 'or', 'source' => 'video', 'field' => 'channels', 'operator' => 'contains', 'value' => 'x'],
                ['source' => 'nowhere', 'field' => 'commentary', 'operator' => 'is_true'],
                ['source' => 'text', 'field' => 'title', 'operator' => 'is_blank', 'value' => 'dropped'],
            ],
            'actions' => [['type' => 'explode', 'flag' => 'loud', 'state' => 'maybe']],
        ]])[0];

        self::assertFalse($rule['enabled']);
        self::assertSame(['join' => 'and', 'source' => 'video', 'field' => 'language', 'operator' => 'equals', 'value' => 'x'], $rule['conditions'][0]);
        self::assertSame(['audio', 'commentary', 'is_true', ''], [$rule['conditions'][1]['source'], $rule['conditions'][1]['field'], $rule['conditions'][1]['operator'], $rule['conditions'][1]['value']]);
        self::assertSame('', $rule['conditions'][2]['value']);
        self::assertSame(['remove', 'default', 'on'], [$rule['actions'][0]['type'], $rule['actions'][0]['flag'], $rule['actions'][0]['state']]);
    }

    public function testAChannelsValueThatIsNotANumberReachesTheParser(): void
    {
        $form = self::MOCKUP_RULE_FORM;
        $form['conditions'][1]['value'] = 'eight';

        $result = $this->parser()->parse(['version' => 2, 'custom_rules' => TrackCustomRuleFormMapper::toRecipe(TrackCustomRuleFormMapper::state([$form]))]);

        self::assertTrue($result->isFailure());
        self::assertSame('custom_rules[0].match.children[1].children[1].value must be a whole number for the field channels.', $result->getCause()?->getMessage());
    }

    public function testTheFirstActionToSetAPropertyWins(): void
    {
        $rule = TrackCustomRuleFormMapper::state([[
            'id' => self::RULE_ID,
            'actions' => [['type' => 'keep'], ['type' => 'remove'], ['type' => 'flag', 'flag' => 'forced', 'state' => 'on'], ['type' => 'flag', 'flag' => 'forced', 'state' => 'off']],
        ]]);

        $edits = self::dig(TrackCustomRuleFormMapper::toRecipe($rule), 0, 'edits');

        self::assertSame('keep', self::dig($edits, 'disposition'));
        self::assertSame(['forced' => 'on'], self::dig($edits, 'flags'));
    }

    public function testAddingAndRemovingRulesConditionsAndActions(): void
    {
        $rules = TrackCustomRuleFormMapper::applyEdit([], 'add', 'custom_rules', -1);
        self::assertCount(1, $rules);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $rules[0]['id']);
        self::assertSame(['audio', 'language', 'equals'], [$rules[0]['conditions'][0]['source'], $rules[0]['conditions'][0]['field'], $rules[0]['conditions'][0]['operator']]);
        self::assertSame('remove', $rules[0]['actions'][0]['type']);
        self::assertSame([], self::dig($this->parse(TrackCustomRuleFormMapper::toRecipe($rules)), 0, 'edits', 'flags'), 'A new rule saves.');

        $rules = TrackCustomRuleFormMapper::state([['id' => self::RULE_ID, 'conditions' => [['source' => 'text']], 'actions' => [['type' => 'remove']]]]);
        $rules = TrackCustomRuleFormMapper::applyEdit($rules, 'add', 'custom_rules.0.conditions', 0);
        self::assertSame(['text', 'text'], array_column($rules[0]['conditions'], 'source'), 'A new condition takes the source of the row above it.');
        $rules = TrackCustomRuleFormMapper::state([['id' => self::RULE_ID, 'conditions' => [['source' => 'text'], ['join' => 'or', 'source' => 'text']], 'actions' => [['type' => 'remove']]]]);
        $rules = TrackCustomRuleFormMapper::applyEdit($rules, 'remove', 'custom_rules.0.conditions', 0);
        self::assertSame('and', $rules[0]['conditions'][0]['join'], 'The first condition has no join.');
        $rules = TrackCustomRuleFormMapper::applyEdit($rules, 'remove', 'custom_rules.0.conditions', 0);
        self::assertSame([], $rules[0]['conditions']);
        $rules = TrackCustomRuleFormMapper::applyEdit($rules, 'add', 'custom_rules.0.conditions', -1);
        self::assertCount(1, $rules[0]['conditions']);

        foreach (['language', 'title', 'append', 'append'] as $expected) {
            $rules = TrackCustomRuleFormMapper::applyEdit($rules, 'add', 'custom_rules.0.actions', count($rules[0]['actions']) - 1);
            $types = array_column($rules[0]['actions'], 'type');
            self::assertSame($expected, end($types));
        }
        $rules = TrackCustomRuleFormMapper::applyEdit($rules, 'remove', 'custom_rules.0.actions', 0);
        self::assertSame(['language', 'title', 'append', 'append'], array_column($rules[0]['actions'], 'type'));

        $rules = TrackCustomRuleFormMapper::applyEdit($rules, 'add', 'custom_rules', -1);
        $rules = TrackCustomRuleFormMapper::applyEdit($rules, 'remove', 'custom_rules', 0);
        self::assertCount(1, $rules);
        self::assertSame(['remove'], array_column($rules[0]['actions'], 'type'));
    }

    /** The rule above wins, so a move changes what the recipe stores first. */
    public function testAMoveTakesARuleToItsNewPlace(): void
    {
        $ids = ['11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222', '33333333-3333-4333-8333-333333333333'];
        $rules = TrackCustomRuleFormMapper::state(array_map(
            static fn(string $id): array => ['id' => $id, 'conditions' => [['source' => 'audio']], 'actions' => [['type' => 'remove']]],
            $ids,
        ));

        $moved = TrackCustomRuleFormMapper::applyEdit($rules, 'move', 'custom_rules', 2, 0);
        self::assertSame([$ids[2], $ids[0], $ids[1]], array_column($moved, 'id'));
        self::assertSame([$ids[2], $ids[0], $ids[1]], array_column(TrackCustomRuleFormMapper::toRecipe($moved), 'id'));
        self::assertSame([$ids[1], $ids[0], $ids[2]], array_column(TrackCustomRuleFormMapper::applyEdit($rules, 'move', 'custom_rules', 0, 1), 'id'));

        self::assertSame($rules, TrackCustomRuleFormMapper::applyEdit($rules, 'move', 'custom_rules', 0, 3), 'A place past the end changes nothing.');
        self::assertSame($rules, TrackCustomRuleFormMapper::applyEdit($rules, 'move', 'custom_rules', 0, -1));
        self::assertSame($rules, TrackCustomRuleFormMapper::applyEdit($rules, 'move', 'custom_rules', 1, 1));
    }

    public function testAnEditThatNamesNothingTheSectionHasChangesNothing(): void
    {
        $rules = TrackCustomRuleFormMapper::state([self::MOCKUP_RULE_FORM]);
        $kept = TrackCustomRuleFormMapper::state([['id' => self::RULE_ID, 'kept' => '{}']]);

        self::assertSame($rules, TrackCustomRuleFormMapper::applyEdit($rules, 'add', 'custom_rules.4.conditions', 0));
        self::assertSame($rules, TrackCustomRuleFormMapper::applyEdit($rules, 'add', 'custom_rules.0.conditions', 9));
        self::assertSame($rules, TrackCustomRuleFormMapper::applyEdit($rules, 'add', 'custom_rules.0.flags', 0));
        self::assertSame($rules, TrackCustomRuleFormMapper::applyEdit($rules, 'remove', 'custom_rules', 3));
        self::assertSame($kept, TrackCustomRuleFormMapper::applyEdit($kept, 'add', 'custom_rules.0.actions', -1));
    }

    public function testTheActionAndFlagListsLeaveOutWhatAnotherRowSets(): void
    {
        $actions = TrackCustomRuleFormMapper::state([[
            'id' => self::RULE_ID,
            'actions' => [['type' => 'remove'], ['type' => 'title'], ['type' => 'flag', 'flag' => 'default'], ['type' => 'append']],
        ]])[0]['actions'];

        self::assertSame(['remove', 'keep', 'language', 'append', 'prepend', 'replace', 'flag'], TrackCustomRuleFormMapper::actionTypesFor($actions, 0));
        self::assertSame(['language', 'title', 'title_language_name', 'title_template', 'append', 'prepend', 'replace', 'flag'], TrackCustomRuleFormMapper::actionTypesFor($actions, 1));
        self::assertSame(['default', 'forced', 'enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'], TrackCustomRuleFormMapper::flagsFor($actions, 2));
        self::assertSame(['forced', 'enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'], TrackCustomRuleFormMapper::flagsFor($actions, 3));
    }

    /** An After rule leaves out the actions it cannot take, except the one a row holds. */
    public function testAnAfterRuleOffersOnlyTheActionsItMayTake(): void
    {
        $actions = TrackCustomRuleFormMapper::state([[
            'id' => self::RULE_ID,
            'actions' => [['type' => 'remove'], ['type' => 'flag', 'flag' => 'forced'], ['type' => 'append']],
        ]])[0]['actions'];

        self::assertSame(['remove', 'title', 'title_language_name', 'title_template', 'append', 'prepend', 'replace', 'flag'], TrackCustomRuleFormMapper::actionTypesFor($actions, 0, 'after'));
        self::assertSame(['title', 'title_language_name', 'title_template', 'append', 'prepend', 'replace', 'flag'], TrackCustomRuleFormMapper::actionTypesFor($actions, 2, 'after'));
        self::assertSame(['forced', 'enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'], TrackCustomRuleFormMapper::flagsFor($actions, 1, 'after'));
        self::assertSame(['enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'], TrackCustomRuleFormMapper::flagsFor($actions, 2, 'after'));

        self::assertTrue(TrackCustomRuleFormMapper::isRefusedAfter($actions[0]));
        self::assertTrue(TrackCustomRuleFormMapper::isRefusedAfter($actions[1]));
        self::assertFalse(TrackCustomRuleFormMapper::isRefusedAfter($actions[2]));
    }

    /** A posted After rule saves its timing, and its first added action is a title. */
    public function testATimingSurvivesTheRows(): void
    {
        $rules = TrackCustomRuleFormMapper::state([[
            'id' => self::RULE_ID,
            'enabled' => '1',
            'timing' => 'after',
            'conditions' => [['source' => 'text', 'field' => 'forced', 'operator' => 'is_true']],
            'actions' => [],
        ]]);
        $rules = TrackCustomRuleFormMapper::applyEdit($rules, 'add', 'custom_rules.0.actions', -1);
        self::assertSame('title', $rules[0]['actions'][0]['type']);

        $rules[0]['actions'][0]['value'] = 'Signs';
        $stored = $this->parse(TrackCustomRuleFormMapper::toRecipe($rules));
        self::assertSame('after', $stored[0]['timing']);
        self::assertSame('after', TrackCustomRuleFormMapper::state($stored)[0]['timing']);
        self::assertSame('before', TrackCustomRuleFormMapper::state([['id' => self::RULE_ID, 'timing' => 'soon']])[0]['timing']);
        self::assertSame('before', TrackCustomRuleFormMapper::applyEdit([], 'add', 'custom_rules', -1)[0]['timing']);
    }

    /** The mockup's rule removes the TrueHD track that Tracks to Keep would keep. */
    public function testTheMockupRuleWinsOverTracksToKeep(): void
    {
        $state = TrackPresetFormMapper::state([
            'audio' => ['keep' => ['mode' => 'only', 'languages' => ['en']]],
            'custom_rules' => [self::MOCKUP_RULE_FORM],
        ]);
        $parsed = $this->parser()->parse(TrackPresetFormMapper::toRecipe($state));
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());

        $preview = $this->compiler()->compile(TrackFileSnapshotFactory::create(7, 'D:/media/Movie.mkv', 'mkv', 'en', [
            $this->track(0, StreamKind::Video, 'en', 'HEVC', null, null),
            $this->track(1, StreamKind::Audio, 'en', 'MLP FBA', 8, 'Dolby TrueHD'),
            $this->track(2, StreamKind::Audio, 'en', 'AC-3', 6, 'Dolby Digital'),
            $this->track(3, StreamKind::Audio, 'ja', 'MLP FBA', 8, 'Dolby TrueHD'),
        ], []), [$parsed->getValue()]);

        self::assertSame([0, 2], $this->keptOrders($preview));
        self::assertSame('custom:' . self::RULE_ID, $preview->provenance['1.disposition']);
        self::assertSame('custom:' . self::RULE_ID, $preview->provenance['3.disposition']);
        self::assertSame([self::RULE_ID => 2], $preview->matchCounts);
    }

    /**
     * @param array<string, mixed> $edits
     * @return array<string, mixed>
     */
    private function storedRule(string $id, array $edits): array
    {
        return ['id' => $id, 'enabled' => true, 'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => []], 'edits' => $edits];
    }

    /**
     * The canonical `custom_rules` list the parser makes of a list, which must parse.
     *
     * @param list<mixed> $customRules
     * @return list<array<string, mixed>>
     */
    private function parse(array $customRules): array
    {
        $result = $this->parser()->parse(['version' => 2, 'custom_rules' => $customRules]);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $rules = $result->getValue()->toArray()['custom_rules'] ?? [];
        self::assertIsArray($rules);
        $out = [];
        foreach ($rules as $rule) {
            $object = TrackRecipeCodec::objectOrNull($rule);
            self::assertNotNull($object);
            $out[] = $object;
        }

        return $out;
    }

    /** The value at a path of keys, asserting that every step is an array holding the key. */
    private static function dig(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    private function parser(): TrackRecipeV2Parser
    {
        return new TrackRecipeV2Parser(new TrackLanguageNormalizer(new LanguageUtils()), new TrackCustomRuleParser());
    }

    private function compiler(): TrackRecipeV2Compiler
    {
        $normalizer = new TrackLanguageNormalizer(new LanguageUtils());

        return new TrackRecipeV2Compiler(
            $normalizer,
            new TrackRoleDetector(),
            new TrackConditionEvaluator($normalizer),
            new TrackKeepSelector(),
            new TrackSortRuleSorter(),
            new TrackSafetyValidator(),
            new TrackTitleTransformer(),
        );
    }

    private function track(int $order, StreamKind $kind, string $language, string $format, ?int $channels, ?string $commercial): TrackSnapshot
    {
        $flags = ['default' => TrackFlagState::fromNullable($order <= 1), 'enabled' => TrackFlagState::KnownTrue];

        return TrackSnapshotFactory::create('uid-' . $order, $kind, $order, max($order - 1, 0), $language, $language, '', $format, $channels, '', '', $flags, formatCommercial: $commercial);
    }

    /** @return list<int> */
    private function keptOrders(TrackCompilationPreview $preview): array
    {
        $orders = [];
        foreach ($preview->keptTracks() as $track) {
            $orders[] = $track->source->streamOrder;
        }

        return $orders;
    }
}
