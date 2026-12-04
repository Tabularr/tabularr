<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Library\TitleTags\Sync\TagNameSmartCaseConverter;
use App\Library\TitleTags\Sync\TagRemoteDeleteOutcome;
use App\Library\TitleTags\Sync\TagSyncChoices;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Library\TitleTags\Sync\TagSyncPlan;
use App\Library\TitleTags\Sync\TagSyncPlanRow;
use App\Library\TitleTags\Sync\TagSyncResolution;
use App\Library\TitleTags\Sync\TagSyncRowKind;
use App\Library\TitleTags\Sync\TagSyncSettings;
use App\Library\TitleTags\Sync\TagSyncSkipReason;

/**
 * Turns a connection's sync plan into what the sync settings and preview dialogs show: the
 * summary under the filters, the name preview, and the preview's rows with the actions each
 * one offers.
 *
 * @phpstan-type PreviewRow array{
 *     key: string, formKey: string, name: string, titles: int, show: string,
 *     tag: array{label: string, color: ?string, icon: ?string}|null,
 *     pills: list<array{text: string, tone: string}>, note: string, noteFilter: array{field: string, operator: string, value: string|int}|null,
 *     actions: list<string>, linkTagId: ?int, currentLabel: string,
 *     chosenLabel: ?string, chosenLink: ?int, chosenImport: bool
 * }
 */
final readonly class TagSyncDialogPresenter
{
    /** The preview's list filters, in the order the segmented control shows them. */
    public const array SHOWS = ['all' => 'All', 'new' => 'New', 'linked' => 'Linked', 'skipped' => 'Skipped', 'changed' => 'Changed'];

    public function __construct(private TagNameSmartCaseConverter $smartCaseConverter) {}

    /**
     * The sentences under the filters: what a sync imports now, and why the rest is skipped.
     *
     * `$catalogCount` is every remote tag the connection holds and `$linkCount` the links it
     * has now, which keep syncing in every mode. `$catalogLinkCount` is the links whose tag the
     * catalog holds, which the "linked already" count names, because a link whose tag number the
     * app no longer has, or whose tag is still to be made, is not one of the app's tags. Left
     * out, every link counts.
     *
     * @return array{lead: string, skipped: string, skippedCount: int}
     */
    public function summary(TagSyncPlan $plan, int $catalogCount, int $linkCount, ?int $catalogLinkCount = null): array
    {
        $counts = $plan->counts();
        $incoming = $counts['created'] + $counts['linked'];
        $linked = $catalogLinkCount ?? $linkCount;
        $noun = [ConnectionTypeCatalog::tagNoun($plan->connection->type), ConnectionTypeCatalog::tagNoun($plan->connection->type, 2)];

        $lead = match ($plan->settings->mode) {
            TagSyncMode::Automatic => $linked === 0
                ? sprintf('Imports %s of %s.', CountFormatter::format($incoming), CountFormatter::withNoun($catalogCount, $noun[0], $noun[1]))
                : sprintf(
                    'Imports %s, and %s of %s %s linked already.',
                    CountFormatter::withNoun($incoming, 'new ' . $noun[0], 'new ' . $noun[1]),
                    CountFormatter::format($linked),
                    CountFormatter::withNoun($catalogCount, $noun[0], $noun[1]),
                    $linked === 1 ? 'is' : 'are',
                ),
            TagSyncMode::Review => $linked === 0
                ? sprintf('Lists %s of %s for review.', CountFormatter::format($counts['review']), CountFormatter::withNoun($catalogCount, $noun[0], $noun[1]))
                : sprintf(
                    'Lists %s for review, and %s of %s %s linked already.',
                    CountFormatter::withNoun($counts['review'], 'new ' . $noun[0], 'new ' . $noun[1]),
                    CountFormatter::format($linked),
                    CountFormatter::withNoun($catalogCount, $noun[0], $noun[1]),
                    $linked === 1 ? 'is' : 'are',
                ),
            TagSyncMode::Off => $linkCount === 0
                ? 'Off imports nothing.'
                : sprintf('Off imports nothing new, and the %s linked keep syncing.', CountFormatter::withNoun($linkCount, $noun[0], $noun[1])),
        };

        $reasons = [];
        foreach ($plan->rowsOf(TagSyncRowKind::Skip) as $row) {
            $reason = $row->skipReason ?? TagSyncSkipReason::Skipped;
            $reasons[$reason->value] = ($reasons[$reason->value] ?? 0) + 1;
        }
        $parts = [];
        foreach ($reasons as $reason => $n) {
            $were = $n === 1 ? 'was' : 'were';
            $parts[] = match (TagSyncSkipReason::from($reason)) {
                TagSyncSkipReason::Filter => sprintf('%s', CountFormatter::withNoun($n, 'matches a filter', 'match a filter')),
                TagSyncSkipReason::NoFilterMatch => sprintf('%s', CountFormatter::withNoun($n, 'matches no filter', 'match no filter')),
                TagSyncSkipReason::FilterFailed => sprintf('%s could not be checked by a filter', CountFormatter::format($n)),
                TagSyncSkipReason::Unlinked => sprintf('%s %s unlinked by you', CountFormatter::format($n), $were),
                TagSyncSkipReason::Skipped => sprintf('%s %s skipped in review', CountFormatter::format($n), $were),
                TagSyncSkipReason::ArchivedHere => sprintf('%s archived here', CountFormatter::withNoun($n, 'is', 'are')),
                TagSyncSkipReason::InvalidName => sprintf('%s no tag name', CountFormatter::withNoun($n, 'makes', 'make')),
            };
        }

        return ['lead' => $lead, 'skipped' => self::sentence($parts), 'skippedCount' => $counts['skipped']];
    }

    /**
     * Up to `$limit` remote names with the label each would get under `$settings`. Names the
     * cleanup options change come first, most titles first, so the preview shows what the
     * switches do.
     *
     * @param list<array{name: string, titles: int}> $names most titles first
     * @return list<array{name: string, label: string}>
     */
    public function nameSamples(array $names, TagSyncSettings $settings, int $limit = 3): array
    {
        $changed = [];
        $plain = [];
        foreach ($names as $entry) {
            $name = $entry['name'];
            if (trim($name) === '') {
                continue;
            }
            $full = $this->smartCaseConverter->convert($name, true, true, true);
            if ($full !== $name) {
                $changed[] = $name;
            } else {
                $plain[] = $name;
            }
        }
        $picked = array_slice(array_merge($changed, $plain), 0, $limit);

        return array_map(fn(string $name): array => [
            'name' => $name,
            'label' => trim($this->smartCaseConverter->convert($name, $settings->cleanSeparators, $settings->smartCase, $settings->keepShortUpper)),
        ], $picked);
    }

    /**
     * The first import that joins a tag another connection links under the same name, which
     * the dialog shows beside Link Same-Named Tags.
     *
     * @return array{name: string, connection: string, tagId: int}|null
     */
    public function sameNameExample(TagSyncPlan $plan): ?array
    {
        foreach ($plan->rows as $row) {
            $resolution = $row->resolution;
            if ($resolution?->resolution === TagSyncResolution::LinkedName && $row->tagId !== null) {
                return ['name' => $row->remoteName, 'connection' => (string) $resolution->linkedConnectionName, 'tagId' => $row->tagId];
            }
        }

        return null;
    }

    /**
     * The count of each list filter over every row of the plan.
     *
     * @return array<string, int>
     */
    public function showCounts(TagSyncPlan $plan): array
    {
        $counts = array_fill_keys(array_keys(self::SHOWS), 0);
        foreach ($plan->rows as $row) {
            $counts['all']++;
            $counts[self::showOf($row)]++;
        }

        return $counts;
    }

    /**
     * The preview's rows for one list filter and search, most titles first.
     *
     * An importing plan offers Rename, Link and Import choices. A tag unlinked by the user
     * also offers Import in Review mode. A row with a choice offers Undo.
     *
     * @param array<int, array{label: string, color: ?string, icon: ?string}> $tags the tags the rows land on, by id
     * @return list<PreviewRow>
     */
    public function rows(TagSyncPlan $plan, TagSyncChoices $choices, array $tags, string $show, string $search): array
    {
        $app = ConnectionTypeCatalog::label($plan->connection->type);
        $imports = $plan->settings->mode === TagSyncMode::Automatic;
        $needle = mb_strtolower(trim($search));
        $rows = [];
        foreach ($plan->rows as $row) {
            if ($show !== 'all' && self::showOf($row) !== $show) {
                continue;
            }
            $label = $row->tagLabel ?? '';
            if ($needle !== '' && !str_contains(mb_strtolower($row->remoteName), $needle) && !str_contains(mb_strtolower($label), $needle)) {
                continue;
            }
            $rows[] = $this->row($row, $choices, $tags, $app, $imports);
        }
        usort($rows, static fn(array $a, array $b): int => [$b['titles'], mb_strtolower($a['name'])] <=> [$a['titles'], mb_strtolower($b['name'])]);

        return $rows;
    }

    /** A switch that posts 0 when off, because an unchecked box posts nothing. */
    public static function toggleHtml(string $name, bool $on, string $labelId): string
    {
        return ToggleSwitch::html(
            $on,
            ['name' => $name, 'value' => '1', 'aria-labelledby' => $labelId],
            hidden: ['name' => $name, 'value' => '0'],
        );
    }

    /**
     * The attributes of a preview button that posts the preview back with more values and
     * redraws it in `$target`.
     *
     * @param array<string, string> $values
     */
    public static function postBackAttributes(string $url, string $target, array $values): string
    {
        return 'hx-post="' . ViewEscape::escape($url) . '" hx-vals="' . ViewEscape::jsonAttribute($values) . '"'
            . ' hx-target="' . ViewEscape::escape($target) . '" hx-swap="innerHTML"';
    }

    /**
     * @param array<int, array{label: string, color: ?string, icon: ?string}> $tags
     * @return PreviewRow
     */
    private function row(TagSyncPlanRow $row, TagSyncChoices $choices, array $tags, string $app, bool $imports): array
    {
        $choice = $choices->for($row->remoteKey);
        $resolution = $row->resolution;
        $pills = [];
        $note = '';
        $noteFilter = null;
        $actions = [];
        $tag = null;
        if ($row->tagId !== null) {
            $tag = $tags[$row->tagId] ?? ['label' => (string) $row->tagLabel, 'color' => null, 'icon' => null];
        } elseif ($row->tagLabel !== null && $row->kind !== TagSyncRowKind::Skip) {
            $tag = ['label' => $row->tagLabel, 'color' => $row->color, 'icon' => $row->icon];
        }

        switch ($row->kind) {
            case TagSyncRowKind::Import:
            case TagSyncRowKind::Review:
                $pills = self::landingPills($row, $choice !== null && $choice->label !== null, $choice?->import === true);
                if ($row->groupName !== null) {
                    $note = 'Joins ' . $row->groupName;
                } elseif ($row->groupError !== null) {
                    $note = 'No group: ' . $row->groupError;
                }
                if ($imports && $resolution?->resolution === TagSyncResolution::Created && $choice?->label === null) {
                    $actions[] = 'rename';
                    if ($resolution->nameTaken && $resolution->takenByTagId !== null) {
                        $actions[] = 'link';
                    }
                }
                break;
            case TagSyncRowKind::Skip:
                $tag = null;
                $note = self::skipNote($row);
                $noteFilter = in_array($row->skipReason, [TagSyncSkipReason::Filter, TagSyncSkipReason::FilterFailed], true)
                    ? $row->filter?->toArray()
                    : null;
                if (($imports && in_array($row->skipReason, [TagSyncSkipReason::Filter, TagSyncSkipReason::NoFilterMatch, TagSyncSkipReason::FilterFailed], true))
                    || $row->skipReason === TagSyncSkipReason::Unlinked) {
                    $actions[] = 'import';
                }
                break;
            case TagSyncRowKind::Rename:
                $pills[] = ['text' => 'Renamed in ' . $app, 'tone' => 'muted'];
                $note = 'Was ' . (string) $row->previousName;
                break;
            case TagSyncRowKind::RemoteDeleted:
                $pills[] = ['text' => 'Deleted in ' . $app, 'tone' => 'warn'];
                $note = self::deleteNote($row->deleteOutcome);
                break;
        }
        if ($choice !== null) {
            $actions[] = 'undo';
        }

        return [
            'key' => $row->remoteKey,
            'formKey' => TagSyncChoices::formKey($row->remoteKey),
            'name' => $row->remoteName,
            'titles' => $row->titles,
            'show' => self::showOf($row),
            'tag' => $tag,
            'pills' => $pills,
            'note' => $note,
            'noteFilter' => $noteFilter,
            'actions' => $actions,
            'linkTagId' => $resolution?->takenByTagId,
            'currentLabel' => (string) $row->tagLabel,
            'chosenLabel' => $choice?->label,
            'chosenLink' => $choice?->tagId,
            'chosenImport' => $choice?->import === true,
        ];
    }

    /** @return list<array{text: string, tone: string}> */
    private static function landingPills(TagSyncPlanRow $row, bool $renamed, bool $imported): array
    {
        $resolution = $row->resolution;
        $pills = [];
        $pills[] = match ($resolution?->resolution) {
            TagSyncResolution::Created => $row->kind === TagSyncRowKind::Review
                ? ['text' => 'For review', 'tone' => 'accent']
                : ['text' => 'New', 'tone' => 'accent'],
            TagSyncResolution::LinkedName => ['text' => 'Linked in ' . (string) $resolution->linkedConnectionName, 'tone' => ''],
            TagSyncResolution::FormerLink => ['text' => 'Earlier tag of ' . (string) $resolution->linkedConnectionName, 'tone' => ''],
            TagSyncResolution::Label => ['text' => 'Same name here', 'tone' => ''],
            TagSyncResolution::Chosen => ['text' => 'Linked by you', 'tone' => 'accent'],
            null => ['text' => 'New', 'tone' => 'accent'],
        };
        if ($resolution?->nameTaken === true) {
            $pills[] = ['text' => 'Name taken', 'tone' => 'warn'];
        }
        if ($resolution?->restoresTag === true) {
            $pills[] = ['text' => 'Restored', 'tone' => ''];
        }
        if ($renamed) {
            $pills[] = ['text' => 'Renamed by you', 'tone' => ''];
        }
        if ($imported) {
            $pills[] = ['text' => 'Imported by you', 'tone' => ''];
        }
        if ($resolution?->resolution === TagSyncResolution::Created && !$row->showInMediaPanel) {
            $pills[] = ['text' => 'Hidden in panel', 'tone' => 'muted'];
        }

        return $pills;
    }

    /** Why a remote tag is skipped. A filter's words follow it, from `noteFilter`. */
    private static function skipNote(TagSyncPlanRow $row): string
    {
        return match ($row->skipReason) {
            TagSyncSkipReason::Filter => 'Skipped by filter ' . (int) $row->filterNumber,
            TagSyncSkipReason::NoFilterMatch => 'Matches no filter',
            TagSyncSkipReason::FilterFailed => 'Filter ' . (int) $row->filterNumber . ' could not be checked',
            TagSyncSkipReason::Unlinked => 'Unlinked by you',
            TagSyncSkipReason::Skipped => 'Skipped in review',
            TagSyncSkipReason::ArchivedHere => sprintf('%s is archived here', (string) $row->tagLabel),
            TagSyncSkipReason::InvalidName, null => 'The name makes no tag label',
        };
    }

    private static function deleteNote(?TagRemoteDeleteOutcome $outcome): string
    {
        return match ($outcome) {
            TagRemoteDeleteOutcome::Archive => 'The tag is archived.',
            TagRemoteDeleteOutcome::Keep, null => 'The tag stays.',
            TagRemoteDeleteOutcome::Delete => 'The tag is deleted.',
            TagRemoteDeleteOutcome::HeldByLink => 'Another link keeps the tag.',
            TagRemoteDeleteOutcome::ArchiveInsteadOfDelete => 'The tag is archived, because something else still uses it.',
        };
    }

    private static function showOf(TagSyncPlanRow $row): string
    {
        return match ($row->kind) {
            TagSyncRowKind::Import, TagSyncRowKind::Review => $row->resolution?->resolution === TagSyncResolution::Created ? 'new' : 'linked',
            TagSyncRowKind::Skip => 'skipped',
            TagSyncRowKind::Rename, TagSyncRowKind::RemoteDeleted => 'changed',
        };
    }


    /** @param list<string> $parts */
    private static function sentence(array $parts): string
    {
        if ($parts === []) {
            return '';
        }

        return ucfirst(ListWords::joined($parts)) . '.';
    }
}
