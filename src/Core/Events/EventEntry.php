<?php

declare(strict_types=1);

namespace App\Core\Events;

use App\Core\Utils\RowCast;

/**
 * One row of the `runtime.events` table, and the struct the buffer holds.
 *
 * `lastAt` equals `createdAt` until the row is coalesced. `repeatCount` counts the
 * occurrences the row stands for.
 */
final readonly class EventEntry
{
    /**
     * Hex groups joined by at least two colons, standing apart from any word and ending on a
     * group or on `::`, as an IPv6 address is written. A colon after it is the sentence's.
     */
    private const string IPV6_ADDRESS = '/(?<![\w:])[0-9a-f]{0,4}(?::[0-9a-f]{0,4}){2,7}(?<!(?<!:):)(?!\w)(?!:[0-9a-f])/i';

    public function __construct(
        public string $createdAt,
        public string $lastAt,
        public string $level,
        public string $type,
        public string $message,
        public ?string $origin,
        public string $sourceTag,
        public int $pid,
        public ?int $jobId,
        public int $repeatCount = 1,
        public ?int $id = null,
        /**
         * @var list<string> The keys of the cause chains this entry stands for, which an outer
         *      line names to fold this entry into its own. They live only in the process.
         */
        public array $chainKeys = [],
        /**
         * @var list<int> The stored rows this entry takes the place of, which its causes' lines
         *      made before a flush, so the flush turns them into this entry rather than adding it.
         */
        public array $replacesRows = [],
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $id = RowCast::int($row['id'] ?? 0);
        $createdAt = RowCast::string($row['created_at'] ?? '');
        $repeatCount = RowCast::int($row['repeat_count'] ?? 1);

        return new self(
            createdAt: $createdAt,
            lastAt: RowCast::string($row['last_at'] ?? $createdAt),
            level: RowCast::string($row['level'] ?? ''),
            type: RowCast::string($row['kind'] ?? ''),
            message: RowCast::string($row['message'] ?? ''),
            origin: RowCast::nullableString($row['origin'] ?? null),
            sourceTag: RowCast::string($row['source_tag'] ?? ''),
            pid: RowCast::int($row['pid'] ?? 0),
            jobId: RowCast::nullableInt($row['job_id'] ?? null),
            repeatCount: $repeatCount > 0 ? $repeatCount : 1,
            id: $id > 0 ? $id : null,
        );
    }

    /**
     * This entry standing for one more occurrence, the latest at `$lastAt`, which carries the
     * chain keys and replaced rows of `$repeat`, so an outer line can still fold that occurrence.
     */
    public function repeated(string $lastAt, ?self $repeat = null): self
    {
        return new self(
            createdAt: $this->createdAt,
            lastAt: max($this->lastAt, $lastAt),
            level: $this->level,
            type: $this->type,
            message: $this->message,
            origin: $this->origin,
            sourceTag: $this->sourceTag,
            pid: $this->pid,
            jobId: $this->jobId,
            repeatCount: $this->repeatCount + 1,
            id: $this->id,
            chainKeys: array_values(array_unique([...$this->chainKeys, ...($repeat->chainKeys ?? [])])),
            replacesRows: array_values(array_unique([...$this->replacesRows, ...($repeat->replacesRows ?? [])])),
        );
    }

    /**
     * This entry with one occurrence fewer, the one an outer line folded into its own row, and
     * without the keys `$folded` names. It is null when this entry stood for that occurrence alone.
     *
     * @param list<string> $folded
     */
    public function withoutOccurrence(array $folded): ?self
    {
        if ($this->repeatCount <= 1) {
            return null;
        }

        return new self(
            createdAt: $this->createdAt,
            lastAt: $this->lastAt,
            level: $this->level,
            type: $this->type,
            message: $this->message,
            origin: $this->origin,
            sourceTag: $this->sourceTag,
            pid: $this->pid,
            jobId: $this->jobId,
            repeatCount: $this->repeatCount - 1,
            id: $this->id,
            chainKeys: array_values(array_diff($this->chainKeys, $folded)),
            replacesRows: $this->replacesRows,
        );
    }

    /**
     * This entry in the place of the entries and stored rows of its cause chain: it keeps the
     * earliest time among them and replaces their rows beside its own. It answers only to its own
     * key, never to its causes', because another fault can carry one of the same causes, as each
     * file's failure carries the one failure a run kept, and that fault's row must not take the
     * place of this one.
     *
     * @param list<self> $causes
     * @param list<int> $rows
     */
    public function folding(array $causes, array $rows): self
    {
        $createdAt = $this->createdAt;
        foreach ($causes as $cause) {
            $createdAt = min($createdAt, $cause->createdAt);
            $rows = [...$rows, ...$cause->replacesRows];
        }

        return new self(
            createdAt: $createdAt,
            lastAt: max($this->lastAt, $createdAt),
            level: $this->level,
            type: $this->type,
            message: $this->message,
            origin: $this->origin,
            sourceTag: $this->sourceTag,
            pid: $this->pid,
            jobId: $this->jobId,
            repeatCount: $this->repeatCount,
            id: $this->id,
            chainKeys: $this->chainKeys,
            replacesRows: array_values(array_unique([...$this->replacesRows, ...$rows])),
        );
    }

    /** The typed vocabulary case, or null for a row written by an older vocabulary. */
    public function eventType(): ?EventType
    {
        return EventType::tryFrom($this->type);
    }

    /**
     * What makes two occurrences the same thing, for coalescing.
     *
     * For a curated event the key is the sentence itself. "Converted 3 subtitles." and
     * "Converted 9 subtitles." are two things that happened, and a failed sign-in from .9 is
     * not one from .99.
     *
     * A health row is a condition, and its message is a rendered log line whose numbers are
     * jitter. On a Windows 10 host, 101 rows carried 39 distinct messages and 13 distinct
     * conditions, because `Connection timed out after 502 milliseconds` differs from the
     * same failure at 513 ms. Digits take no part in a health row's identity, and the row
     * displays the message it was first written with.
     *
     * An IPv6 address is a number written in hex, so it takes no part either, as an IPv4
     * address's digits do not. Otherwise one host rotating through its /64 writes a row per
     * address.
     */
    public function matchKey(): string
    {
        $type = $this->eventType();
        if ($type !== EventType::Warning && $type !== EventType::Error) {
            return $this->message;
        }

        $withoutIpv6 = (string) preg_replace(self::IPV6_ADDRESS, '#', $this->message);

        return (string) preg_replace('/\d+/', '#', $withoutIpv6);
    }
}
