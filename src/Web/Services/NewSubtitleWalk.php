<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\Web\Services\SubtitleManager\SubtitleTree;

/**
 * The New Subtitles rows Edit Subtitles walks through when Review opened it, in the order of its
 * tree, which Checked in the dialog's strip follows.
 *
 * Review loads the video of the row it was pressed on with every subtitle of that video, and a
 * Review of a selection loads the videos of every selected row, which the tree lists in the order
 * of the page, so Checked goes to the next subtitle of the list. Each subtitle of the tree that
 * waits on New Subtitles is a step of the walk, so the video's other new subtitles are steps too.
 * The walk starts at the row Review was pressed on, or at the first selected row in the tree's
 * order, and goes on in the tree's order, back round to the steps before the start, so Checked
 * moves on to the next subtitle that still waits and closes the dialog only when none is left.
 *
 * The dialog selects the subtitles Review named and only those, and the walk moves the preview, not
 * the selection, because the selection is the person's.
 *
 * A subtitle of the tree whose row is checked is not a step, because nothing is left to do for it,
 * and it is listed among the checked rows, whose tree rows the dialog labels Checked.
 *
 * A Review of a selection also names the selected rows the tree does not hold, such as a
 * subtitle file that is not on disk, so the strip says how many of them the dialog could not
 * show. A Review of one row opens on that row whether the tree holds it or not, so it names none.
 */
final readonly class NewSubtitleWalk
{
    /**
     * @param list<int> $ids The rows of the steps, the start first.
     * @param array<int, string> $sources The tree row of each step and of each checked row, by row id,
     *     as {@see \App\Web\Services\SubtitleManager\SubtitleTreeTrack::$id} names it.
     * @param list<int> $checked The rows of the tree's subtitles that are checked.
     * @param list<int> $missing The selected rows the tree does not hold, in the order the page sent them.
     */
    public function __construct(
        public array $ids,
        public array $sources,
        public array $checked,
        public array $missing = [],
    ) {}

    /**
     * The walk through the tree's subtitles that wait, starting at the first of `$asked` in the
     * tree's order, or at `$asked[0]` before them when the tree holds none of them that waits.
     *
     * @param list<NewSubtitleListing> $listings The rows of the tree's subtitles, in any order.
     * @param list<int> $asked The rows Review was pressed on, in the order the page lists them.
     */
    public static function of(SubtitleTree $tree, array $listings, array $asked): self
    {
        $byFile = [];
        $byKey = [];
        foreach ($listings as $listing) {
            if ($listing->ignoredAt !== null) {
                continue;
            }
            $key = $listing->sourceKey();
            if ($key !== null) {
                $byKey[$key] = $listing;
            } else {
                $byFile[$listing->mediaFileId] = $listing;
            }
        }

        $order = [];
        $sources = [];
        $checked = [];
        foreach ($tree->videos as $video) {
            foreach ($video->tracks as $track) {
                $listing = $track->external ? ($byFile[$track->subtitleFileId ?? 0] ?? null) : ($byKey[$track->key] ?? null);
                if ($listing === null || isset($sources[$listing->id])) {
                    continue;
                }
                $sources[$listing->id] = $track->id;
                if ($listing->isWaiting()) {
                    $order[] = $listing->id;
                } else {
                    $checked[] = $listing->id;
                }
            }
        }

        $missing = count($asked) > 1 ? array_values(array_filter($asked, static fn(int $id): bool => !isset($sources[$id]))) : [];
        $wanted = array_fill_keys($asked, true);
        $start = null;
        foreach ($order as $id) {
            if (isset($wanted[$id])) {
                $start = $id;
                break;
            }
        }
        $start ??= $asked[0] ?? null;
        if ($start === null) {
            return new self([], $sources, $checked, $missing);
        }
        $at = array_search($start, $order, true);
        $ids = $at === false
            ? [$start, ...$order]
            : [...array_slice($order, $at), ...array_slice($order, 0, $at)];

        return new self(array_values(array_unique($ids)), $sources, $checked, $missing);
    }

    /** The row the dialog opens on, or 0 when there is none. */
    public function start(): int
    {
        return $this->ids[0] ?? 0;
    }

    /**
     * The tree rows of the subtitles Review named, which the dialog opens with selected, so a step
     * acts on every one of them and on none of their videos' other subtitles: each row of a
     * Review of a selection, or the one row of a row's own Review. The start comes first, which
     * the preview opens on, and the rest follow in the order the page lists them. A named row the
     * tree does not hold, or one that is ignored, has no tree row and is left out.
     *
     * @param list<int> $asked The rows Review was pressed on, in the order the page lists them.
     * @return list<string>
     */
    public function selectedSources(array $asked): array
    {
        $selected = [];
        foreach ([$this->start(), ...$asked] as $id) {
            $source = $this->sources[$id] ?? '';
            if ($source !== '' && !in_array($source, $selected, true)) {
                $selected[] = $source;
            }
        }

        return $selected;
    }

    /** The tree row of the start, or empty when the tree does not hold it. */
    public function startSource(): string
    {
        return $this->sources[$this->start()] ?? '';
    }

    /**
     * The tree row of each step and checked row, by row id, as the dialog keeps it to move on.
     * Row ids start at 1, so the sources encode as a JSON object keyed by the row id.
     *
     * @return array{steps: list<int>, sources: array<int, string>, checked: list<string>}
     */
    public function forDialog(): array
    {
        return [
            'steps' => $this->ids,
            'sources' => $this->sources,
            'checked' => array_values(array_filter(array_map(fn(int $id): string => $this->sources[$id] ?? '', $this->checked), static fn(string $source): bool => $source !== '')),
        ];
    }
}
