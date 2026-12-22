<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Core\Utils\Cast;

/** What a restore did about one account's state of one item. */
final readonly class WatchRestoreLine
{
    /**
     * Why a mark the server was given is not told as kept or as not kept: the run was canceled while
     * it waited for the server to show the mark, which the server may still take.
     */
    public const string NOT_SEEN_YET = 'The run was canceled before the server showed it.';

    /**
     * @param string $accountId The account's id, which tells two accounts of one name apart.
     * @param WatchRestoreAction|null $action Null when the item was not found.
     * @param string $problem Why it was not found or not written, '' when it was.
     * @param WatchState|null $want What the item is to be, null when it was not found.
     * @param string $libraryId The server's id of the library of the item written, '' when none was.
     * @param string $stateKey What the server keeps the item's state under, '' when no item was found.
     * @param bool $written Whether the mark was written to the server and the server answered the write.
     */
    public function __construct(
        public string $accountId,
        public string $account,
        public string $label,
        public WatchState $saved,
        public ?WatchState $now,
        public ?WatchRestoreAction $action,
        public string $problem = '',
        public ?WatchState $want = null,
        public string $libraryId = '',
        public string $stateKey = '',
        public bool $written = false,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'      => $this->accountId,
            'account' => $this->account,
            'label'   => $this->label,
            'saved'   => $this->saved->toArray(),
            'now'     => $this->now?->toArray(),
            'want'    => $this->want?->toArray(),
            'action'  => $this->action?->value,
            'problem' => $this->problem,
            'written' => $this->written,
        ];
    }

    /** @param array<array-key, mixed> $row */
    public static function fromArray(array $row): self
    {
        $saved = $row['saved'] ?? null;
        $now = $row['now'] ?? null;
        $want = $row['want'] ?? null;

        return new self(
            Cast::toString($row['id'] ?? ''),
            Cast::toString($row['account'] ?? ''),
            Cast::toString($row['label'] ?? ''),
            WatchState::fromArray(is_array($saved) ? $saved : []),
            is_array($now) ? WatchState::fromArray($now) : null,
            WatchRestoreAction::tryFrom(Cast::toString($row['action'] ?? '')),
            Cast::toString($row['problem'] ?? ''),
            is_array($want) ? WatchState::fromArray($want) : null,
            written: Cast::toBool($row['written'] ?? false),
        );
    }
}
