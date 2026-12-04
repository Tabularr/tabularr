<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * Sets locks on a server, or takes them away, and keeps which are the app's.
 *
 * A lock is kept before the server is asked, and forgotten after the server shows it gone, so a run
 * that is killed in between leaves a lock too many in the app's record and never one too few. Each
 * request is preceded by a look at its items, because a refresh or a person may have changed one
 * since the plan was read, and followed by one, because the answer does not say what was taken.
 */
class LockWriter
{
    public function __construct(
        private readonly FieldLockRepository $records,
        private readonly LockServers $servers,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @param list<PlannedLock> $locks */
    public function lock(LockServer $server, array $locks, ?int $jobId): LockWrite
    {
        $done = [];
        $items = [];
        $changed = 0;
        $withdrawn = '';
        $failure = null;
        foreach (self::requests($locks) as $request) {
            $withdrawn = $this->servers->withdrawn($server);
            $look = $withdrawn !== '' ? null : $this->asPlanned($server, $request, false);
            if ($look === null || $look->isFailure()) {
                $failure = $look;
                break;
            }
            foreach (self::requests($look->getValue()) as $part) {
                $write = $this->lockPart($server, $part, $jobId);
                $done = self::add($done, $write->done);
                $items += $write->items;
                $changed += $write->changed;
                $failure ??= $write->failure;
            }
            if ($failure !== null) {
                break;
            }
        }

        return new LockWrite($done, array_sum(LockPlan::countsOf($locks)) - array_sum($done), $withdrawn, $failure, $changed, $items);
    }

    /**
     * @param list<PlannedLock> $locks
     * @param list<FieldLock> $records The kept locks of the series, of which those that are unlocked go.
     */
    public function unlock(LockServer $server, array $locks, array $records): LockWrite
    {
        $kept = [];
        foreach ($records as $record) {
            $kept[$record->key()] = $record;
        }
        $done = [];
        $items = [];
        $withdrawn = '';
        $failure = null;
        foreach (self::requests($locks) as $request) {
            $withdrawn = $this->servers->withdrawn($server);
            $look = $withdrawn !== '' ? null : $this->asPlanned($server, $request, true);
            if ($look === null || $look->isFailure()) {
                $failure = $look;
                break;
            }
            foreach (self::requests($look->getValue()) as $part) {
                $write = $this->unlockPart($server, $part, $kept);
                $done = self::add($done, $write->done);
                $items += $write->items;
                $failure ??= $write->failure;
            }
            if ($failure !== null) {
                break;
            }
        }

        return new LockWrite($done, array_sum(LockPlan::countsOf($locks)) - array_sum($done), $withdrawn, $failure, items: $items);
    }

    /** @param non-empty-list<PlannedLock> $part */
    private function lockPart(LockServer $server, array $part, ?int $jobId): LockWrite
    {
        $begun = $this->records->keep(self::records($server, $part, $jobId))->log($this->resultHandler, __METHOD__);
        if ($begun->isFailure()) {
            return new LockWrite([], 0, '', $begun);
        }
        $set = self::send($server, $part, true)->log($this->resultHandler, __METHOD__);
        $now = $server->items(self::ids($part))->log($this->resultHandler, __METHOD__);
        if ($now->isFailure()) {
            // What the server took is not known, so every lock that was asked for stays kept.
            return new LockWrite([], 0, '', $set->isFailure() ? $set : $now);
        }
        $done = [];
        $items = [];
        $changed = 0;
        $taken = [];
        $notTaken = [];
        $emptied = [];
        foreach ($part as $lock) {
            $item = $now->getValue()[$lock->item->remoteId] ?? null;
            foreach ($lock->fields as $field) {
                if ($item === null || !$item->isLocked($field)) {
                    $notTaken[] = new PlannedLock($lock->item, [$field]);
                } elseif (trim($item->text($field)) === '') {
                    $emptied[] = new PlannedLock($item, [$field]);
                } else {
                    $taken[] = new PlannedLock($item, [$field]);
                    $done[$field->value] = ($done[$field->value] ?? 0) + 1;
                    $items[$item->remoteId] = $item->kind->value;
                    $changed += $item->textHash($field) === $lock->item->textHash($field) ? 0 : 1;
                }
            }
        }
        $opened = $this->open($server, $emptied);
        // Kept again, because an Unlock that looked before the server was asked may have forgotten
        // them. A server that did not answer may still take the rest, so those stay kept.
        $kept = $this->records->keep(self::records($server, $taken, $jobId))->log($this->resultHandler, __METHOD__);
        $forgotten = $this->records->forget(self::records($server, [...($set->isFailure() ? [] : $notTaken), ...($opened === null ? $emptied : [])], $jobId))->log($this->resultHandler, __METHOD__);

        $failure = match (true) {
            $set->isFailure()       => $set,
            $opened !== null        => $opened,
            $kept->isFailure()      => $kept,
            $forgotten->isFailure() => $forgotten,
            default                 => null,
        };

        return new LockWrite($done, 0, '', $failure, $changed, $items);
    }

    /**
     * Unlocks fields whose text went empty as they were locked.
     *
     * @param list<PlannedLock> $locks
     * @return Result<null>|null why it could not, null where it did
     */
    private function open(LockServer $server, array $locks): ?Result
    {
        foreach (self::requests($locks) as $request) {
            $set = self::send($server, $request, false)->log($this->resultHandler, __METHOD__);
            if ($set->isFailure()) {
                return $set;
            }
        }

        return null;
    }

    /**
     * @param non-empty-list<PlannedLock> $part
     * @param array<string, FieldLock> $kept
     */
    private function unlockPart(LockServer $server, array $part, array $kept): LockWrite
    {
        $set = self::send($server, $part, false)->log($this->resultHandler, __METHOD__);
        $now = $server->items(self::ids($part))->log($this->resultHandler, __METHOD__);
        if ($now->isFailure()) {
            return new LockWrite([], 0, '', $set->isFailure() ? $set : $now);
        }
        $done = [];
        $items = [];
        $gone = [];
        foreach ($part as $lock) {
            $item = $now->getValue()[$lock->item->remoteId] ?? null;
            foreach ($lock->fields as $field) {
                if ($item !== null && $item->isLocked($field)) {
                    continue;
                }
                $done[$field->value] = ($done[$field->value] ?? 0) + 1;
                $items[$lock->item->remoteId] = $lock->item->kind->value;
                $record = $kept[$lock->item->remoteId . ' ' . $field->value] ?? null;
                if ($record !== null) {
                    $gone[] = $record;
                }
            }
        }
        $forgotten = $this->records->forget($gone)->log($this->resultHandler, __METHOD__);

        return new LockWrite($done, 0, '', $set->isFailure() ? $set : ($forgotten->isFailure() ? $forgotten : null), items: $items);
    }

    /**
     * What of a request is still as it was planned, right before it is sent.
     *
     * @param non-empty-list<PlannedLock> $request
     * @param bool $locked Whether the fields are to be locked now.
     * @return Result<list<PlannedLock>>
     */
    private function asPlanned(LockServer $server, array $request, bool $locked): Result
    {
        $now = $server->items(self::ids($request))->log($this->resultHandler, __METHOD__);
        if ($now->isFailure()) {
            return $now;
        }
        $still = [];
        foreach ($request as $lock) {
            $item = $now->getValue()[$lock->item->remoteId] ?? null;
            $fields = $item === null || $item->guid !== $lock->item->guid ? [] : array_values(array_filter(
                $lock->fields,
                static fn(LockField $field): bool => $item->isLocked($field) === $locked && $item->textHash($field) === $lock->item->textHash($field),
            ));
            if ($item !== null && $fields !== []) {
                $still[] = new PlannedLock($item, $fields);
            }
        }

        return Result::successWithArray($still, '', LogLevel::Debug);
    }

    /**
     * @param array<string, int> $counts
     * @param array<string, int> $more
     * @return array<string, int>
     */
    private static function add(array $counts, array $more): array
    {
        foreach ($more as $field => $count) {
            $counts[$field] = ($counts[$field] ?? 0) + $count;
        }

        return $counts;
    }

    /**
     * The requests these need. One request names items of one library, kind, and set of fields.
     *
     * @param list<PlannedLock> $locks
     * @return list<non-empty-list<PlannedLock>>
     */
    private static function requests(array $locks): array
    {
        $groups = [];
        foreach ($locks as $lock) {
            $fields = implode(',', array_map(static fn(LockField $field): string => $field->value, $lock->fields));
            $groups[$lock->item->libraryId . ' ' . $lock->item->kind->value . ' ' . $fields][] = $lock;
        }
        $requests = [];
        foreach ($groups as $group) {
            array_push($requests, ...array_chunk($group, SettingsRegistry::METADATA_LOCK_BATCH_SIZE));
        }

        return $requests;
    }

    /**
     * @param non-empty-list<PlannedLock> $request
     * @return Result<null>
     */
    private static function send(LockServer $server, array $request, bool $locked): Result
    {
        return $server->set(
            $request[0]->item->libraryId,
            $request[0]->item->kind,
            array_map(static fn(PlannedLock $lock): string => $lock->item->remoteId, $request),
            $request[0]->fields,
            $locked,
        );
    }

    /**
     * @param list<PlannedLock> $locks
     * @return list<FieldLock>
     */
    private static function records(LockServer $server, array $locks, ?int $jobId): array
    {
        $records = [];
        foreach ($locks as $lock) {
            foreach ($lock->fields as $field) {
                $records[] = new FieldLock($server->connectionId, $server->id, $lock->item->showId, $lock->item->remoteId, $lock->item->kind, $field, $lock->item->textHash($field), $jobId);
            }
        }

        return $records;
    }

    /**
     * @param list<PlannedLock> $locks
     * @return list<string>
     */
    private static function ids(array $locks): array
    {
        return array_map(static fn(PlannedLock $lock): string => $lock->item->remoteId, $locks);
    }
}
