<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Library\TitleTags\Models\TitleTagDeleteImpact;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\TagConfirm;
use App\Web\Query\TagEditorTag;
use App\Web\Query\TagViewLink;
use PHPUnit\Framework\TestCase;

/**
 * The Delete Tag and Unlink questions the server writes for `app/confirm`: what each takes
 * with it, and the option to clear the app only where a link pushes to it.
 */
final class TagConfirmTest extends TestCase
{
    /** Only a link that pushes offers to clear its app titles, and the toggle starts unchecked. */
    public function testTheDeleteConfirmOffersAnAppClearOnlyForALinkThatPushes(): void
    {
        $links = [
            new TagViewLink(3, 1, 'Sonarr Main', 'sonarr', '5', 'anime', 'bidirectional', 2),
            new TagViewLink(4, 2, 'Plex', 'plex', 'anime', 'anime', 'inbound', 1),
        ];
        $confirm = TagConfirm::delete(
            TagEditorTag::fromRow($this->tagRowArray(), $links, 1_240, 0, 0),
            new TitleTagDeleteImpact(1_240, [], ['Anime rule'], [], 1),
        );

        self::assertSame(['Delete Tag', 'Needs review is removed from 1,240 titles and deleted.', 'danger', 'Delete Tag', 'delete-tag'], [
            $confirm['title'], $confirm['message'], $confirm['variant'], $confirm['okLabel'], $confirm['helpDialog'],
        ]);
        self::assertSame([
            'It is unlinked from Sonarr Main and Plex, whose titles keep the connection tag unless you remove it below. The next sync leaves those connection tags out until you restore them under Skipped.',
            'The rule Anime rule adds only this tag, so it is deleted.',
            'Its workspace is deleted.',
        ], $confirm['list']);
        self::assertIsArray($confirm['toggles']);
        self::assertCount(1, $confirm['toggles']);
        self::assertIsArray($confirm['toggles'][0]);
        self::assertSame(['clear_remote:3', 'Also remove it from the titles in Sonarr Main'], [$confirm['toggles'][0]['name'], $confirm['toggles'][0]['label']]);
        self::assertArrayNotHasKey('checked', $confirm['toggles'][0]);
    }

    public function testTheDeleteConfirmOfAnUnusedTagSaysNoTitleHasIt(): void
    {
        $confirm = TagConfirm::delete(
            TagEditorTag::fromRow($this->tagRowArray(), [], 0, 0, 0),
            new TitleTagDeleteImpact(0, [], [], ['Mixed rule'], 0),
        );

        self::assertSame('No title has Needs review. The tag is deleted.', $confirm['message']);
        self::assertSame(['The rule Mixed rule keeps adding its other tags.'], $confirm['list']);
        self::assertSame([], $confirm['toggles']);
    }

    public function testABlockedDeleteNamesWhatStopsItAndOffersMergeInstead(): void
    {
        $confirm = TagConfirm::blockedDelete(
            TagEditorTag::fromRow($this->tagRowArray(), [], 3, 3, 0),
            new TitleTagDeleteImpact(3, [['kind' => 'filter', 'name' => 'Review queue'], ['kind' => 'policy', 'name' => 'Protect']], [], [], 0),
        );

        self::assertSame('Needs review cannot be deleted while these match on it.', $confirm['message']);
        self::assertSame(['Saved filter Review queue', 'Safety policy Protect'], $confirm['list']);
        self::assertSame(['warning', 'Merge Into…', 'Close'], [
            $confirm['variant'], $confirm['okLabel'], $confirm['cancelLabel'],
        ]);
        self::assertArrayNotHasKey('okVariant', $confirm, 'the commit takes the warning tone');
    }

    /** The editor's Unlink names the app tag and offers the clear only to a link that pushes. */
    public function testTheEditorUnlinkConfirmOffersTheClearOnlyToALinkThatPushes(): void
    {
        $pushing = new TagViewLink(3, 1, 'Sonarr Main', 'sonarr', '5', 'anime', 'bidirectional', 2);
        $pulling = new TagViewLink(4, 2, 'Plex', 'plex', 'anime-key', '', 'inbound', 1);
        $editor = TagEditorTag::fromRow($this->tagRowArray(), [$pushing, $pulling], 3, 0, 0);

        $push = TagConfirm::editorUnlink($editor, $pushing);
        $pull = TagConfirm::editorUnlink($editor, $pulling);

        self::assertSame(['Unlink from Sonarr Main', 'Needs review stays, with its other links.'], [$push['title'], $push['message']]);
        self::assertSame(
            'The 2 titles Sonarr Main tagged lose it here, and the next sync skips “anime” until you restore it from Sonarr Main → Skipped.',
            $push['detail'],
        );
        self::assertIsArray($push['checkbox']);
        self::assertSame('Also remove it from the titles in Sonarr', $push['checkbox']['label']);
        self::assertSame(
            'The 1 title Plex tagged loses it here, and the next sync skips “anime-key” until you restore it from Plex → Skipped.',
            $pull['detail'],
        );
        self::assertNull($pull['checkbox']);
    }

    /** Both Unlink confirms open the same help page, which covers the page's app view and the editor. */
    public function testTheEditorUnlinkConfirmCarriesTheUnlinkHelp(): void
    {
        $link = new TagViewLink(3, 1, 'Sonarr Main', 'sonarr', '5', 'anime', 'bidirectional', 2);

        self::assertSame(HelpDialog::UnlinkTag->value, TagConfirm::editorUnlink(TagEditorTag::fromRow($this->tagRowArray(), [$link], 3, 0, 0), $link)['helpDialog'] ?? null);
    }

    /** @return array<string, mixed> */
    private function tagRowArray(): array
    {
        return [
            'id' => 7,
            'tag_key' => 'needs-review',
            'label' => 'Needs review',
            'label_normalized' => 'needs review',
            'description' => '',
            'color' => 'style-violet',
            'icon' => '',
            'is_archived' => 0,
            'sort_order' => 0,
            'title_count' => 0,
            'created_at' => '2024-01-01 00:00:00',
            'updated_at' => '2024-01-01 00:00:00',
        ];
    }
}
