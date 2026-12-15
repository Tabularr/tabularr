<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\UnicodeLower;
use App\Library\TitleTags\Remote\ServarrTagKey;
use App\MediaServer\MediaServerService;
use Closure;

/**
 * Builds one connection's sync plan from a loaded snapshot, writing nothing.
 *
 * A Plex link, or a Servarr link with no kept name, yields a Rename row when the app renamed its
 * tag. A Servarr link with a kept name is held instead and yields nothing. A remote tag that is not
 * linked is skipped when the user unlinked or skipped it or a filter leaves it out, listed for
 * review on a Review connection, and imported on an Automatic one. Filters and group join
 * filters read the remote name and its title count, never the cleaned label. A link whose
 * remote tag left an indexed catalog is handled on a Review or Automatic connection, as
 * TITLE_TAG_SYNC.md "Skips, unlinking and remote deletion" says. The choices staged in a sync
 * preview import a filtered remote tag, rename a new tag or link a remote tag to a chosen tag.
 */
final readonly class TagSyncPlanner
{
    public function __construct(
        private TagNameResolver $resolver,
        private TagAppearancePicker $appearance,
    ) {}

    /**
     * @param Closure(int, list<int>): Result<bool> $tagUsedElsewhere whether a tag has a use
     *        besides the given links, asked only when Delete the Tag is chosen
     * @return Result<TagSyncPlan>
     */
    public function plan(
        TagSyncConnection $connection,
        TagSyncSettings $settings,
        TagSyncSnapshot $snapshot,
        TagGroupJoinMatcher $groups,
        Closure $tagUsedElsewhere,
        ?TagSyncChoices $choices = null,
    ): Result {
        $choices ??= TagSyncChoices::none();
        $mediaServer = MediaServerService::tryFrom($connection->type) !== null;
        $byId = [];
        $byName = [];
        $catalog = self::distinctKeys($snapshot->catalog);
        $byKey = [];
        foreach ($catalog as $index => $entry) {
            $byKey[UnicodeLower::lower($entry['key'])] = $index;
            $byName[UnicodeLower::lower($entry['name'])] ??= $index;
        }
        foreach ($snapshot->catalog as $entry) {
            $byId[$entry['id']] = $byKey[UnicodeLower::lower($entry['key'])];
        }

        $rows = [];
        $linked = [];
        $gone = [];
        foreach ($snapshot->links as $link) {
            $key = $link['remote_key'];
            $name = $mediaServer ? $key : ServarrTagKey::nameOf($key);
            $index = match (true) {
                $mediaServer => self::serverLabelIndex($key, $byName, $byId),
                $name === null => $byId[$key] ?? null,
                default => $byName[UnicodeLower::lower($name)] ?? null,
            };
            if ($index !== null) {
                $linked[$index] = true;
                // A label named by the digits of a key that numbers another label is the link's
                // label too, as its reads take it, so it is no new label either.
                if ($mediaServer && isset($byName[UnicodeLower::lower($key)])) {
                    $linked[$byName[UnicodeLower::lower($key)]] = true;
                }
                $entry = $catalog[$index];
                // A Servarr link keeps the name it was made on, so a new name for its id holds it
                // until a person settles it, as TITLE_TAG_SYNC.md "Held links" says.
                if ($entry['name'] !== $link['remote_name'] && ($mediaServer || $link['remote_name'] === '')) {
                    $rows[] = TagSyncPlanRow::rename(
                        $link['id'],
                        $key,
                        $entry['name'],
                        $entry['titles'],
                        $link['remote_name'],
                        $link['tag_id'],
                        $link['label'],
                    );
                }
                continue;
            }
            if ($catalog !== [] && $settings->mode !== TagSyncMode::Off && self::judged($link, $mediaServer, $byName)) {
                $gone[] = $link;
            }
        }

        $deleted = $this->remoteDeletedRows($connection, $settings, $snapshot, $gone, $tagUsedElsewhere);
        if ($deleted->isFailure()) {
            return $deleted;
        }
        array_push($rows, ...$deleted->getValue());

        if ($settings->mode !== TagSyncMode::Off) {
            foreach ($catalog as $index => $entry) {
                if (!isset($linked[$index])) {
                    $row = $this->newTagRow($connection, $settings, $snapshot, $groups, $entry, $choices->for($entry['key']));
                    if ($row->isFailure()) {
                        return $row;
                    }
                    $rows[] = $row->getValue();
                }
            }
        }

        return Result::successWithObject(TagSyncPlan::of($connection, $settings, $catalog !== [], $rows));
    }

    /**
     * The catalog entry of a media server link's label, by the rule the sends and reads follow in
     * {@see \App\Library\TitleTags\Remote\TitleTagRemoteMatches::serverLabel()}: a key of digits
     * that numbers a label names that label, even where an earlier send made a label whose name
     * is those digits, and any other key names the label of that name in any letter case, else the
     * label it numbers. Were the label named by the digits taken first, the label the link sends
     * would look unlinked, and Automatic mode would make it a second tag that every send of the
     * first turns on as a change made in the server.
     *
     * @param array<string, int> $byName catalog entries by their name without case
     * @param array<array-key, int> $byId catalog entries by their id
     */
    private static function serverLabelIndex(string $key, array $byName, array $byId): ?int
    {
        if (ctype_digit($key) && isset($byId[$key])) {
            return $byId[$key];
        }

        return $byName[UnicodeLower::lower($key)] ?? $byId[$key] ?? null;
    }

    /**
     * The catalog with one entry per key, compared without case. Plex can list one label
     * name under two ids, and a Plex link keys by name, so both are one remote tag.
     *
     * @param list<array{key: string, id: string, name: string, titles: int}> $catalog
     * @return list<array{key: string, id: string, name: string, titles: int}>
     */
    private static function distinctKeys(array $catalog): array
    {
        $distinct = [];
        foreach ($catalog as $entry) {
            $distinct[UnicodeLower::lower($entry['key'])] ??= $entry;
        }

        return array_values($distinct);
    }

    /**
     * Whether a link missing from the catalog means the app deleted its remote tag.
     *
     * A Servarr link keyed by a name, and a Plex link that pushes, may name a tag the push has
     * not created yet, so neither is judged. A Servarr tag number that left the catalog may be
     * another app's at the same address, so the link is held, as HeldTagLink says, and judged
     * only when the catalog shows the link's own name under a new number, which says the app
     * deleted the tag and made it again.
     *
     * @param array{direction: string, remote_key: string, remote_name: string} $link
     * @param array<string, int> $byName catalog entries by their name without case
     */
    private static function judged(array $link, bool $mediaServer, array $byName): bool
    {
        if ($mediaServer) {
            return $link['direction'] === 'inbound';
        }

        return ServarrTagKey::isNumber($link['remote_key'])
            && $link['remote_name'] !== ''
            && isset($byName[UnicodeLower::lower($link['remote_name'])]);
    }

    /**
     * @param list<array{id: int, remote_key: string, remote_name: string, tag_id: int, direction: string, label: string, archived: bool}> $gone
     * @param Closure(int, list<int>): Result<bool> $tagUsedElsewhere
     * @return Result<list<TagSyncPlanRow>>
     */
    private function remoteDeletedRows(
        TagSyncConnection $connection,
        TagSyncSettings $settings,
        TagSyncSnapshot $snapshot,
        array $gone,
        Closure $tagUsedElsewhere,
    ): Result {
        $goneIds = array_map(static fn(array $link): int => $link['id'], $gone);
        $rows = [];
        foreach ($gone as $link) {
            $holders = array_diff($snapshot->linkIdsByTag[$link['tag_id']] ?? [], $goneIds);
            $outcome = match (true) {
                $holders !== [] => TagRemoteDeleteOutcome::HeldByLink,
                $settings->remoteDelete === TagRemoteDeleteAction::Keep, $link['archived'] => TagRemoteDeleteOutcome::Keep,
                $settings->remoteDelete === TagRemoteDeleteAction::Archive => TagRemoteDeleteOutcome::Archive,
                default => null,
            };
            if ($outcome === null) {
                $used = $tagUsedElsewhere($link['tag_id'], $goneIds);
                if ($used->isFailure()) {
                    return $used;
                }
                $outcome = $used->getValue() ? TagRemoteDeleteOutcome::ArchiveInsteadOfDelete : TagRemoteDeleteOutcome::Delete;
            }
            if (in_array($outcome, [TagRemoteDeleteOutcome::Archive, TagRemoteDeleteOutcome::ArchiveInsteadOfDelete, TagRemoteDeleteOutcome::Delete], true)) {
                $snapshot->names->applyRemoteDelete($link['tag_id'], $outcome === TagRemoteDeleteOutcome::Delete);
            }
            if ($outcome !== TagRemoteDeleteOutcome::Delete) {
                $snapshot->names->rememberFormerLink($connection->connectionId, $connection->name, $link['remote_name'], $link['tag_id']);
            }
            $rows[] = TagSyncPlanRow::remoteDeleted(
                $link['id'],
                $link['remote_key'],
                $link['remote_name'],
                $link['tag_id'],
                $link['label'],
                $outcome,
            );
        }

        return Result::successWithArray($rows);
    }

    /**
     * The row of one remote tag no link on this connection holds. A chosen tag that is gone
     * or that the user archived fails the plan, since the preview offered it moments ago.
     *
     * @param array{key: string, id: string, name: string, titles: int} $entry
     * @return Result<TagSyncPlanRow>
     */
    private function newTagRow(
        TagSyncConnection $connection,
        TagSyncSettings $settings,
        TagSyncSnapshot $snapshot,
        TagGroupJoinMatcher $groups,
        array $entry,
        ?TagSyncChoice $choice,
    ): Result {
        [$key, $name, $titles] = [$entry['key'], $entry['name'], $entry['titles']];
        $skip = $snapshot->skips[UnicodeLower::lower($key)] ?? null;
        if ($skip !== null && $choice?->import !== true) {
            $reason = $skip === 'unlinked' ? TagSyncSkipReason::Unlinked : TagSyncSkipReason::Skipped;

            return Result::successWithObject(TagSyncPlanRow::skip($key, $name, $titles, $reason));
        }

        $filtered = self::filterSkip($settings, $key, $name, $titles);
        if ($filtered !== null && $choice?->import !== true) {
            return Result::successWithObject($filtered);
        }

        $kind = $settings->mode === TagSyncMode::Automatic || $choice?->import === true
            ? TagSyncRowKind::Import
            : TagSyncRowKind::Review;
        if ($choice?->tagId !== null) {
            $tag = $snapshot->names->tagById($choice->tagId);
            if ($tag === null || ($tag['archived'] && $tag['archive_kind'] !== 'remote_deleted')) {
                return Result::invalidArgumentFailure(
                    sprintf('The tag chosen for "%s" is gone or archived. Open the preview again.', LogText::name($name)),
                    LogLevel::Notice,
                );
            }
            $snapshot->names->markLinked($tag['id']);
            $resolution = TagNameResolution::chosen($tag['id'], $tag['label'], $tag['archived']);

            return Result::successWithObject(TagSyncPlanRow::landing($kind, $key, $name, $titles, $resolution, null, null, null, null, null));
        }

        $resolution = $this->resolver->resolve(
            $snapshot->names,
            $connection->connectionId,
            $connection->name,
            $name,
            $settings->linkSameNames,
            $settings->cleanSeparators,
            $settings->smartCase,
            $settings->keepShortUpper,
            $choice?->label,
        );
        if ($resolution->skipReason !== null) {
            return Result::successWithObject(
                TagSyncPlanRow::skip($key, $name, $titles, $resolution->skipReason, tagId: $resolution->tagId, tagLabel: $resolution->label),
            );
        }

        if ($resolution->resolution !== TagSyncResolution::Created) {
            return Result::successWithObject(TagSyncPlanRow::landing($kind, $key, $name, $titles, $resolution, null, null, null, null, null));
        }

        $seed = $connection->connectionId . ':' . $key;
        $group = $groups->groupFor($name, $titles);
        $matchedGroup = $group->isSuccess() ? $group->getValue() : null;

        return Result::successWithObject(TagSyncPlanRow::landing(
            $kind,
            $key,
            $name,
            $titles,
            $resolution,
            $settings->groupColors ? $matchedGroup?->color : ($settings->color ?? $this->appearance->color($settings->randomColors, $seed . ':color')),
            $settings->groupIcons ? $matchedGroup?->icon : ($settings->icon ?? $this->appearance->icon($settings->randomIcons, $seed . ':icon')),
            $matchedGroup?->id,
            $matchedGroup?->name,
            $group->isFailure() ? ReaderMessage::of($group) : null,
            $settings->groupColors,
            $settings->groupIcons,
            $settings->showInMediaPanel,
        ));
    }

    /**
     * The Skip row the connection's filters give a remote tag, or null when it syncs.
     *
     * Each filter is asked in order, so a filter that cannot be checked skips this remote tag
     * alone and names itself, rather than failing the plan.
     */
    private static function filterSkip(TagSyncSettings $settings, string $key, string $name, int $titles): ?TagSyncPlanRow
    {
        if ($settings->scope === TagSyncScope::All) {
            return null;
        }

        foreach ($settings->filters->filters() as $index => $filter) {
            $matched = $filter->matches($name, $titles);
            if ($matched->isFailure()) {
                return TagSyncPlanRow::skip($key, $name, $titles, TagSyncSkipReason::FilterFailed, $index + 1, $filter);
            }
            if ($matched->getValue()) {
                return $settings->scope === TagSyncScope::Except
                    ? TagSyncPlanRow::skip($key, $name, $titles, TagSyncSkipReason::Filter, $index + 1, $filter)
                    : null;
            }
        }

        return $settings->scope === TagSyncScope::Only
            ? TagSyncPlanRow::skip($key, $name, $titles, TagSyncSkipReason::NoFilterMatch)
            : null;
    }
}
