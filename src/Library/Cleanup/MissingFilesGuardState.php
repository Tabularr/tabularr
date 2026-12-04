<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;

/**
 * What {@see MissingFilesGuard} remembers about recent scans, stored as one JSON setting in the
 * main database beside the rows it describes, so a restart and a restore keep the two in step.
 *
 * Every row a scan marks missing carries the reason `missing`. The rows a person's scan marked
 * are the few, so their `deleted_at` values are listed here, and every other recent row is an
 * automatic scan's. Entries older than the guard's window are dropped when it is written, and a
 * refused scan stays until a later scan reads its folders.
 */
final readonly class MissingFilesGuardState
{
    /**
     * @param list<string> $personMarks The `deleted_at` of the rows each person's scan marked.
     * @param list<MissingFilesConfirmation> $confirmations What person's scans read while a refusal stood.
     * @param string $refusedAt When the standing refusal was first recorded, or empty.
     * @param int $refusedFiles The most missing files a scan was refused over since.
     * @param bool $reported Whether the standing refusal over earlier scans was warned about.
     * @param list<MissingFilesRefusal> $refusals The refused scans no later scan settled, oldest first.
     */
    public function __construct(
        public array $personMarks = [],
        public array $confirmations = [],
        public string $refusedAt = '',
        public int $refusedFiles = 0,
        public bool $reported = false,
        public array $refusals = [],
    ) {}

    /** @param array<mixed> $stored */
    public static function fromStored(array $stored): self
    {
        $confirmations = [];
        foreach (is_array($stored['confirmations'] ?? null) ? $stored['confirmations'] : [] as $confirmation) {
            if (is_array($confirmation)) {
                $confirmations[] = MissingFilesConfirmation::fromStored($confirmation);
            }
        }
        $marks = is_array($stored['person_marks'] ?? null) ? $stored['person_marks'] : [];
        $refusals = [];
        foreach (is_array($stored['refusals'] ?? null) ? $stored['refusals'] : [] as $refusal) {
            if (is_array($refusal)) {
                $refusals[] = MissingFilesRefusal::fromStored($refusal);
            }
        }

        return new self(
            array_values(array_map(static fn(mixed $at): string => Cast::toString($at), $marks)),
            $confirmations,
            Cast::toString($stored['refused_at'] ?? ''),
            Cast::toInt($stored['refused_files'] ?? 0),
            Cast::toBool($stored['reported'] ?? false),
            $refusals,
        );
    }

    /** @return array<string, mixed> */
    public function toStored(): array
    {
        return [
            'person_marks' => $this->personMarks,
            'confirmations' => array_map(static fn(MissingFilesConfirmation $read): array => $read->toStored(), $this->confirmations),
            'refused_at' => $this->refusedAt,
            'refused_files' => $this->refusedFiles,
            'reported' => $this->reported,
            'refusals' => array_map(static fn(MissingFilesRefusal $refusal): array => $refusal->toStored(), $this->refusals),
        ];
    }

    /** This state without what happened outside the window, which no longer counts. */
    public function within(string $since, string $until): self
    {
        $counts = static fn(string $at): bool => $at >= $since && $at <= $until;
        $kept = new self(
            array_values(array_filter($this->personMarks, $counts)),
            array_values(array_filter($this->confirmations, static fn(MissingFilesConfirmation $read): bool => $counts($read->at))),
            $this->refusedAt,
            $this->refusedFiles,
            $this->reported,
            $this->refusals,
        );

        return $counts($this->refusedAt) ? $kept : $kept->withoutRefusal();
    }

    public function refusalStands(): bool
    {
        return $this->refusedAt !== '';
    }

    /** A person's scan that marks `$files` at `$at`, which a standing refusal no longer holds back. */
    public function withPersonMark(string $at, int $files): self
    {
        return clone($this, [
            'personMarks' => [...$this->personMarks, $at],
            'refusedFiles' => max(0, $this->refusedFiles - $files),
        ]);
    }

    /**
     * A person's scan of every library settles the refusal. One that left a folder out settles
     * what it read, and the refusal stands for the rest.
     */
    public function withConfirmation(MissingFilesConfirmation $read): self
    {
        $confirmed = clone($this, ['confirmations' => array_slice([
            ...array_filter($this->confirmations, static fn(MissingFilesConfirmation $earlier): bool => !$read->replaces($earlier)),
            $read,
        ], -SettingsRegistry::BULK_DELETE_GUARD_CONFIRMATIONS)]);

        return $read->readEveryLibrary() ? $confirmed->withoutRefusal() : $confirmed;
    }

    /** A refused scan of `$files`. `$report` says it is stopped by the scans before it, which is warned about once. */
    public function withRefusal(string $at, int $files, bool $report): self
    {
        return clone($this, [
            'refusedAt' => $this->refusedAt !== '' ? $this->refusedAt : $at,
            'refusedFiles' => max($this->refusedFiles, $files),
            'reported' => $this->reported || $report,
        ]);
    }

    /**
     * A refused scan to report until a later scan settles it. It stands in for the earlier ones
     * whose folders it read. Past the cap, the oldest two become one.
     */
    public function withRefusedScan(MissingFilesRefusal $refusal): self
    {
        $last = array_last($this->refusals);
        if ($last !== null && $refusal->repeats($last)) {
            return $this;
        }
        $refusals = [...$this->settledBy(new MissingFilesConfirmation($refusal->at, $refusal->paths))->refusals, $refusal];
        if (count($refusals) > SettingsRegistry::BULK_DELETE_GUARD_REFUSALS) {
            $refusals = [$refusals[1]->overEveryLibrary(), ...array_slice($refusals, 2)];
        }

        return clone($this, ['refusals' => $refusals]);
    }

    /** The refused scans left to report after a scan that was not refused read `$read`. */
    public function settledBy(MissingFilesConfirmation $read): self
    {
        $left = array_map(static fn(MissingFilesRefusal $refusal): ?MissingFilesRefusal => $refusal->after($read), $this->refusals);

        return clone($this, ['refusals' => array_values(array_filter($left))]);
    }

    public function withoutRefusal(): self
    {
        return clone($this, ['refusedAt' => '', 'refusedFiles' => 0, 'reported' => false]);
    }

    /** Whether a row marked missing at `$deletedAt` is one an automatic scan marked and no person confirmed. */
    public function counts(string $deletedAt, string $path): bool
    {
        if (in_array($deletedAt, $this->personMarks, true)) {
            return false;
        }
        foreach ($this->confirmations as $confirmation) {
            if ($confirmation->confirms($deletedAt, $path)) {
                return false;
            }
        }

        return true;
    }
}
