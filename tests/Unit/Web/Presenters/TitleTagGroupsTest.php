<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Library\TitleTags\Models\EffectiveTitleTag;
use App\Web\Presenters\TitleAppTagEditor;
use App\Web\Presenters\TitleTagGroups;
use PHPUnit\Framework\TestCase;

/**
 * The Tags pane groups a title's tags by where they come from: the ones added by hand, the ones
 * a rule adds, one group per connection with its mapped tags as chips and its unmapped ones as
 * plain labels, and any tag a link brought in from a connection no longer listed.
 *
 * @phpstan-import-type EditorSection from TitleAppTagEditor
 * @phpstan-import-type EditorOption from TitleAppTagEditor
 */
final class TitleTagGroupsTest extends TestCase
{
    /** With nothing added by hand, Your Tags still shows, so there is somewhere to add one. */
    public function testYourTagsAlwaysShowsAndIsTheOnlyEditableGroup(): void
    {
        $groups = TitleTagGroups::build([], [])->groups;

        self::assertCount(1, $groups);
        self::assertSame('Your Tags', $groups[0]['heading']);
        self::assertTrue($groups[0]['editable']);
        self::assertSame('No tags added here by hand.', $groups[0]['note']);
    }

    public function testManualAndRuleTagsHaveGroupsOfTheirOwn(): void
    {
        $groups = TitleTagGroups::build([
            self::tag(1, 'Favorite', 'manual:user', manual: true),
            self::tag(2, 'Anime', 'rule:7'),
        ], [])->groups;

        self::assertSame(['manual', 'rule'], array_column($groups, 'key'));
        self::assertSame(['Favorite'], self::labels($groups[0]));
        self::assertSame('Added here by hand. They change only here.', $groups[0]['note']);
        self::assertSame(['Anime'], self::labels($groups[1]));
        self::assertFalse($groups[1]['editable']);
    }

    /**
     * A connection's mapped tags are chips and its unmapped ones plain labels, and its note says
     * both how the mapped ones sync and that the plain ones do not. Plex calls them labels.
     */
    public function testAConnectionShowsItsMappedTagsAsChipsAndItsOthersAsPlainLabels(): void
    {
        $groups = TitleTagGroups::build(
            [self::tag(3, '4K', 'integration:4:9')],
            [self::section(4, 'Plex Main', 'plex', [
                self::option('4k', '4K', 3, 'bidirectional'),
                self::option('kids', 'Kids'),
                self::option('raw-key', ''),
            ])],
        )->groups;

        self::assertSame(['manual', 'connection:4'], array_column($groups, 'key'));
        self::assertSame('Plex Main Labels', $groups[1]['heading']);
        self::assertSame('plex', $groups[1]['type']);
        self::assertSame(['4K'], self::labels($groups[1]));
        self::assertSame(['Kids', 'raw-key'], $groups[1]['plain']);
        self::assertSame(
            'Synced both ways. Plex Main gets a tag added here, and its changes come here when it syncs. The plain ones are read from Plex Main and are not linked to a title tag, so nothing syncs them.',
            $groups[1]['note'],
        );
    }

    public function testTheNoteFollowsTheLinksDirection(): void
    {
        $note = static fn(?string $direction): string => TitleTagGroups::build(
            [self::tag(3, 'Kids', 'integration:1:2')],
            [self::section(1, 'Sonarr Main', 'sonarr', [self::option('kids', 'Kids', $direction === null ? null : 3, $direction ?? '')])],
        )->groups[1]['note'];

        self::assertSame('Synced as automatic tags. They change in Sonarr Main.', $note('inbound'));
        self::assertSame('Sent to Sonarr Main from here.', $note('outbound'));
        self::assertSame('Read from Sonarr Main. They are not linked to a title tag, so nothing syncs them.', $note(null));
    }

    /** A connection holding no tag for the title has no group. */
    public function testAConnectionWithoutTagsHasNoGroup(): void
    {
        $groups = TitleTagGroups::build([], [self::section(1, 'Sonarr Main', 'sonarr', [])])->groups;

        self::assertSame(['manual'], array_column($groups, 'key'));
    }

    /** A tag a link brought in from a connection the pane does not list still shows, as a synced tag. */
    public function testATagFromAnUnlistedConnectionShowsAsSynced(): void
    {
        $groups = TitleTagGroups::build([self::tag(5, 'Old', 'integration:9:1')], [])->groups;

        self::assertSame(['manual', 'synced'], array_column($groups, 'key'));
        self::assertSame(['Old'], self::labels($groups[1]));
    }

    /**
     * @param array{tags: list<EffectiveTitleTag>} $group
     * @return list<string>
     */
    private static function labels(array $group): array
    {
        return array_map(static fn(EffectiveTitleTag $tag): string => $tag->tag->label, $group['tags']);
    }

    private static function tag(int $id, string $label, string $sources, bool $manual = false): EffectiveTitleTag
    {
        return EffectiveTitleTag::fromRow([
            'id' => $id,
            'tag_key' => strtolower($label),
            'label' => $label,
            'label_normalized' => strtolower($label),
            'media_title_id' => 12,
            'sources' => $sources,
            'has_manual_assignment' => $manual ? 1 : 0,
            'show_in_media_panel' => 1,
        ]);
    }

    /**
     * @param list<EditorOption> $current
     * @return EditorSection
     */
    private static function section(int $id, string $name, string $type, array $current): array
    {
        return ['connection_id' => $id, 'name' => $name, 'type' => $type, 'tag_noun' => 'tag', 'normalize_names' => false,
            'current_tags' => $current, 'options' => [], 'hidden_tags' => [], 'refused_pushes' => [], 'settings_url' => '', 'note' => '', 'tag_links' => [], 'tag_titles' => [], 'save_sends' => 500];
    }

    /** @return EditorOption */
    private static function option(string $key, string $label, ?int $linkedTag = null, string $direction = ''): array
    {
        return ['remote_key' => $key, 'remote_name' => $label, 'label' => $label, 'color' => '', 'icon' => '', 'current' => true,
            'linked_tag' => $linkedTag, 'links' => $linkedTag === null ? [] : [['mapping_id' => 1, 'tag_id' => $linkedTag, 'direction' => $direction, 'enabled' => true, 'hidden' => false]],
            'add_warnings' => [], 'remove_warnings' => [], 'hide' => []];
    }
}
