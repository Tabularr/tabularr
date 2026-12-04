<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PresetBrowser;

use App\Library\TitleTags\TagSets\TagSetFileReader;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\PresetBrowser\TagSetCards;
use PHPUnit\Framework\TestCase;

/**
 * Holds what a card and the details of a tag set show in the preset browser.
 */
final class TagSetCardsTest extends TestCase
{
    /** @param array<string, mixed> $more */
    private static function set(array $more = []): \App\Library\TitleTags\TagSets\TagSet
    {
        $file = [
            'version' => 1, 'preset_type' => 'tag_set', 'name' => 'Home Theater Formats',
            'config' => $more + [
                'groups' => [['key' => 'formats', 'name' => 'Formats', 'color' => 'style-violet', 'icon' => 'fa-film']],
                'tags' => [
                    ['key' => '4k', 'label' => '4K', 'description' => '', 'color' => 'style-amber', 'icon' => 'fa-tv', 'group' => 'formats', 'follow_group_color' => false, 'follow_group_icon' => false, 'media_panel' => true],
                    ['key' => 'dv', 'label' => 'Dolby Vision', 'description' => 'HDR', 'color' => '', 'icon' => '', 'group' => 'formats', 'follow_group_color' => true, 'follow_group_icon' => true, 'media_panel' => true],
                ],
                'rules' => [
                    ['name' => '4K', 'description' => '', 'tags' => ['4k'], 'assignment_mode' => 'maintain', 'file_match_mode' => 'any_file',
                        'conditions' => [['source' => 'video', 'field' => 'width', 'operator' => 'gte', 'values' => ['3840'], 'track' => 'same']]],
                    ['name' => 'Dolby Vision', 'description' => '', 'tags' => ['dv'], 'assignment_mode' => 'add_only', 'file_match_mode' => 'any_file',
                        'conditions' => [['source' => 'video', 'field' => 'hdr_format', 'operator' => 'contains', 'values' => ['Dolby Vision']]]],
                ],
            ],
        ];
        $read = (new TagSetFileReader())->read((string) json_encode($file));
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $read->getValue();
    }

    public function testACardIsTheSetsChipsAndWhatItHolds(): void
    {
        $card = TagSetCards::card(self::set());

        self::assertSame(2, $card['size']);
        self::assertSame(['4K', 'Dolby Vision'], array_column($card['tags'], 'label'));
        self::assertSame(['style-amber', 'style-violet'], array_column($card['tags'], 'color'), 'A tag that follows its group takes its color.');
        self::assertSame('fa-film', $card['tags'][1]['icon']);
        self::assertSame('2 tags in Formats, 2 rules, which arrive turned off', $card['summary']);
        self::assertContains('Formats', $card['columns'], 'A set is found by its groups.');
        self::assertContains('Dolby Vision', $card['columns']);
    }

    public function testTheDetailsGiveEachTagWithTheRulesThatGiveIt(): void
    {
        $details = TagSetCards::details(self::set(), new LibraryVocabulary(true));

        self::assertCount(2, $details['tags']);
        self::assertSame('4K', $details['tags'][0]['label']);
        self::assertSame(['4K'], array_column($details['tags'][0]['rules'], 'name'));
        self::assertStringContainsString('Video · Same track · Width ≥ “3840”', $details['tags'][0]['rules'][0]['when']);
        $file = json_decode($details['file'], true);
        self::assertIsArray($file);
        self::assertSame('tag_set', $file['preset_type'] ?? null);
        self::assertSame('Home Theater Formats', $file['name'] ?? null);
    }
}
