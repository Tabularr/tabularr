<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Core\Utils\LanguageUtils;
use App\Tasks\TrackEdit\Recipe\V2\DefaultMode;
use App\Tasks\TrackEdit\Recipe\V2\FlagMode;
use App\Tasks\TrackEdit\Recipe\V2\IfNoneMatch;
use App\Tasks\TrackEdit\Recipe\V2\KeepMode;
use App\Tasks\TrackEdit\Recipe\V2\KeepSetting;
use App\Tasks\TrackEdit\Recipe\V2\NamesMode;
use App\Tasks\TrackEdit\Recipe\V2\NamesRole;
use App\Tasks\TrackEdit\Recipe\V2\SortCriterion;
use App\Tasks\TrackEdit\Recipe\V2\SortDirection;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Factory;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrackRecipeV2ParserTest extends TestCase
{
    public function testTemplateAndPositionAcceptTheirUpperBounds(): void
    {
        $template = str_repeat('a', 1024);
        $recipe = $this->recipe(['audio' => ['names' => ['mode' => 'template', 'template' => $template], 'default' => ['mode' => 'position', 'position' => 99]]]);
        self::assertSame($template, $recipe->audio->names->template);
        self::assertSame(99, $recipe->audio->default->position);
        $this->assertRefused(['audio' => ['names' => ['mode' => 'template', 'template' => $template . 'a']]], 'audio.names.template must be text of at most 1024 bytes.');
    }

    public function testFormatListsEnforceTheirShapeCountAndByteBoundaries(): void
    {
        $formats = array_map(static fn(int $index): string => 'format' . $index, range(1, 50));
        $formats[0] = str_repeat('x', 64);
        $order = ['mode' => 'sort', 'rules' => [['by' => 'format', 'values' => $formats]]];
        self::assertSame($formats, $this->recipe(['audio' => ['order' => $order]])->audio->order->rules[0]->values);
        $this->assertRefused(['audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'format', 'values' => [...$formats, 'extra']]]]]], 'audio.order.rules[0].values must be a list of at most 50 formats.');
        $this->assertRefused(['audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'format', 'values' => ['a' => 'AAC']]]]]], 'audio.order.rules[0].values must be a list of at most 50 formats.');
        $this->assertRefused(['audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'format', 'values' => str_repeat('a', 65)]]]]], 'audio.order.rules[0].values must be a list of at most 50 formats.');
        $this->assertRefused(['audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'format', 'values' => [str_repeat('a', 65)]]]]]], 'audio.order.rules[0].values[0] must be a format name of 1 to 64 bytes.');
        $this->assertRefused(['audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'format', 'values' => ['AAC', 'AAC']]]]]], 'audio.order.rules[0].values[1] repeats the format AAC.');
        self::assertSame(['und'], $this->recipe(['text' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => [' UND ']]]]]])->text->order->rules[0]->values);
        $this->assertRefused(['audio' => ['keep' => ['mode' => 'only', 'languages' => ['first' => 'en']]]], 'audio.keep.languages must be a list of at most 100 languages.');
    }

    /**
     * A recipe with one rule of every kind. A real UUID v4 stands in for its rule id.
     */
    private const string ARCHITECTURE_EXAMPLE = <<<'JSON'
        {
          "version": 2,
          "audio": {
            "keep": {
              "mode": "only",
              "languages": ["tl", "en", "ja"],
              "remove_commentary": true,
              "remove_no_language": false,
              "one_per_language": false,
              "if_none_match": "keep_all"
            },
            "order": {
              "mode": "sort",
              "rules": [
                {"by": "language", "values": ["tl", "en", "original", "ja"]},
                {"by": "channels", "direction": "descending"}
              ]
            },
            "default": {"mode": "position", "position": 1},
            "missing_language": {"mode": "leave"},
            "names": {"mode": "template", "template": "{language_name} {channels}"}
          },
          "text": {
            "keep": {
              "mode": "only",
              "languages": ["tl", "en"],
              "keep_forced": true,
              "remove_sdh": true,
              "remove_no_language": false,
              "one_per_language": false,
              "if_none_match": "remove"
            },
            "order": {"mode": "sort", "rules": [{"by": "forced", "direction": "first"}, {"by": "language", "values": ["tl", "en"]}]},
            "default": {"mode": "position", "position": 1},
            "forced": {"mode": "leave"},
            "sdh": {"mode": "from_title"},
            "missing_language": {"mode": "leave"},
            "names": {"mode": "leave"}
          },
          "video": {
            "default": {"mode": "leave"},
            "missing_language": {"mode": "leave"},
            "names": {"mode": "leave"}
          },
          "custom_rules": [
            {
              "id": "6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b",
              "enabled": true,
              "timing": "before",
              "match": {"kind": "group", "combinator": "all", "negated": false, "children": []},
              "edits": {"disposition": "remove", "language": {"operation": "leave"}, "base_title": {"operation": "leave"}, "title_transforms": [], "flags": {}}
            }
          ]
        }
        JSON;

    public function testRoundTripsTheArchitectureExample(): void
    {
        $result = $this->parser()->parseJson(self::ARCHITECTURE_EXAMPLE);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($this->example(), $result->getValue()->toArray());
    }

    public function testReadsTheArchitectureExampleIntoTypedSettings(): void
    {
        $result = $this->parser()->parseJson(self::ARCHITECTURE_EXAMPLE);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $recipe = $result->getValue();

        self::assertSame(KeepMode::Only, $recipe->audio->keep->mode);
        self::assertSame(['tl', 'en', 'ja'], $recipe->audio->keep->languages);
        self::assertTrue($recipe->audio->keep->removeCommentary);
        self::assertSame(SortCriterion::Language, $recipe->audio->order->rules[0]->by);
        self::assertSame(['tl', 'en', TrackRecipeV2::ORIGINAL_LANGUAGE, 'ja'], $recipe->audio->order->rules[0]->values);
        self::assertSame(SortDirection::Descending, $recipe->audio->order->rules[1]->direction);
        self::assertSame(DefaultMode::Position, $recipe->audio->default->mode);
        self::assertSame(NamesMode::Template, $recipe->audio->names->mode);
        self::assertSame(IfNoneMatch::Remove, $recipe->text->keep->ifNoneMatch);
        self::assertTrue($recipe->text->keep->keepForced);
        self::assertSame(DefaultMode::Position, $recipe->text->default->mode);
        self::assertSame(FlagMode::FromTitle, $recipe->text->sdh);
        self::assertSame('remove', $recipe->customRules[0]->edits->disposition);
        self::assertSame(4, $recipe->audio->changedCount());
        self::assertSame(4, $recipe->text->changedCount());
        self::assertSame(0, $recipe->video->changedCount());
    }

    public function testAVersionAloneIsABlankPresetWithEverySettingOnLeave(): void
    {
        $result = $this->parser()->parse(['version' => 2]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertEquals(TrackRecipeV2Factory::empty(), $result->getValue());
        foreach (StreamKind::ordered() as $kind) {
            self::assertSame(0, $result->getValue()->settingsFor($kind)->changedCount());
        }
        self::assertSame([], $result->getValue()->customRules);
    }

    public function testTheStoredShapeOfABlankPresetParsesBackToItself(): void
    {
        $stored = TrackRecipeV2Factory::empty()->toArray();
        $result = $this->parser()->parse($stored);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($stored, $result->getValue()->toArray());
    }

    public function testLanguagesNormalizeToLowercaseIsoCodes(): void
    {
        $recipe = $this->recipe(['audio' => [
            'keep' => ['mode' => 'only', 'languages' => ['EN', 'jpn', 'Tagalog', 'pt-BR', 'original']],
            'default' => ['mode' => 'language', 'language' => 'eng'],
            'missing_language' => ['mode' => 'language', 'language' => 'Japanese'],
        ]]);

        self::assertSame(['en', 'ja', 'tl', 'pt', 'original'], $recipe->audio->keep->languages);
        self::assertSame('en', $recipe->audio->default->language);
        self::assertSame('ja', $recipe->audio->missingLanguage->language);
    }

    /** An Order list ranks the tracks with no language by the item `und`, in any case. */
    public function testAnOrderListTakesUndetermined(): void
    {
        $recipe = $this->recipe(['text' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['en', 'UND']]]]]]);

        self::assertSame(['en', TrackRecipeV2::NO_LANGUAGE], $recipe->text->order->rules[0]->values);
    }

    public function testLeaveAsIsDropsTheFieldsItDoesNotRead(): void
    {
        $recipe = $this->recipe(['audio' => [
            'keep' => ['mode' => 'leave', 'languages' => ['en'], 'remove_commentary' => true],
            'order' => ['mode' => 'leave', 'rules' => [['by' => 'channels', 'direction' => 'descending']]],
            'default' => ['mode' => 'position', 'position' => 1, 'language' => 'en'],
            'names' => ['mode' => 'clear', 'template' => '{codec}'],
        ]]);

        self::assertSame([
            'keep' => ['mode' => 'leave'],
            'order' => ['mode' => 'leave'],
            'default' => ['mode' => 'position', 'position' => 1],
            'missing_language' => ['mode' => 'leave'],
            'names' => ['mode' => 'clear'],
        ], $recipe->audio->toArray());
    }

    public function testTrackNamesExceptionsRoundTripInTheTemplateMode(): void
    {
        $names = [
            'mode' => 'template',
            'template' => 'Dialogue {properties}',
            'exceptions' => [
                ['role' => 'forced', 'template' => 'Signs'],
                ['role' => 'hearing_impaired', 'template' => '{language_name} CC'],
            ],
        ];
        $recipe = $this->recipe(['text' => ['names' => $names], 'audio' => ['names' => [
            'mode' => 'template',
            'template' => '{language_name}',
            'exceptions' => [['role' => 'commentary', 'template' => 'Commentary']],
        ]]]);

        self::assertSame($names, $recipe->text->names->toArray());
        self::assertSame(NamesRole::Forced, $recipe->text->names->exceptions[0]->role);
        self::assertSame('{language_name} CC', $recipe->text->names->exceptions[1]->template);
        self::assertSame(NamesRole::Commentary, $recipe->audio->names->exceptions[0]->role);
    }

    public function testAnotherModeValidatesTheExceptionsAndDropsThem(): void
    {
        $recipe = $this->recipe(['text' => ['names' => [
            'mode' => 'language_name',
            'exceptions' => [['role' => 'forced', 'template' => 'Signs']],
        ]]]);

        self::assertSame(['mode' => 'language_name'], $recipe->text->names->toArray());
        self::assertSame([], $recipe->text->names->exceptions);
        $this->assertRefused(
            ['text' => ['names' => ['mode' => 'clear', 'exceptions' => [['role' => 'forced', 'template' => '{nonsense}']]]]],
            'text.names.exceptions[0].template uses the unknown title token {nonsense}.',
        );
    }

    public function testFormatValuesKeepTheirSpellingAndCompareWithoutCase(): void
    {
        $recipe = $this->recipe(['audio' => ['order' => ['mode' => 'sort', 'rules' => [
            ['by' => 'format', 'values' => [' MLP FBA ', 'E-AC-3', 'AAC']],
        ]]]]);

        self::assertSame(['MLP FBA', 'E-AC-3', 'AAC'], $recipe->audio->order->rules[0]->values);
        $this->assertRefused(
            ['audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'format', 'values' => ['AAC', 'aac']]]]]],
            'audio.order.rules[0].values[1] repeats the format aac.',
        );
    }

    public function testEmptyListsAreValid(): void
    {
        $recipe = $this->recipe([
            'audio' => ['keep' => ['mode' => 'only', 'languages' => []], 'order' => ['mode' => 'sort', 'rules' => []]],
            'text' => ['keep' => ['mode' => 'none']],
        ]);

        self::assertSame([], $recipe->audio->keep->languages);
        self::assertSame([], $recipe->audio->order->rules);
        self::assertSame(KeepMode::None, $recipe->text->keep->mode);
    }

    /** None removes every subtitle, so the fields the builder hides under it are dropped. */
    public function testNoneDropsEveryOtherKeepField(): void
    {
        $recipe = $this->recipe(['text' => ['keep' => [
            'mode' => 'none', 'languages' => ['en'], 'keep_forced' => true, 'remove_sdh' => true,
            'remove_no_language' => true, 'one_per_language' => true, 'if_none_match' => 'skip_file',
        ]]]);

        self::assertEquals(new KeepSetting(KeepMode::None), $recipe->text->keep);
        self::assertSame(['mode' => 'none'], $recipe->text->keep->toArray(StreamKind::Text));
    }

    public function testAnEmptyListStandsForAnEmptyObject(): void
    {
        $recipe = $this->recipe(['audio' => [], 'text' => ['keep' => []], 'video' => []]);

        self::assertSame(0, $recipe->audio->changedCount());
        self::assertSame(0, $recipe->text->changedCount());
    }

    /**
     * @param array<string, mixed> $recipe
     */
    #[DataProvider('refusals')]
    public function testRefusesAnInvalidRecipeWithItsPath(array $recipe, string $message): void
    {
        $this->assertRefused($recipe, $message);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusals(): iterable
    {
        yield 'unknown top-level key' => [['safety' => []], 'track_recipe.safety is not a known key.'];
        yield 'unknown setting' => [['audio' => ['tracks' => []]], 'audio.tracks is not a known key.'];
        yield 'video has no Tracks to Keep' => [['video' => ['keep' => ['mode' => 'only']]], 'video.keep is not a known key.'];
        yield 'video has no Order' => [['video' => ['order' => ['mode' => 'sort']]], 'video.order is not a known key.'];
        yield 'audio has no Forced Flag' => [['audio' => ['forced' => ['mode' => 'clear']]], 'audio.forced is not a known key.'];
        yield 'audio has no SDH Flag' => [['audio' => ['sdh' => ['mode' => 'clear']]], 'audio.sdh is not a known key.'];
        yield 'an SDH Flag mode that is not offered' => [['text' => ['sdh' => ['mode' => 'on']]], 'text.sdh.mode must be one of leave, from_title, clear.'];
        yield 'audio keep offers no remove_sdh' => [['audio' => ['keep' => ['remove_sdh' => true]]], 'audio.keep.remove_sdh is not a known key.'];
        yield 'text keep offers no remove_commentary' => [['text' => ['keep' => ['remove_commentary' => true]]], 'text.keep.remove_commentary is not a known key.'];
        yield 'audio keep offers no None' => [['audio' => ['keep' => ['mode' => 'none']]], 'audio.keep.mode must be one of leave, only, except.'];
        yield 'unknown keep mode' => [['text' => ['keep' => ['mode' => 'some']]], 'text.keep.mode must be one of leave, only, except, none.'];
        yield 'audio cannot remove every track' => [['audio' => ['keep' => ['mode' => 'only', 'if_none_match' => 'remove']]], 'audio.keep.if_none_match must be one of keep_all, skip_file.'];
        yield 'a removal flag must be a boolean' => [['audio' => ['keep' => ['mode' => 'only', 'remove_commentary' => 'yes']]], 'audio.keep.remove_commentary must be true or false.'];
        yield 'a language that does not normalize' => [['audio' => ['keep' => ['mode' => 'only', 'languages' => ['en', 'klingon']]]], 'audio.keep.languages[1] is klingon, which is not a known language code or name.'];
        yield 'und is no language to keep' => [['text' => ['keep' => ['mode' => 'only', 'languages' => ['und']]]], 'text.keep.languages[0] is und, which is not a known language code or name.'];
        yield 'und appears once in an Order list' => [['text' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['und', 'UND']]]]]], 'text.order.rules[0].values[1] repeats the language und.'];
        yield 'a language that is not text' => [['audio' => ['keep' => ['mode' => 'only', 'languages' => [7]]]], 'audio.keep.languages[0] must be a language code or name.'];
        yield 'a repeated language after normalizing' => [['audio' => ['keep' => ['mode' => 'only', 'languages' => ['en', 'eng']]]], 'audio.keep.languages[1] repeats the language en.'];
        yield 'languages must be a list' => [['audio' => ['keep' => ['mode' => 'only', 'languages' => 'en']]], 'audio.keep.languages must be a list of at most 100 languages.'];
        yield 'a criterion the type does not offer' => [['audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'forced', 'direction' => 'first']]]]], 'audio.order.rules[0].by must be one of language, channels, format, bitrate, commentary, audio_description.'];
        yield 'subtitles have no audio description' => [['text' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'audio_description', 'direction' => 'last']]]]], 'text.order.rules[0].by must be one of forced, language, format, sdh, commentary.'];
        yield 'subtitles have no bitrate' => [['text' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'bitrate', 'direction' => 'descending']]]]], 'text.order.rules[0].by must be one of forced, language, format, sdh, commentary.'];
        yield 'a ranked rule takes no direction' => [['audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['en'], 'direction' => 'descending']]]]], 'audio.order.rules[0].direction must be absent, because a language rule ranks by its values.'];
        yield 'a direction rule takes no values' => [['audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'channels', 'values' => ['6']]]]]], 'audio.order.rules[0].values must be absent, because a channels rule sorts in a direction.'];
        yield 'a direction rule needs a direction' => [['audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'bitrate']]]]], 'audio.order.rules[0].direction must be one of descending, ascending.'];
        yield 'a direction the criterion does not offer' => [['audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'channels', 'direction' => 'first']]]]], 'audio.order.rules[0].direction must be one of descending, ascending.'];
        yield 'a role criterion sorts first or last' => [['text' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'sdh', 'direction' => 'descending']]]]], 'text.order.rules[0].direction must be one of first, last.'];
        yield 'a repeated criterion' => [['audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'channels', 'direction' => 'descending'], ['by' => 'channels', 'direction' => 'ascending']]]]], 'audio.order.rules[1].by repeats the criterion channels of an earlier rule.'];
        yield 'an empty format name' => [['text' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'format', 'values' => ['PGS', ' ']]]]]], 'text.order.rules[0].values[1] must be a format name of 1 to 64 bytes.'];
        yield 'original language is audio only' => [['text' => ['default' => ['mode' => 'original_language']]], 'text.default.mode must be one of leave, position, language, none.'];
        yield 'a forced track is never the default' => [['text' => ['default' => ['mode' => 'forced']]], 'text.default.mode must be one of leave, position, language, none.'];
        yield 'first track is now track number 1' => [['audio' => ['default' => ['mode' => 'first']]], 'audio.default.mode must be one of leave, position, original_language, language, none.'];
        yield 'video default is a track number alone' => [['video' => ['default' => ['mode' => 'none']]], 'video.default.mode must be one of leave, position.'];
        yield 'a track number default needs a number' => [['text' => ['default' => ['mode' => 'position']]], 'text.default.position is required for the position mode.'];
        yield 'a track number counts from 1' => [['text' => ['default' => ['mode' => 'position', 'position' => 0]]], 'text.default.position must be a whole number from 1 to 99.'];
        yield 'a track number stops at 99' => [['text' => ['default' => ['mode' => 'position', 'position' => 100]]], 'text.default.position must be a whole number from 1 to 99.'];
        yield 'a track number is a whole number' => [['text' => ['default' => ['mode' => 'position', 'position' => '2']]], 'text.default.position must be a whole number from 1 to 99.'];
        yield 'a language default needs a language' => [['audio' => ['default' => ['mode' => 'language']]], 'audio.default.language is required for the language mode.'];
        yield 'a default language is never original' => [['audio' => ['default' => ['mode' => 'language', 'language' => 'original']]], 'audio.default.language is original, which is not a known language code or name.'];
        yield 'a language given to another mode is still checked' => [['audio' => ['default' => ['mode' => 'position', 'position' => 1, 'language' => 'zxx']]], 'audio.default.language is zxx, which is not a known language code or name.'];
        yield 'a missing language needs a language' => [['video' => ['missing_language' => ['mode' => 'language']]], 'video.missing_language.language is required for the language mode.'];
        yield 'an unknown missing language mode' => [['text' => ['missing_language' => ['mode' => 'first']]], 'text.missing_language.mode must be one of leave, original_language, language.'];
        yield 'video names offer no language name' => [['video' => ['names' => ['mode' => 'language_name']]], 'video.names.mode must be one of leave, template, clear.'];
        yield 'a template mode needs a template' => [['audio' => ['names' => ['mode' => 'template']]], 'audio.names.template is required for the template mode.'];
        yield 'an empty template' => [['audio' => ['names' => ['mode' => 'template', 'template' => '  ']]], 'audio.names.template is empty.'];
        yield 'an unknown title token' => [['text' => ['names' => ['mode' => 'template', 'template' => '{language_name} {nonsense}']]], 'text.names.template uses the unknown title token {nonsense}.'];
        yield 'video names take no exceptions' => [['video' => ['names' => ['mode' => 'template', 'template' => '{codec}', 'exceptions' => []]]], 'video.names.exceptions is not a known key.'];
        yield 'exceptions that are not a list' => [['text' => ['names' => ['mode' => 'template', 'template' => '{codec}', 'exceptions' => ['role' => 'forced']]]], 'text.names.exceptions must be a list.'];
        yield 'an exception with an unknown key' => [['text' => ['names' => ['mode' => 'template', 'template' => '{codec}', 'exceptions' => [['role' => 'forced', 'template' => 'Signs', 'when' => 'always']]]]], 'text.names.exceptions[0].when is not a known key.'];
        yield 'an exception with an unknown role' => [['text' => ['names' => ['mode' => 'template', 'template' => '{codec}', 'exceptions' => [['role' => 'default', 'template' => 'Main']]]]], 'text.names.exceptions[0].role must be one of forced, hearing_impaired, visual_impaired, commentary, original.'];
        yield 'a repeated exception role' => [['audio' => ['names' => ['mode' => 'template', 'template' => '{codec}', 'exceptions' => [['role' => 'forced', 'template' => 'A'], ['role' => 'forced', 'template' => 'B']]]]], 'audio.names.exceptions[1].role repeats the role forced.'];
        yield 'an exception with no template' => [['text' => ['names' => ['mode' => 'template', 'template' => '{codec}', 'exceptions' => [['role' => 'forced']]]]], 'text.names.exceptions[0].template must be text of at most 1024 bytes.'];
        yield 'an exception with an empty template' => [['text' => ['names' => ['mode' => 'template', 'template' => '{codec}', 'exceptions' => [['role' => 'forced', 'template' => ' ']]]]], 'text.names.exceptions[0].template is empty.'];
        yield 'a template that is not text' => [['audio' => ['names' => ['mode' => 'template', 'template' => ['{codec}']]]], 'audio.names.template must be text of at most 1024 bytes.'];
        yield 'an unknown forced mode' => [['text' => ['forced' => ['mode' => 'set']]], 'text.forced.mode must be one of leave, from_title, clear.'];
        yield 'a setting that is not an object' => [['audio' => ['keep' => 'only']], 'audio.keep must be an object.'];
        yield 'a type that is not an object' => [['text' => ['keep', 'order']], 'text must be an object.'];
        yield 'custom rules must be a list' => [['custom_rules' => ['id' => 'x']], 'custom_rules must be a list.'];
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function versions(): iterable
    {
        yield 'version 1' => [1];
        yield 'version as text' => ['2'];
        yield 'no version' => [null];
    }

    #[DataProvider('versions')]
    public function testRefusesAnyVersionButTwo(mixed $version): void
    {
        $raw = $version === null ? [] : ['version' => $version];
        $result = $this->parser()->parse($raw);

        self::assertTrue($result->isFailure());
        self::assertSame('track_recipe.version must be 2.', $result->getCause()?->getMessage());
    }

    public function testParseJsonRefusesInvalidJsonAndANonObject(): void
    {
        $invalid = $this->parser()->parseJson('{"version": 2');
        self::assertTrue($invalid->isFailure());
        self::assertTrue($invalid->isInvalidJsonFailure());

        $list = $this->parser()->parseJson('[2]');
        self::assertTrue($list->isFailure());
        self::assertTrue($list->isInvalidJsonFailure());
    }

    public function testACustomRuleFailureCarriesItsPath(): void
    {
        $this->assertRefused(
            ['custom_rules' => [['id' => 'not-a-uuid', 'match' => ['kind' => 'group', 'combinator' => 'all', 'children' => []], 'edits' => []]]],
            'custom_rules[0].id must be a UUID v4.',
        );
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function recipe(array $fields): TrackRecipeV2
    {
        $result = $this->parser()->parse(['version' => 2] + $fields);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function assertRefused(array $fields, string $message): void
    {
        $result = $this->parser()->parse(['version' => 2] + $fields);

        self::assertTrue($result->isFailure(), 'Expected a refusal: ' . $message);
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame($message, $result->getCause()?->getMessage());
    }

    /** @return array<string, mixed> */
    private function example(): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(self::ARCHITECTURE_EXAMPLE, true, 32, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    private function parser(): TrackRecipeV2Parser
    {
        return new TrackRecipeV2Parser(new TrackLanguageNormalizer(new LanguageUtils()), new TrackCustomRuleParser());
    }
}
