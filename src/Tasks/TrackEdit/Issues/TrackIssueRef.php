<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackSnapshot;

/** Identifies a source track independently of its displayed output position. */
final readonly class TrackIssueRef
{
    public function __construct(public ?string $uid, public StreamKind $kind, public int $order) {}

    public static function fromSnapshot(TrackSnapshot $track): self
    {
        return new self($track->uid, $track->streamKind, $track->streamOrder);
    }

    public function identity(): string
    {
        return $this->kind->value . ':' . ($this->uid !== null && $this->uid !== '' ? 'uid:' . $this->uid : 'order:' . $this->order);
    }

    /** @return array{uid:?string,stream_kind:string,source_stream_order:int} */
    public function toArray(): array
    {
        return ['uid' => $this->uid, 'stream_kind' => $this->kind->value, 'source_stream_order' => $this->order];
    }
}
