<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/** How far Get Recent Changes from Managers and Servers has read one connection, a `runtime.connection_change_cursors` row. */
final readonly class ConnectionChangeCursor
{
    /**
     * The key of `$state` that counts the runs in a row whose read ran out of time while the
     * answer arrived. Get Recent Changes keeps it there and takes it out before an adapter sees
     * the state, so no adapter reads or answers it.
     */
    public const string TIMED_OUT_READS = 'tabularr_timed_out_reads';

    /**
     * The key of the stored state that holds `$taken`, as a JSON object of each key and its stamp.
     * It is stored with the adapter's state because the row has no column of its own for it, and
     * {@see fromRow()} takes it out, so no adapter reads or answers it.
     */
    public const string TAKEN_IN_PARTS = 'tabularr_taken_in_parts';

    /**
     * The key of `$state` that holds the moment a read in parts may move `$since` to at most,
     * because a library that an earlier part walked was changed again after the walk began and
     * those changes were left to the next read. Get Recent Changes keeps it there until the read
     * finishes and takes it out before an adapter sees the state, so no adapter reads or answers it.
     */
    public const string WALKED_THROUGH = 'tabularr_walked_through';

    /**
     * @param int $since the newest change taken in, as Unix seconds in the service's clock
     * @param list<string> $seen the keys of the changes taken in inside the overlap before `$since`
     * @param array<string, string> $state what the adapter keeps between reads
     * @param array<string, int|null> $taken the key and stamp of each change that the parts of a
     *        read that is not finished took in, within the overlap before the newest of them, which
     *        the finished read counts as seen and moves the cursor past, because its last part
     *        holds only some of them
     */
    public function __construct(
        public int $since,
        public array $seen = [],
        public array $state = [],
        public array $taken = [],
    ) {}

    /** The runs in a row whose read ran out of time while the answer arrived. */
    public function timedOutReads(): int
    {
        return max(0, (int) ($this->state[self::TIMED_OUT_READS] ?? 0));
    }

    /** The same cursor with its count of timed-out reads set, where 0 takes the count out. */
    public function withTimedOutReads(int $count): self
    {
        $state = $this->state;
        unset($state[self::TIMED_OUT_READS]);
        if ($count > 0) {
            $state[self::TIMED_OUT_READS] = (string) $count;
        }

        return new self($this->since, $this->seen, $state, $this->taken);
    }

    /**
     * The moment {@see WALKED_THROUGH} holds, or null when no part of the read left a change to
     * the next read.
     */
    public function walkedThrough(): ?int
    {
        $moment = $this->state[self::WALKED_THROUGH] ?? '';

        return ctype_digit($moment) ? (int) $moment : null;
    }

    /** The same cursor with {@see WALKED_THROUGH} set to `$moment`, where null takes it out. */
    public function withWalkedThrough(?int $moment): self
    {
        $state = $this->state;
        unset($state[self::WALKED_THROUGH]);
        if ($moment !== null) {
            $state[self::WALKED_THROUGH] = (string) $moment;
        }

        return new self($this->since, $this->seen, $state, $this->taken);
    }

    /**
     * The state a row stores: the adapter's state, and `$taken` under {@see TAKEN_IN_PARTS}
     * while a read is not finished, or null when `$taken` cannot be encoded.
     *
     * @return array<string, string>|null
     */
    public function storedState(): ?array
    {
        $state = $this->state;
        unset($state[self::TAKEN_IN_PARTS]);
        if ($this->taken !== []) {
            $taken = Json::encodeValue((object) $this->taken);
            if ($taken === null) {
                return null;
            }
            $state[self::TAKEN_IN_PARTS] = $taken;
        }

        return $state;
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $seen = [];
        foreach (RowCast::jsonToMap($row['seen_json'] ?? null, $problem) as $key) {
            if (is_string($key) && $key !== '') {
                $seen[] = $key;
            }
        }
        $state = [];
        foreach (RowCast::jsonToMap($row['state_json'] ?? null, $problem) as $name => $value) {
            if (is_string($value) || is_int($value)) {
                $state[(string) $name] = (string) $value;
            }
        }
        $taken = [];
        foreach (RowCast::jsonToMap($state[self::TAKEN_IN_PARTS] ?? null, $problem) as $key => $stamp) {
            if ($key !== '' && (is_int($stamp) || $stamp === null)) {
                $taken[(string) $key] = $stamp;
            }
        }
        unset($state[self::TAKEN_IN_PARTS]);

        return new self(RowCast::int($row['since'] ?? null), $seen, $state, $taken);
    }
}
