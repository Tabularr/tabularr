<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Utils\RowCast;
use App\Core\Utils\UnicodeLower;
use App\Library\TitleTags\TitleTagService;

/**
 * Every tag label here, which tags a link holds, every name a link holds, and the tag each
 * removed link's name meant on its connection, which the resolution order and the bracketed
 * name of TITLE_TAG_SYNC.md "Decision path for one remote tag" read.
 *
 * A plan claims the label of each tag it will create, so two remote tags in one plan cannot
 * be given the same new label. A claimed label is a linked tag's, so no later remote tag
 * lands on it by label.
 */
final class TagNameIndex
{
    /** @var array<string, array{id: int, label: string, archived: bool, archive_kind: ?string}> */
    private array $tagsByLabel = [];

    /** @var array<int, array{id: int, label: string, archived: bool, archive_kind: ?string}> */
    private array $tagsById = [];

    /** @var array<string, list<array{connection_id: int, connection_name: string, tag_id: int}>> */
    private readonly array $linksByName;

    /** @var array<string, string> normalized label to the label a plan will create */
    private array $claimed = [];

    /** @var array<int, true> */
    private array $linkedTagIds = [];

    /** @var array<int, array<string, array{tag_id: int, connection_name: string}>> by connection id, then lowercased remote name */
    private array $formerLinks = [];

    /**
     * @param list<array<string, mixed>> $tagRows `id`, `label`, `label_normalized`, `is_archived`, `archive_kind`
     * @param list<array<string, mixed>> $linkRows `connection_id`, `connection_name`, `remote_name`, `tag_id`, oldest link first
     * @param list<array<string, mixed>> $formerLinkRows `connection_id`, `connection_name`, `remote_name`, `tag_id`
     */
    public function __construct(array $tagRows, array $linkRows, array $formerLinkRows = [])
    {
        foreach ($tagRows as $row) {
            $tag = [
                'id' => RowCast::int($row['id'] ?? null),
                'label' => RowCast::string($row['label'] ?? null),
                'archived' => RowCast::bool($row['is_archived'] ?? null),
                'archive_kind' => RowCast::nullableString($row['archive_kind'] ?? null),
            ];
            $this->tagsById[$tag['id']] = $tag;
            $this->tagsByLabel[RowCast::string($row['label_normalized'] ?? null)] = $tag;
        }
        $linksByName = [];
        foreach ($linkRows as $row) {
            $this->linkedTagIds[RowCast::int($row['tag_id'] ?? null)] = true;
            $name = RowCast::string($row['remote_name'] ?? null);
            if ($name === '') {
                continue;
            }
            $linksByName[UnicodeLower::lower($name)][] = [
                'connection_id' => RowCast::int($row['connection_id'] ?? null),
                'connection_name' => RowCast::string($row['connection_name'] ?? null),
                'tag_id' => RowCast::int($row['tag_id'] ?? null),
            ];
        }
        $this->linksByName = $linksByName;
        foreach ($formerLinkRows as $row) {
            $this->rememberFormerLink(
                RowCast::int($row['connection_id'] ?? null),
                RowCast::string($row['connection_name'] ?? null),
                RowCast::string($row['remote_name'] ?? null),
                RowCast::int($row['tag_id'] ?? null),
            );
        }
    }

    /**
     * The tag a removed link on this connection held under this name, ignoring case, which
     * the next link under the name takes. Taking it forgets it.
     *
     * @return array{connection_name: string, tag: array{id: int, label: string, archived: bool, archive_kind: ?string}}|null
     */
    public function takeFormerLink(string $remoteName, int $connectionId): ?array
    {
        $name = UnicodeLower::lower($remoteName);
        $former = $this->formerLinks[$connectionId][$name] ?? null;
        unset($this->formerLinks[$connectionId][$name]);
        $tag = $former !== null ? $this->tagsById[$former['tag_id']] ?? null : null;

        return $former !== null && $tag !== null ? ['connection_name' => $former['connection_name'], 'tag' => $tag] : null;
    }

    /**
     * The tag a removed link on another connection held under this name, ignoring case, from
     * the lowest connection id.
     *
     * @return array{connection_name: string, tag: array{id: int, label: string, archived: bool, archive_kind: ?string}}|null
     */
    public function formerLinkElsewhere(string $remoteName, int $connectionId): ?array
    {
        $name = UnicodeLower::lower($remoteName);
        $connectionIds = array_keys($this->formerLinks);
        sort($connectionIds);
        foreach ($connectionIds as $otherId) {
            $former = $otherId !== $connectionId ? $this->formerLinks[$otherId][$name] ?? null : null;
            $tag = $former !== null ? $this->tagsById[$former['tag_id']] ?? null : null;
            if ($former !== null && $tag !== null) {
                return ['connection_name' => $former['connection_name'], 'tag' => $tag];
            }
        }

        return null;
    }

    /** Records that a link this plan removes held this name, as its apply will store. */
    public function rememberFormerLink(int $connectionId, string $connectionName, string $remoteName, int $tagId): void
    {
        if ($remoteName !== '') {
            $this->formerLinks[$connectionId][UnicodeLower::lower($remoteName)] = [
                'tag_id' => $tagId,
                'connection_name' => $connectionName,
            ];
        }
    }

    /**
     * The oldest link on another connection whose remote name is this name, ignoring case.
     *
     * @return array{connection_name: string, tag: array{id: int, label: string, archived: bool, archive_kind: ?string}}|null
     */
    public function linkedElsewhere(string $remoteName, int $connectionId): ?array
    {
        foreach ($this->linksByName[UnicodeLower::lower($remoteName)] ?? [] as $link) {
            $tag = $this->tagsById[$link['tag_id']] ?? null;
            if ($link['connection_id'] !== $connectionId && $tag !== null) {
                return ['connection_name' => $link['connection_name'], 'tag' => $tag];
            }
        }

        return null;
    }

    /** @return array{id: int, label: string, archived: bool, archive_kind: ?string}|null */
    public function tagById(int $tagId): ?array
    {
        return $this->tagsById[$tagId] ?? null;
    }

    /** @return array{id: int, label: string, archived: bool, archive_kind: ?string}|null */
    public function tagWithLabel(string $label): ?array
    {
        return $this->tagsByLabel[TitleTagService::normalizeLabel($label)] ?? null;
    }

    /**
     * The tag with this label that no link holds, or null. The label step reaches only such a
     * tag, so a tag the sync created from another remote name is found by that name alone.
     *
     * @return array{id: int, label: string, archived: bool, archive_kind: ?string}|null
     */
    public function unlinkedTagWithLabel(string $label): ?array
    {
        $tag = $this->tagWithLabel($label);

        return $tag !== null && !isset($this->linkedTagIds[$tag['id']]) ? $tag : null;
    }

    /** Records that a plan links this tag, so no later remote tag lands on it by label. */
    public function markLinked(int $tagId): void
    {
        $this->linkedTagIds[$tagId] = true;
    }

    /** Whether a tag here or a tag the plan will create holds this label. */
    public function isTaken(string $label): bool
    {
        $normalized = TitleTagService::normalizeLabel($label);

        return isset($this->tagsByLabel[$normalized]) || isset($this->claimed[$normalized]);
    }

    /**
     * Records what a plan does to a tag whose remote tag was deleted, before the plan resolves
     * its new remote tags. The tag's links are gone, an archive makes it one a same-named
     * remote tag restores, and a delete frees its label.
     */
    public function applyRemoteDelete(int $tagId, bool $deleted): void
    {
        $tag = $this->tagsById[$tagId] ?? null;
        if ($tag === null) {
            return;
        }
        $normalized = TitleTagService::normalizeLabel($tag['label']);
        unset($this->linkedTagIds[$tagId]);
        if ($deleted) {
            unset($this->tagsById[$tagId], $this->tagsByLabel[$normalized]);
            return;
        }
        $tag['archived'] = true;
        $tag['archive_kind'] = 'remote_deleted';
        $this->tagsById[$tagId] = $tag;
        $this->tagsByLabel[$normalized] = $tag;
    }

    /** Reserves a label for a tag the plan will create. */
    public function claim(string $label): void
    {
        $this->claimed[TitleTagService::normalizeLabel($label)] = $label;
    }
}
