<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Core\Utils\LanguageUtils;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Web\Services\TrackEditor\TrackPresetFormMapper;
use PHPUnit\Framework\TestCase;

final class TrackPresetFormMapperTest extends TestCase
{
    /** A recipe with one rule of every kind, with a real rule id. */
    private const string ARCHITECTURE_EXAMPLE = <<<'JSON'
        {
          "version": 2,
          "audio": {
            "keep": {"mode": "only", "languages": ["tl", "en", "ja"], "remove_commentary": true, "remove_no_language": false, "one_per_language": false, "if_none_match": "keep_all"},
            "order": {"mode": "sort", "rules": [{"by": "language", "values": ["tl", "en", "original", "ja"]}, {"by": "channels", "direction": "descending"}]},
            "default": {"mode": "position", "position": 1},
            "missing_language": {"mode": "leave"},
            "names": {"mode": "template", "template": "{language_name} {channels}"}
          },
          "text": {
            "keep": {"mode": "only", "languages": ["tl", "en"], "keep_forced": true, "remove_sdh": true, "remove_no_language": false, "one_per_language": false, "if_none_match": "remove"},
            "order": {"mode": "sort", "rules": [{"by": "forced", "direction": "first"}, {"by": "language", "values": ["tl", "en"]}]},
            "default": {"mode": "position", "position": 1},
            "forced": {"mode": "leave"},
            "missing_language": {"mode": "leave"},
            "names": {"mode": "leave"}
          },
          "video": {"default": {"mode": "leave"}, "missing_language": {"mode": "leave"}, "names": {"mode": "leave"}},
          "custom_rules": [
            {
              "id": "6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b",
              "enabled": true,
              "match": {"kind": "group", "combinator": "all", "negated": false, "children": []},
              "edits": {"disposition": "remove", "language": {"operation": "leave"}, "base_title": {"operation": "leave"}, "title_transforms": [], "flags": {}}
            }
          ]
        }
        JSON;

    public function testARecipeSurvivesTheFormUnchanged(): void
    {
        $parsed = $this->parser()->parseJson(self::ARCHITECTURE_EXAMPLE);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $stored = $parsed->getValue()->toArray();

        $reparsed = $this->parser()->parse(TrackPresetFormMapper::toRecipe(TrackPresetFormMapper::state($stored)));

        self::assertTrue($reparsed->isSuccess(), $reparsed->getMessage());
        self::assertSame($stored, $reparsed->getValue()->toArray());
    }

    public function testAnEmptyRecipeIsEverySettingOnLeaveAsIs(): void
    {
        $state = TrackPresetFormMapper::state(['version' => 2]);

        foreach (TrackPresetFormMapper::KINDS as $kind) {
            foreach (TrackPresetFormMapper::settingsOf(StreamKind::from($kind)) as $setting) {
                self::assertSame('leave', $state[$kind][$setting]['mode'], "$kind.$setting");
            }
        }
        self::assertSame('keep_all', $state['text']['keep']['if_none_match']);
        self::assertSame('leave', $state['text']['default']['mode']);
        self::assertSame(['audio' => 0, 'text' => 0, 'video' => 0, 'custom' => 0], TrackPresetFormMapper::changedCounts($state));
        self::assertTrue($this->parser()->parse(TrackPresetFormMapper::toRecipe($state))->isSuccess());
    }

    /** A typed track number reaches the recipe as a number, and text the parser refuses. */
    public function testTrackNumberReadsAsANumberAndStartsAtOne(): void
    {
        self::assertSame('1', TrackPresetFormMapper::state(['audio' => ['default' => ['mode' => 'position']]])['audio']['default']['position']);

        $state = TrackPresetFormMapper::state(['text' => ['default' => ['mode' => 'position', 'position' => ' 3 ']]]);
        $recipe = TrackPresetFormMapper::toRecipe($state);
        self::assertIsArray($recipe['text']);
        self::assertSame(['mode' => 'position', 'position' => 3], $recipe['text']['default']);
        self::assertTrue($this->parser()->parse($recipe)->isSuccess());

        $typed = TrackPresetFormMapper::toRecipe(TrackPresetFormMapper::state(['text' => ['default' => ['mode' => 'position', 'position' => 'two']]]));
        $parsed = $this->parser()->parse($typed);
        self::assertTrue($parsed->isFailure());
        self::assertSame('text.default.position must be a whole number from 1 to 99.', $parsed->getCause()?->getMessage());
    }

    public function testAPostedFormReadsCheckboxesAndListsAndRefusesModesTheTypeDoesNotOffer(): void
    {
        $state = TrackPresetFormMapper::state([
            'audio' => [
                'keep' => ['mode' => 'none', 'languages' => ['tl', ' en ', 'tl', ''], 'remove_commentary' => '1'],
                'default' => ['mode' => 'forced'],
            ],
            'video' => ['names' => ['mode' => 'language_name']],
            'text' => ['keep' => ['mode' => 'none', 'if_none_match' => 'bogus'], 'default' => ['mode' => 'forced']],
        ]);

        self::assertSame('leave', $state['audio']['keep']['mode']);
        self::assertSame(['tl', 'en'], $state['audio']['keep']['languages']);
        self::assertTrue($state['audio']['keep']['remove_commentary']);
        self::assertFalse($state['audio']['keep']['one_per_language']);
        self::assertSame('leave', $state['audio']['default']['mode']);
        self::assertSame('leave', $state['video']['names']['mode']);
        self::assertSame('none', $state['text']['keep']['mode']);
        self::assertSame('keep_all', $state['text']['keep']['if_none_match']);
    }

    public function testTheRecipeKeepsOnlyWhatTheChosenModesRead(): void
    {
        $recipe = TrackPresetFormMapper::toRecipe(TrackPresetFormMapper::state([
            'audio' => [
                'keep' => ['mode' => 'leave', 'languages' => ['en'], 'remove_commentary' => '1'],
                'order' => ['mode' => 'leave', 'rules' => [['by' => 'channels', 'direction' => 'ascending']]],
                'default' => ['mode' => 'position', 'position' => 1, 'language' => 'ja'],
                'missing_language' => ['mode' => 'language', 'language' => 'ja'],
                'names' => ['mode' => 'clear', 'template' => '{codec}'],
            ],
            'text' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'format', 'values' => ['PGS'], 'direction' => 'first']]]],
        ]));

        self::assertIsArray($recipe['audio']);
        self::assertSame(['mode' => 'leave'], $recipe['audio']['keep']);
        self::assertSame(['mode' => 'leave'], $recipe['audio']['order']);
        self::assertSame(['mode' => 'position', 'position' => 1], $recipe['audio']['default']);
        self::assertSame(['mode' => 'language', 'language' => 'ja'], $recipe['audio']['missing_language']);
        self::assertSame(['mode' => 'clear'], $recipe['audio']['names']);
        self::assertArrayNotHasKey('forced', $recipe['audio']);
        self::assertIsArray($recipe['text']);
        self::assertSame(['mode' => 'sort', 'rules' => [['by' => 'format', 'values' => ['PGS']]]], $recipe['text']['order']);
        self::assertIsArray($recipe['video']);
        self::assertSame(['default', 'missing_language', 'names'], array_keys($recipe['video']));
    }

    public function testASortRuleTheTypeDoesNotOfferIsDroppedAndABadDirectionReadsAsTheFirst(): void
    {
        $state = TrackPresetFormMapper::state(['audio' => ['order' => ['mode' => 'sort', 'rules' => [
            ['by' => 'sdh', 'direction' => 'first'],
            ['by' => 'bitrate', 'direction' => 'first'],
            'not a rule',
        ]]]]);

        self::assertSame([['by' => 'bitrate', 'values' => [], 'direction' => 'descending']], $state['audio']['order']['rules']);
    }

    public function testCustomRulesTravelAsRowsAndCountForTheBadge(): void
    {
        $rule = ['id' => '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b', 'enabled' => true, 'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => []], 'edits' => ['disposition' => 'remove']];

        $state = TrackPresetFormMapper::state(['custom_rules' => [$rule]]);
        self::assertSame([], $state['custom_rules'][0]['conditions']);
        self::assertSame('remove', $state['custom_rules'][0]['actions'][0]['type']);
        self::assertSame(1, TrackPresetFormMapper::changedCounts($state)['custom']);
        self::assertSame([], TrackPresetFormMapper::state(['custom_rules' => ''])['custom_rules']);

        $broken = TrackPresetFormMapper::state(['custom_rules' => [['id' => $rule['id'], 'enabled' => '1', 'kept' => '[{"id":']]]);
        self::assertTrue($this->parser()->parse(TrackPresetFormMapper::toRecipe($broken))->isFailure());
    }

    public function testTheBadgesCountTheSettingsThatAreNotOnLeaveAsIs(): void
    {
        $state = TrackPresetFormMapper::state([
            'audio' => ['keep' => ['mode' => 'only'], 'order' => ['mode' => 'sort'], 'forced' => ['mode' => 'clear']],
            'text' => ['forced' => ['mode' => 'from_title']],
            'video' => ['default' => ['mode' => 'position', 'position' => 1], 'names' => ['mode' => 'clear']],
        ]);

        self::assertSame(['audio' => 2, 'text' => 1, 'video' => 2, 'custom' => 0], TrackPresetFormMapper::changedCounts($state));
    }

    public function testAListPostedCommaJoinedReadsAsItsValues(): void
    {
        $posted = TrackPresetFormMapper::state(['audio' => [
            'keep' => ['mode' => 'only', 'languages' => ' en, ja,,en '],
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'format', 'values' => 'MLP FBA,E-AC-3']]],
        ]]);
        self::assertSame(['en', 'ja'], $posted['audio']['keep']['languages']);
        self::assertSame(['MLP FBA', 'E-AC-3'], $posted['audio']['order']['rules'][0]['values']);

        $stored = TrackPresetFormMapper::state(['audio' => ['keep' => ['mode' => 'only', 'languages' => ['en', 'ja,ko', 7, ['x']]]]]);
        self::assertSame(['en', 'ja', 'ko', '7'], $stored['audio']['keep']['languages']);

        self::assertSame([], TrackPresetFormMapper::state(['audio' => ['keep' => ['mode' => 'only', 'languages' => '']]])['audio']['keep']['languages']);
    }

    public function testAListStopsAtTheParsersCap(): void
    {
        $codes = array_map(static fn(int $n): string => "x$n", range(1, TrackPresetFormMapper::MAX_VALUES + 5));
        $state = TrackPresetFormMapper::state(['audio' => ['keep' => ['mode' => 'only', 'languages' => implode(',', $codes)]]]);

        self::assertSame(array_slice($codes, 0, TrackPresetFormMapper::MAX_VALUES), $state['audio']['keep']['languages']);
    }

    public function testAPresetSavedAsListsReadsBackToTheSameRecipeFromTheForm(): void
    {
        $recipe = ['version' => 2, 'audio' => [
            'keep' => ['mode' => 'only', 'languages' => ['en', 'ja'], 'if_none_match' => 'keep_all'],
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['en', 'original', 'ja']], ['by' => 'format', 'values' => ['MLP FBA', 'AAC']]]],
        ]];
        $state = TrackPresetFormMapper::state($recipe);
        $posted = TrackPresetFormMapper::state(['audio' => [
            'keep' => ['mode' => 'only', 'languages' => 'en,ja', 'if_none_match' => 'keep_all'],
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => 'en,original,ja'], ['by' => 'format', 'values' => 'MLP FBA,AAC']]],
        ]]);

        self::assertSame(TrackPresetFormMapper::toRecipe($state), TrackPresetFormMapper::toRecipe($posted));
    }

    public function testAddingASortRuleTakesTheFirstCriterionNoRuleUses(): void
    {
        $state = TrackPresetFormMapper::state(['text' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'forced', 'direction' => 'first']]]]]);

        $state = TrackPresetFormMapper::applyEdit($state, 'add', 'text.order.rules', -1);
        self::assertSame(['by' => 'language', 'values' => [], 'direction' => ''], $state['text']['order']['rules'][1]);
        $state = TrackPresetFormMapper::applyEdit($state, 'add', 'text.order.rules', -1);
        $state = TrackPresetFormMapper::applyEdit($state, 'add', 'text.order.rules', -1);
        self::assertSame(['by' => 'sdh', 'values' => [], 'direction' => 'first'], $state['text']['order']['rules'][3]);

        $state = TrackPresetFormMapper::applyEdit($state, 'add', 'text.order.rules', -1);
        self::assertSame(['by' => 'commentary', 'values' => [], 'direction' => 'first'], $state['text']['order']['rules'][4]);
        $full = TrackPresetFormMapper::applyEdit($state, 'add', 'text.order.rules', -1);
        self::assertCount(5, $full['text']['order']['rules']);

        $state = TrackPresetFormMapper::applyEdit($state, 'remove', 'text.order.rules', 0);
        self::assertSame(['language', 'format', 'sdh', 'commentary'], array_column($state['text']['order']['rules'], 'by'));
    }

    public function testMovingASortRuleChangesItsRank(): void
    {
        $state = TrackPresetFormMapper::state(['audio' => ['order' => ['mode' => 'sort', 'rules' => [
            ['by' => 'language', 'values' => ['tl', 'en', 'original']],
            ['by' => 'channels', 'direction' => 'descending'],
            ['by' => 'format', 'values' => ['MLP FBA', 'E-AC-3']],
        ]]]]);

        $moved = TrackPresetFormMapper::applyEdit($state, 'move', 'audio.order.rules', 2, 0);
        self::assertSame(['format', 'language', 'channels'], array_column($moved['audio']['order']['rules'], 'by'));
        self::assertSame(['MLP FBA', 'E-AC-3'], $moved['audio']['order']['rules'][0]['values']);

        self::assertSame($state, TrackPresetFormMapper::applyEdit($state, 'move', 'audio.order.rules', 1, 3));
        self::assertSame($state, TrackPresetFormMapper::applyEdit($state, 'move', 'audio.order.rules', 1, -1));
        self::assertSame($state, TrackPresetFormMapper::applyEdit($state, 'move', 'audio.order.rules.0.values', 5, 0));
    }

    public function testCopyRanksTheKeptLanguagesInTheLanguageRule(): void
    {
        $state = TrackPresetFormMapper::state(['text' => [
            'keep' => ['mode' => 'only', 'languages' => ['tl', 'original', 'en']],
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'forced', 'direction' => 'first'], ['by' => 'language', 'values' => ['ja']]]],
        ]]);

        $copied = TrackPresetFormMapper::applyEdit($state, 'copy', 'text.order.rules', -1);
        self::assertSame(['forced', 'language'], array_column($copied['text']['order']['rules'], 'by'));
        self::assertSame(['tl', 'original', 'en'], $copied['text']['order']['rules'][1]['values']);

        $withoutRule = TrackPresetFormMapper::state(['audio' => [
            'keep' => ['mode' => 'only', 'languages' => ['ja', 'en']],
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'channels', 'direction' => 'descending']]],
        ]]);
        $appended = TrackPresetFormMapper::applyEdit($withoutRule, 'copy', 'audio.order.rules', -1);
        self::assertSame(['by' => 'language', 'values' => ['ja', 'en'], 'direction' => ''], $appended['audio']['order']['rules'][1]);
        self::assertTrue($this->parser()->parse(TrackPresetFormMapper::toRecipe($appended))->isSuccess());

        $nothingKept = TrackPresetFormMapper::state(['audio' => ['order' => ['mode' => 'sort']]]);
        self::assertSame($nothingKept, TrackPresetFormMapper::applyEdit($nothingKept, 'copy', 'audio.order.rules', -1));
    }

    public function testALanguageOrFormatListTakesNoEdit(): void
    {
        $state = TrackPresetFormMapper::state(['audio' => [
            'keep' => ['mode' => 'only', 'languages' => ['en', 'ja']],
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['tl', 'en']]]],
        ]]);

        self::assertSame($state, TrackPresetFormMapper::applyEdit($state, 'add', 'audio.keep.languages', -1));
        self::assertSame($state, TrackPresetFormMapper::applyEdit($state, 'remove', 'audio.keep.languages', 0));
        self::assertSame($state, TrackPresetFormMapper::applyEdit($state, 'move', 'audio.order.rules.0.values', 1, 0));
    }

    public function testAnEditThatNamesNoListOfTheFormChangesNothing(): void
    {
        $state = TrackPresetFormMapper::state(['video' => ['default' => ['mode' => 'position', 'position' => 1]]]);

        self::assertSame($state, TrackPresetFormMapper::applyEdit($state, 'add', 'video.keep.languages', -1));
        self::assertSame($state, TrackPresetFormMapper::applyEdit($state, 'add', 'video.order.rules', -1));
        self::assertSame($state, TrackPresetFormMapper::applyEdit($state, 'add', 'audio.order.rules.7.values', -1));
        self::assertSame($state, TrackPresetFormMapper::applyEdit($state, 'add', 'custom_rules.0.conditions', -1));
    }

    public function testTrackNamesExceptionsSurviveTheFormAndOnlyTheTemplateModeStoresThem(): void
    {
        $names = [
            'mode' => 'template',
            'template' => 'Dialogue',
            'exceptions' => [['role' => 'forced', 'template' => 'Signs'], ['role' => 'hearing_impaired', 'template' => 'CC']],
        ];
        $state = TrackPresetFormMapper::state(['text' => ['names' => $names]]);

        $text = TrackPresetFormMapper::toRecipe($state)['text'];
        self::assertIsArray($text);
        self::assertSame($names, $text['names']);
        self::assertSame($names, $this->parser()->parse(TrackPresetFormMapper::toRecipe($state))->getValue()->text->names->toArray());

        $state['text']['names']['mode'] = 'language_name';
        $text = TrackPresetFormMapper::toRecipe($state)['text'];
        self::assertIsArray($text);
        self::assertSame(['mode' => 'language_name'], $text['names']);
        self::assertCount(2, $state['text']['names']['exceptions'], 'The state keeps the rows for a switch back.');

        $noRows = TrackPresetFormMapper::state(['text' => ['names' => ['mode' => 'template', 'template' => 'Dialogue']]]);
        $text = TrackPresetFormMapper::toRecipe($noRows)['text'];
        self::assertIsArray($text);
        self::assertSame(['mode' => 'template', 'template' => 'Dialogue'], $text['names']);
    }

    public function testAnExceptionRoleTheTypeDoesNotOfferOrRepeatsIsDropped(): void
    {
        $state = TrackPresetFormMapper::state([
            'text' => ['names' => ['mode' => 'template', 'template' => 'Dialogue', 'exceptions' => [
                ['role' => 'forced', 'template' => 'Signs'],
                ['role' => 'default', 'template' => 'Main'],
                ['role' => 'forced', 'template' => 'Again'],
                'not a row',
            ]]],
            'video' => ['names' => ['mode' => 'template', 'template' => '{codec}', 'exceptions' => [['role' => 'forced', 'template' => 'Signs']]]],
        ]);

        self::assertSame([['role' => 'forced', 'template' => 'Signs']], $state['text']['names']['exceptions']);
        self::assertSame([], $state['video']['names']['exceptions']);
    }

    public function testAddingAnExceptionTakesTheFirstRoleNoExceptionUses(): void
    {
        $state = TrackPresetFormMapper::state(['audio' => ['names' => ['mode' => 'template', 'template' => '{language_name}', 'exceptions' => [
            ['role' => 'forced', 'template' => 'Forced'],
        ]]]]);

        $state = TrackPresetFormMapper::applyEdit($state, 'add', 'audio.names.exceptions', -1);
        self::assertSame(['role' => 'hearing_impaired', 'template' => 'SDH'], $state['audio']['names']['exceptions'][1], 'A new row starts with the word {properties} writes.');
        foreach (range(1, 4) as $ignored) {
            $state = TrackPresetFormMapper::applyEdit($state, 'add', 'audio.names.exceptions', -1);
        }
        self::assertSame(
            ['forced', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'],
            array_column($state['audio']['names']['exceptions'], 'role'),
            'Every role is used once, so a sixth add changes nothing.',
        );

        $moved = TrackPresetFormMapper::applyEdit($state, 'move', 'audio.names.exceptions', 4, 0);
        self::assertSame('original', $moved['audio']['names']['exceptions'][0]['role']);

        $removed = TrackPresetFormMapper::applyEdit($state, 'remove', 'audio.names.exceptions', 0);
        self::assertSame('hearing_impaired', $removed['audio']['names']['exceptions'][0]['role']);
        self::assertSame($state, TrackPresetFormMapper::applyEdit($state, 'remove', 'audio.names.exceptions', 9));
        self::assertSame($state, TrackPresetFormMapper::applyEdit($state, 'add', 'video.names.exceptions', -1));
    }

    public function testACustomRulesEditGoesToTheCustomRulesMapper(): void
    {
        $state = TrackPresetFormMapper::applyEdit(TrackPresetFormMapper::state([]), 'add', 'custom_rules', -1);

        self::assertCount(1, $state['custom_rules']);
        self::assertSame(1, TrackPresetFormMapper::changedCounts($state)['custom']);
    }

    private function parser(): TrackRecipeV2Parser
    {
        return new TrackRecipeV2Parser(new TrackLanguageNormalizer(new LanguageUtils()), new TrackCustomRuleParser());
    }
}
