<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Says what a run unlocks of one series or movie on one server.
 *
 * A kept lock whose text changed since was set again by a person or another app, because a locked
 * text does not change by itself. It stays, and the app forgets it.
 */
class UnlockPlanner
{
    public function __construct(
        private readonly FieldLockRepository $records,
    ) {}

    /**
     * @param list<string> $showIds
     * @param list<LockTarget> $targets The chosen files, which an undo does not ask about.
     * @return Result<UnlockPlan>
     */
    public function plan(LockServer $server, array $showIds, array $targets, UnlockOptions $options): Result
    {
        $records = [];
        foreach ($showIds as $showId) {
            $of = $this->records->ofShow($server->connectionId, $server->id, $showId, $options->undoOf);
            if ($of->isFailure()) {
                return $of;
            }
            array_push($records, ...$of->getValue());
        }
        // A lock of another server at this address is not one of this server's, and stays kept for it.
        $elsewhere = $this->records->elsewhere($server->connectionId, $server->id, $showIds, $options->undoOf);
        if ($elsewhere->isFailure()) {
            return $elsewhere;
        }
        $plan = $options->undoOf !== null ? $this->ofRecords($server, $records, 0) : $this->ofChosen($server, $records, $targets, $options);

        return $plan->isFailure() || $elsewhere->getValue() === 0 ? $plan : Result::successWithObject($plan->getValue()->withElsewhere($elsewhere->getValue()), '', LogLevel::Debug);
    }

    /**
     * @param list<FieldLock> $records
     * @param list<LockTarget> $targets
     * @return Result<UnlockPlan>
     */
    private function ofChosen(LockServer $server, array $records, array $targets, UnlockOptions $options): Result
    {

        $read = $server->items(array_values(array_unique(array_map(static fn(LockTarget $target): string => $target->remoteId, $targets))));
        if ($read->isFailure()) {
            return $read;
        }
        $chosen = [];
        foreach ($targets as $target) {
            $item = $read->getValue()[$target->remoteId] ?? null;
            if ($item !== null && $item->kind->isOfAFile() && $server->holds($item, $target->path)) {
                $chosen[$item->remoteId] = $item;
            }
        }

        return $options->keepOthers ? $this->ofOurs($server, $records, $chosen, $options) : $this->ofAll($server, $records, $chosen, $options);
    }

    /**
     * The app's own locks of the chosen episodes or movie, and, when the seasons and the series are to
     * be unlocked too, those of a season or the series once no episode of the series keeps one.
     *
     * @param list<FieldLock> $records
     * @param array<array-key, LockItem> $chosen
     * @return Result<UnlockPlan>
     */
    private function ofOurs(LockServer $server, array $records, array $chosen, UnlockOptions $options): Result
    {
        $ours = [];
        $kept = [];
        $parents = [];
        foreach ($records as $record) {
            if (!in_array($record->field, $options->fields, true)) {
                continue;
            }
            if (!$record->kind->isOfAFile()) {
                if ($options->parents) {
                    $parents[] = $record;
                }
            } elseif (isset($chosen[$record->remoteId])) {
                $ours[$record->remoteId . ' ' . $record->field->value] = $record;
            } else {
                $kept[$record->showId . ' ' . $record->field->value] = true;
            }
        }
        $others = 0;
        foreach ($chosen as $item) {
            foreach ($options->fields as $field) {
                $others += $item->isLocked($field) && !isset($ours[$item->remoteId . ' ' . $field->value]) ? 1 : 0;
            }
        }
        $free = array_filter($parents, static fn(FieldLock $record): bool => !isset($kept[$record->showId . ' ' . $record->field->value]));

        return $this->ofRecords($server, [...array_values($ours), ...array_values($free)], $others);
    }

    /**
     * Every lock of the chosen episodes or movie, and, when the seasons and the series are to be
     * unlocked too, those of a series and its seasons when every episode the server has of it is chosen.
     *
     * @param list<FieldLock> $records
     * @param array<array-key, LockItem> $chosen
     * @return Result<UnlockPlan>
     */
    private function ofAll(LockServer $server, array $records, array $chosen, UnlockOptions $options): Result
    {
        $parentIds = [];
        $perShow = [];
        foreach ($options->parents ? array_filter($chosen, static fn(LockItem $item): bool => $item->kind === LockItemKind::Episode) : [] as $item) {
            $parentIds[$item->seasonId] = true;
            $parentIds[$item->showId] = true;
            $perShow[$item->showId] = ($perShow[$item->showId] ?? 0) + 1;
        }
        unset($parentIds['']);
        $read = $server->items(array_map(strval(...), array_keys($parentIds)));
        if ($read->isFailure()) {
            return $read;
        }
        $whole = [];
        foreach ($read->getValue() as $item) {
            if ($item->kind === LockItemKind::Show && $item->episodes > 0 && $item->episodes === ($perShow[$item->showId] ?? 0)) {
                $whole[$item->showId] = true;
            }
        }
        $items = [...array_values($chosen), ...array_values(array_filter($read->getValue(), static fn(LockItem $item): bool => isset($whole[$item->showId])))];
        $locks = [];
        $open = [];
        foreach ($items as $item) {
            $fields = array_values(array_filter($options->fields, $item->isLocked(...)));
            if ($fields !== []) {
                $locks[] = new PlannedLock($item, $fields);
            }
            foreach ($options->fields as $field) {
                $open[$item->remoteId . ' ' . $field->value] = !$item->isLocked($field);
            }
        }

        return Result::successWithObject(new UnlockPlan(
            $locks,
            array_values(array_filter($records, static fn(FieldLock $record): bool => $open[$record->remoteId . ' ' . $record->field->value] ?? false)),
            0,
            0,
            $records,
        ), '', LogLevel::Debug);
    }

    /**
     * @param list<FieldLock> $records
     * @return Result<UnlockPlan>
     */
    private function ofRecords(LockServer $server, array $records, int $others): Result
    {
        $read = $server->items(array_values(array_unique(array_map(static fn(FieldLock $record): string => $record->remoteId, $records))));
        if ($read->isFailure()) {
            return $read;
        }
        $fields = [];
        $stale = [];
        $theirs = 0;
        foreach ($records as $record) {
            $item = $read->getValue()[$record->remoteId] ?? null;
            if ($item === null || !$item->isLocked($record->field)) {
                $stale[] = $record;
            } elseif (!$record->holds($item)) {
                $stale[] = $record;
                $theirs++;
            } else {
                $fields[$record->remoteId][] = $record->field;
            }
        }
        $locks = [];
        foreach ($fields as $remoteId => $of) {
            $locks[] = new PlannedLock($read->getValue()[$remoteId], $of);
        }

        return Result::successWithObject(new UnlockPlan($locks, $stale, $theirs, $others, $records), '', LogLevel::Debug);
    }
}
