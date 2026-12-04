<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use Closure;

/**
 * One kind of result of a search, titles or people, read only as far as the list needs it.
 *
 * Each stage finds candidates, the better ones first, and a later stage runs once the earlier
 * ones are used up. A candidate's row is read when it is taken, a slice at a time, because a row
 * costs a page each and a list shows fifty of the thousands a short prefix matches.
 */
final class GeneralSearchFamily
{
    /** @var list<GeneralSearchCandidate> */
    private array $queue = [];

    /** @var array<int, true> */
    private array $seen = [];

    /** @var list<array<string, mixed>> rows read and not yet taken */
    private array $ready = [];

    private int $stage = 0;

    private bool $stopped = false;

    /**
     * @param list<Closure(): Result<list<GeneralSearchCandidate>>> $stages
     * @param Closure(non-empty-list<GeneralSearchCandidate>): Result<list<array<string, mixed>>> $rows
     *        the rows of the candidates that qualify, in their order
     * @param int<1, max> $slice how many rows one statement reads while reading is slow
     * @param bool $always whether the deadline leaves it alone
     */
    public function __construct(
        private readonly array   $stages,
        private readonly Closure $rows,
        private readonly int     $slice,
        private readonly bool    $always = false,
    ) {}

    /** Whether no candidate is left. */
    public function exhausted(): bool
    {
        return $this->ready === [] && $this->queue === [] && $this->stage >= count($this->stages);
    }

    /** Whether the deadline passed before every row asked for was read. */
    public function stopped(): bool
    {
        return $this->stopped;
    }

    /**
     * The next rows, at most $count.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function take(int $count, SearchDeadline $deadline): Result
    {
        $slice = $this->slice;
        while (count($this->ready) < $count && ($this->queue !== [] || $this->stage < count($this->stages))) {
            if (!$this->always && $deadline->passed()) {
                $this->stopped = true;
                break;
            }
            if ($this->queue === []) {
                $found = ($this->stages[$this->stage++])();
                if ($found->isFailure()) {
                    return Result::databaseFailure($found->getMessage());
                }
                foreach ($found->getValue() as $candidate) {
                    if (!isset($this->seen[$candidate->id])) {
                        $this->seen[$candidate->id] = true;
                        $this->queue[] = $candidate;
                    }
                }
                continue;
            }
            $candidates = array_splice($this->queue, 0, $slice > $this->slice ? $slice : min($slice, $count - count($this->ready)));
            if ($candidates === []) {
                break;
            }
            $startedAt = $deadline->now();
            $read = ($this->rows)($candidates);
            if ($read->isFailure()) {
                return Result::databaseFailure($read->getMessage());
            }
            $this->ready = [...$this->ready, ...$read->getValue()];
            // Rows that come from memory are read in longer slices, since one statement for a few
            // candidates is mostly the statement when many of them do not qualify.
            $isFast = $deadline->now() - $startedAt < SettingsRegistry::GENERAL_SEARCH_SLOW_SLICE_SECONDS / 4;
            $slice = $isFast ? min($slice * 4, SettingsRegistry::GENERAL_SEARCH_FAST_SLICE) : $this->slice;
        }

        return Result::successWithArray(array_splice($this->ready, 0, $count), 'Rows taken.', LogLevel::Debug);
    }
}
