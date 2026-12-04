<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionTypes;
use App\Library\TitleTags\Models\EffectiveTitleTag;

/**
 * A title's tags grouped by where they come from, for the media panel's Tags pane.
 *
 * Your Tags come first, the tags someone added here by hand, then the tags a tag rule adds,
 * then one group per connection that holds the title. A connection's group shows the app tags
 * its links bring in as chips, and the connection's own tags that no link maps as plain badges,
 * because those are read from it and never synced. Each group says in one line how its tags
 * change.
 *
 * The connections come from {@see TitleAppTagEditor::config()}, the same reading the title tag
 * editor shows, so the pane and the editor cannot disagree about what a connection holds.
 *
 * @phpstan-import-type EditorSection from TitleAppTagEditor
 * @phpstan-type TagGroup array{key: string, heading: string, type: string, tags: list<EffectiveTitleTag>, plain: list<string>, note: string, editable: bool}
 */
final readonly class TitleTagGroups
{
    /** @param list<TagGroup> $groups */
    public function __construct(public array $groups) {}

    /**
     * @param list<EffectiveTitleTag> $effective
     * @param list<EditorSection> $connections
     */
    public static function build(array $effective, array $connections): self
    {
        $byTagId = [];
        foreach ($effective as $tag) {
            $byTagId[$tag->tag->id] = $tag;
        }

        $manual = array_values(array_filter($effective, static fn(EffectiveTitleTag $tag): bool => $tag->hasManualAssignment));
        $groups = [self::group('manual', 'Your Tags', '', $manual, [], $manual === []
            ? 'No tags added here by hand.'
            : 'Added here by hand. They change only here.', true)];

        $ruled = array_values(array_filter($effective, static fn(EffectiveTitleTag $tag): bool => !$tag->hasManualAssignment
            && array_filter($tag->sources, static fn(string $source): bool => str_starts_with($source, 'rule:')) !== []));
        if ($ruled !== []) {
            $groups[] = self::group('rule', 'From Tag Rules', '', $ruled, [], 'Added while the title matches a rule.', false);
        }

        $placed = [];
        foreach ($connections as $section) {
            $tags = [];
            $plain = [];
            $directions = [];
            foreach ($section['current_tags'] as $option) {
                $linked = $option['linked_tag'];
                if ($linked !== null && isset($byTagId[$linked])) {
                    if (!isset($tags[$linked])) {
                        $tags[$linked] = $byTagId[$linked];
                        $placed[$linked] = true;
                    }
                    foreach ($option['links'] as $link) {
                        $directions[$link['direction']] = true;
                    }
                    continue;
                }
                $plain[] = $option['label'] !== '' ? $option['label'] : $option['remote_key'];
            }
            if ($tags === [] && $plain === []) {
                continue;
            }
            $name = $section['name'];
            $noun = ucfirst(ConnectionTypes::find($section['type'])->tagNoun ?? 'tag') . 's';
            $groups[] = self::group(
                'connection:' . $section['connection_id'],
                $name . ' ' . $noun,
                $section['type'],
                array_values($tags),
                $plain,
                self::connectionNote($name, array_keys($directions), $tags !== [], $plain !== []),
                false,
            );
        }

        // An app tag a link brought in from a connection that no longer holds the title still
        // shows, so no tag on the title goes missing from the pane.
        $unplaced = array_values(array_filter($effective, static fn(EffectiveTitleTag $tag): bool => !$tag->hasManualAssignment
            && !isset($placed[$tag->tag->id])
            && array_filter($tag->sources, static fn(string $source): bool => str_starts_with($source, 'integration:')) !== []));
        if ($unplaced !== []) {
            $groups[] = self::group('synced', 'Synced Tags', '', $unplaced, [], 'Brought in by a tag link.', false);
        }

        return new self($groups);
    }

    /**
     * @param list<EffectiveTitleTag> $tags
     * @param list<string> $plain
     * @return TagGroup
     */
    private static function group(string $key, string $heading, string $type, array $tags, array $plain, string $note, bool $editable): array
    {
        return ['key' => $key, 'heading' => $heading, 'type' => $type, 'tags' => $tags, 'plain' => $plain,
            'note' => $note, 'editable' => $editable];
    }

    /** @param list<string> $directions */
    private static function connectionNote(string $name, array $directions, bool $hasLinked, bool $hasPlain): string
    {
        $plainNote = 'Read from ' . $name . '. They are not linked to a title tag, so nothing syncs them.';
        if (!$hasLinked) {
            return $plainNote;
        }
        $linkedNote = match (true) {
            in_array('bidirectional', $directions, true) => 'Synced both ways. ' . $name . ' gets a tag added here, and its changes come here when it syncs.',
            in_array('inbound', $directions, true) => 'Synced as automatic tags. They change in ' . $name . '.',
            default => 'Sent to ' . $name . ' from here.',
        };

        return $hasPlain ? $linkedNote . ' The plain ones are read from ' . $name . ' and are not linked to a title tag, so nothing syncs them.' : $linkedNote;
    }
}
