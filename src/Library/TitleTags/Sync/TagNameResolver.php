<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Config\SettingsRegistry;
use App\Core\Utils\InvalidUtf8;

/**
 * Chooses the tag a new remote tag lands on, under docs/TITLE_TAG_SYNC.md "Decision path for
 * one remote tag".
 *
 * It first tries the tag a removed link on this connection held under the same name. With
 * linking on, it then tries the tag another connection links under the same name, the tag a
 * removed link on another connection held under it, and the tag here whose label is the name
 * and that no link holds, all ignoring letter case. Otherwise it creates a tag.
 * A new tag's label is the remote name cleaned by the connection's switches. A label another
 * tag holds gets the connection name in brackets. An archived tag is reused only when its app
 * deleted it, and a tag the user archived refuses the remote tag.
 */
final readonly class TagNameResolver
{
    public function __construct(private TagNameSmartCaseConverter $smartCaseConverter) {}

    /**
     * Resolves one remote name, and claims the label of a tag it will create. A
     * `$chosenLabel` from the sync preview replaces the cleaned label of a created tag.
     */
    public function resolve(
        TagNameIndex $index,
        int $connectionId,
        string $connectionName,
        string $remoteName,
        bool $linkSameNames,
        bool $cleanSeparators,
        bool $smartCase,
        bool $keepShortUpper,
        ?string $chosenLabel = null,
    ): TagNameResolution {
        $former = $index->takeFormerLink($remoteName, $connectionId);
        if ($former !== null) {
            return self::formerTag($index, $former);
        }

        if ($linkSameNames) {
            $linked = $index->linkedElsewhere($remoteName, $connectionId);
            if ($linked !== null) {
                $tag = $linked['tag'];
                if ($tag['archived'] && $tag['archive_kind'] !== 'remote_deleted') {
                    return TagNameResolution::refused(TagSyncSkipReason::ArchivedHere, $tag['id'], $tag['label']);
                }

                return TagNameResolution::linkedName($tag['id'], $tag['label'], $linked['connection_name'], $tag['archived']);
            }

            $former = $index->formerLinkElsewhere($remoteName, $connectionId);
            if ($former !== null) {
                return self::formerTag($index, $former);
            }

            $tag = $index->unlinkedTagWithLabel($remoteName);
            if ($tag !== null) {
                if ($tag['archived'] && $tag['archive_kind'] !== 'remote_deleted') {
                    return TagNameResolution::refused(TagSyncSkipReason::ArchivedHere, $tag['id'], $tag['label']);
                }
                $index->markLinked($tag['id']);

                return TagNameResolution::label($tag['id'], $tag['label'], $tag['archived']);
            }
        }

        $label = trim($chosenLabel ?? $this->smartCaseConverter->convert($remoteName, $cleanSeparators, $smartCase, $keepShortUpper));
        if ($label === '' || InvalidUtf8::isIn($label) || preg_match('/[\x00-\x1F\x7F]/', $label) === 1) {
            return TagNameResolution::refused(TagSyncSkipReason::InvalidName, null, $label);
        }

        $nameTaken = $index->isTaken($label);
        $takenByTagId = $index->tagWithLabel($label)['id'] ?? null;
        if ($nameTaken) {
            $base = sprintf('%s (%s)', $label, $connectionName);
            $label = $base;
            for ($suffix = 2; $index->isTaken($label); $suffix++) {
                $label = $base . ' ' . $suffix;
            }
        }
        if (mb_strlen($label) > SettingsRegistry::TITLE_TAG_LABEL_MAX_LENGTH) {
            return TagNameResolution::refused(TagSyncSkipReason::InvalidName, null, $label);
        }

        $index->claim($label);

        return TagNameResolution::created($label, $nameTaken, $takenByTagId);
    }

    /**
     * The tag a removed link held, restored when its app deleted it and refused when the user
     * archived it, as TITLE_TAG_SYNC.md "Decision path for one remote tag" treats a
     * same-named tag.
     *
     * @param array{connection_name: string, tag: array{id: int, label: string, archived: bool, archive_kind: ?string}} $former
     */
    private static function formerTag(TagNameIndex $index, array $former): TagNameResolution
    {
        $tag = $former['tag'];
        if ($tag['archived'] && $tag['archive_kind'] !== 'remote_deleted') {
            return TagNameResolution::refused(TagSyncSkipReason::ArchivedHere, $tag['id'], $tag['label']);
        }
        $index->markLinked($tag['id']);

        return TagNameResolution::formerLink($tag['id'], $tag['label'], $former['connection_name'], $tag['archived']);
    }
}
