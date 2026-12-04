<?php

declare(strict_types=1);

namespace App\Web\Services\FolderEvents;

use App\Config\SettingsRegistry;
use App\Core\Utils\PathNormalizer;
use App\Library\Extensions\FileTypeService;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Restore\FileRestoreService;
use App\Tasks\Batch\Results\MetadataChangeKind;
use App\Web\Repositories\EpisodeFileKey;

/**
 * Turns a title's file rows and its change log into events, with one event for a file that
 * moved, was renamed, or was replaced rather than a removal and an arrival.
 *
 * The change log names both rows of a task's change. A scan records a move as an ended row and
 * a new row of the same content made at the same second, and a file that changed as a new row
 * at the same path made at the same second. A row that went missing was replaced when a later
 * row of the same file appears within the window the folder chart uses.
 */
final class FolderEventTimeline
{
    /** @var array<int, true> rows an event already says the end of */
    private array $ended = [];

    /** @var array<int, true> rows an event already says the start of */
    private array $started = [];

    /** @var list<FolderEvent> */
    private array $events = [];

    /** @var array<int, FolderFile> */
    private readonly array $files;

    /** @var array<string, list<FolderFile>> */
    private readonly array $byPath;

    /** @var array<int, list<FolderFile>> */
    private readonly array $byItem;

    /** @var array<string, list<FolderFile>> */
    private readonly array $byContent;

    /**
     * @param list<FolderFile> $titleFiles every row of the title
     * @param list<FolderFile> $others rows of other titles a change names, or that moved in or out
     */
    private function __construct(private readonly array $titleFiles, array $others, private readonly bool $isMovie)
    {
        $files = [];
        $byContent = [];
        foreach ([...$titleFiles, ...$others] as $file) {
            $files[$file->id] = $file;
            if ($file->edgeHash !== null) {
                $byContent[$file->size . ':' . $file->edgeHash][] = $file;
            }
        }
        $byPath = [];
        $byItem = [];
        foreach ($titleFiles as $file) {
            $byPath[$file->path][] = $file;
            $byItem[$file->itemId][] = $file;
        }
        $this->files = $files;
        $this->byContent = $byContent;
        $this->byPath = $byPath;
        $this->byItem = $byItem;
    }

    /**
     * @param list<FolderFile> $titleFiles every row of the title
     * @param list<FolderFile> $others rows of other titles a change names, or that moved in or out
     * @param list<FolderFileChange> $changes
     * @return list<FolderEvent> in no order
     */
    public static function events(array $titleFiles, array $others, array $changes, bool $isMovie): array
    {
        $timeline = new self($titleFiles, $others, $isMovie);
        $timeline->readChanges($changes);
        $timeline->readEndedRows();
        $timeline->readFoundRows();

        return $timeline->events;
    }

    /** @param list<FolderFileChange> $changes */
    private function readChanges(array $changes): void
    {
        // A run that tagged a file also records that it evaluated it, which says nothing more.
        $described = [];
        foreach ($changes as $change) {
            if (MetadataChangeKind::tryFrom($change->kind) !== null) {
                $described[$change->fileId . ':' . ($change->jobId ?? 0)] = true;
            }
        }

        foreach ($changes as $change) {
            $old = $this->files[$change->fileId] ?? null;
            if ($old === null) {
                continue;
            }
            $new = $change->newFileId !== null && $change->newFileId !== $old->id ? ($this->files[$change->newFileId] ?? null) : null;
            // That Tabularr placed the file, and which parts a split made, are provenance, which
            // the run's own row already tells.
            if ($change->kind === MediaFileEventRepository::KIND_ADDED || $change->kind === MediaFileEventRepository::KIND_SPLIT) {
                continue;
            }
            if ($change->kind === FileRestoreService::EVENT_RESTORED) {
                $this->readRestore($change, $old, $new);
            } elseif (MetadataChangeKind::tryFrom($change->kind) === MetadataChangeKind::MediaManagerTagAdded) {
                $this->add(FolderEventKind::Tagged, $change, $old, null);
            } elseif (MetadataChangeKind::tryFrom($change->kind) !== null) {
                $this->add(FolderEventKind::Task, $change, $old, null);
            } elseif ($new !== null) {
                $this->ended[$old->id] = true;
                $this->started[$new->id] = true;
                $this->add(match ($old->reason) {
                    DeleteReason::MOVED => FolderEventKind::Moved,
                    DeleteReason::RENAMED => FolderEventKind::Renamed,
                    default => FolderEventKind::Task,
                }, $change, $old, $new);
            } elseif (!isset($described[$change->fileId . ':' . ($change->jobId ?? 0)])) {
                $this->readChangeInPlace($change, $old);
            }
        }
    }

    /** The event names the row that was replaced first, and alone when nothing was. */
    private function readRestore(FolderFileChange $change, FolderFile $superseded, ?FolderFile $restored): void
    {
        if ($restored === null) {
            $this->add(FolderEventKind::Restored, $change, null, $superseded);

            return;
        }
        $this->ended[$superseded->id] = true;
        $this->add(FolderEventKind::Restored, $change, $superseded, $restored);
    }

    /** A task that made no new row either ended the file's row or changed it where it stands. */
    private function readChangeInPlace(FolderFileChange $change, FolderFile $file): void
    {
        $kind = match ($file->reason) {
            DeleteReason::TRASHED, DeleteReason::FOLDER_TRASHED => FolderEventKind::Trashed,
            DeleteReason::CONSUMED => FolderEventKind::Consumed,
            default => FolderEventKind::Task,
        };
        $endsHere = $kind !== FolderEventKind::Task && !isset($this->ended[$file->id]) && $file->endedAt !== null
            && abs($file->endedAt - $change->at) <= SettingsRegistry::FOLDER_EVENTS_SCAN_GAP_SECONDS;
        if ($endsHere) {
            $this->ended[$file->id] = true;
        }
        $this->add($endsHere ? $kind : FolderEventKind::Task, $change, $file, null);
    }

    private function readEndedRows(): void
    {
        $ended = array_values(array_filter($this->titleFiles, fn(FolderFile $file): bool => $file->endedAt !== null && !isset($this->ended[$file->id])));
        usort($ended, static fn(FolderFile $a, FolderFile $b): int => [$a->endedAt, $a->id] <=> [$b->endedAt, $b->id]);
        foreach ($ended as $file) {
            $this->readEndedRow($file, (int) $file->endedAt);
        }
    }

    private function readEndedRow(FolderFile $file, int $at): void
    {
        // A second row for one live path is bookkeeping, and the file itself did nothing.
        if ($file->reason === DeleteReason::DUPLICATE_LIVE_PATH) {
            return;
        }
        $samePath = $this->first($this->byPath[$file->path] ?? [], static fn(FolderFile $new): bool => $new->id > $file->id && $new->foundAt === $at);
        if ($samePath !== null) {
            $this->pair(FolderEventKind::Changed, $at, $file, $samePath);

            return;
        }
        $isRelocated = in_array($file->reason, [DeleteReason::MOVED, DeleteReason::RENAMED], true);
        $sameContent = $file->edgeHash === null ? null : $this->closest(
            $this->byContent[$file->size . ':' . $file->edgeHash] ?? [],
            $file,
            $at,
            SettingsRegistry::FOLDER_EVENTS_SCAN_GAP_SECONDS,
        );
        if ($isRelocated || ($file->reason === DeleteReason::MISSING && $sameContent !== null && $sameContent->itemId === $file->itemId)) {
            $kind = $sameContent !== null
                ? (PathNormalizer::sameFolder($file->path, $sameContent->path) ? FolderEventKind::Renamed : FolderEventKind::Moved)
                : ($file->reason === DeleteReason::RENAMED ? FolderEventKind::Renamed : FolderEventKind::Moved);
            $this->pair($kind, $at, $file, $sameContent);

            return;
        }
        if (in_array($file->reason, [DeleteReason::TRASHED, DeleteReason::FOLDER_TRASHED], true)) {
            $this->pair(FolderEventKind::Trashed, $at, $file, null);

            return;
        }
        if ($file->reason === DeleteReason::CONSUMED) {
            $this->pair(FolderEventKind::Consumed, $at, $file, null);

            return;
        }

        $replacement = $this->replacementOf($file, $at);
        if ($replacement !== null) {
            $this->pair(FolderEventKind::Replaced, max($at, $replacement->foundAt), $file, $replacement);

            return;
        }
        match ($file->reason) {
            DeleteReason::MISSING => $this->pair(FolderEventKind::Missing, $at, $file, null),
            DeleteReason::CHANGED => $this->pair(FolderEventKind::Changed, $at, $file, null),
            default => $this->events[] = new FolderEvent(FolderEventKind::Removed, $at, $file, null, reason: $file->reason),
        };
    }

    /**
     * The later version that took a file's place: a row of the same item and file type, found
     * later than the file was, closest to its end and inside the replacement window. An item
     * that spans a title's episodes also needs the same episode in the file's name.
     */
    private function replacementOf(FolderFile $file, int $at): ?FolderFile
    {
        if (!in_array($file->reason, [DeleteReason::MISSING, DeleteReason::CHANGED, DeleteReason::PROCESSED, DeleteReason::UPLOAD_REPLACED, DeleteReason::MEDIA_MANAGER_UPGRADED], true)) {
            return null;
        }
        $slot = $this->slot($file);
        $candidates = array_filter(
            $this->byItem[$file->itemId] ?? [],
            fn(FolderFile $new): bool => $new->foundAt > $file->foundAt && $this->slot($new) === $slot,
        );

        return $this->closest(array_values($candidates), $file, $at, SettingsRegistry::FOLDER_HISTORY_REPLACEMENT_WINDOW_SECONDS);
    }

    /** What two versions of one file share. A sidecar keeps its language and type, as in `en.srt`. */
    private function slot(FolderFile $file): string
    {
        $isPrimary = $file->extension === '' || FileTypeService::isPrimaryMediaExtension($file->extension);
        $type = $isPrimary ? $file->category() : implode('.', array_slice(explode('.', strtolower($file->filename)), -2));
        $oneFilePerItem = in_array($file->itemKind, ['entry', 'dedicated'], true) || ($this->isMovie && $isPrimary);

        return $type . '|' . ($oneFilePerItem ? '' : EpisodeFileKey::of($file->filename));
    }

    /** Whatever was found and no event explains: new files, and files back at a path that had one. */
    private function readFoundRows(): void
    {
        foreach ($this->titleFiles as $file) {
            if (isset($this->started[$file->id])) {
                continue;
            }
            $movedIn = $file->edgeHash === null ? null : $this->first(
                $this->byContent[$file->size . ':' . $file->edgeHash] ?? [],
                fn(FolderFile $old): bool => $old->endedAt === $file->foundAt && !isset($this->ended[$old->id])
                    && in_array($old->reason, [DeleteReason::MOVED, DeleteReason::RENAMED], true),
                free: false,
            );
            if ($movedIn !== null) {
                $this->pair(FolderEventKind::Moved, $file->foundAt, $movedIn, $file);

                continue;
            }
            $before = $this->first(
                $this->byPath[$file->path] ?? [],
                static fn(FolderFile $old): bool => $old->id < $file->id && $old->endedAt !== null && $old->endedAt <= $file->foundAt && $old->reason === DeleteReason::MISSING,
                free: false,
            );
            $this->events[] = new FolderEvent($before !== null ? FolderEventKind::Returned : FolderEventKind::Found, $file->foundAt, null, $file);
        }
    }

    private function add(FolderEventKind $kind, FolderFileChange $change, ?FolderFile $old, ?FolderFile $new): void
    {
        $this->events[] = new FolderEvent($kind, $change->at, $old, $new, $change->jobId, $change->taskKey, $change->detail);
    }

    private function pair(FolderEventKind $kind, int $at, FolderFile $old, ?FolderFile $new): void
    {
        $this->ended[$old->id] = true;
        if ($new !== null) {
            $this->started[$new->id] = true;
        }
        $this->events[] = new FolderEvent($kind, $at, $old, $new);
    }

    /**
     * The later row whose find is closest to an end, which no event has used yet.
     *
     * @param list<FolderFile> $candidates
     */
    private function closest(array $candidates, FolderFile $file, int $at, int $window): ?FolderFile
    {
        $closest = null;
        foreach ($candidates as $new) {
            $gap = abs($new->foundAt - $at);
            if ($new->id > $file->id && !isset($this->started[$new->id]) && $gap <= $window && ($closest === null || $gap < abs($closest->foundAt - $at))) {
                $closest = $new;
            }
        }

        return $closest;
    }

    /**
     * @param list<FolderFile> $candidates
     * @param \Closure(FolderFile): bool $matches
     */
    private function first(array $candidates, \Closure $matches, bool $free = true): ?FolderFile
    {
        foreach ($candidates as $candidate) {
            if ((!$free || !isset($this->started[$candidate->id])) && $matches($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
