<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

/** What a run would lock of one series or movie on one server, and what it leaves. */
final readonly class LockPlan
{
    /**
     * @param list<PlannedLock> $locks
     * @param array<string, int> $already Fields that are locked already, by field.
     * @param array<string, int> $empty Fields that show nothing, by field.
     * @param list<array{text: string, title: string}> $another Episodes the server shows as another one.
     * @param list<array{text: string, title: string}> $unmatched Episodes the server matched to nothing.
     * @param bool $anotherWork Whether the server matched the series to another work.
     * @param int $changed Files whose item is not the one the last sync read.
     * @param int $unseen Items the dry run did not show, or showed otherwise.
     * @param list<string> $showIds The series, or the movies, the locks are of.
     * @param int $unmatchedMovies Movies the server matched to nothing, which are skipped.
     */
    public function __construct(
        public array $locks,
        public array $already,
        public array $empty,
        public array $another,
        public array $unmatched,
        public bool $anotherWork,
        public int $changed,
        public int $unseen,
        public array $showIds,
        public int $unmatchedMovies = 0,
    ) {}

    /** @return array<string, int> the fields it locks, by field */
    public function counts(): array
    {
        return self::countsOf($this->locks);
    }

    /**
     * How many items of each kind the locks are of.
     *
     * @param list<PlannedLock> $locks
     * @return array<string, int>
     */
    public static function itemsOf(array $locks): array
    {
        $items = [];
        foreach ($locks as $lock) {
            $items[$lock->item->kind->value] = ($items[$lock->item->kind->value] ?? 0) + 1;
        }

        return $items;
    }

    /**
     * @param list<PlannedLock> $locks
     * @return array<string, int>
     */
    public static function countsOf(array $locks): array
    {
        $counts = [];
        foreach ($locks as $lock) {
            foreach ($lock->fields as $field) {
                $counts[$field->value] = ($counts[$field->value] ?? 0) + 1;
            }
        }

        return $counts;
    }
}
