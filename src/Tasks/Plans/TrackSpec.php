<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagEdit;

/**
 * One kept stream in the executable Edit Tracks plan, as a TrackEditPlan v2 stream
 * instruction.
 */
final readonly class TrackSpec
{
    public int $sourceStreamOrder;
    public ?string $uid;
    public StreamKind $streamKind;
    public ?string $languageEdit;
    public TrackTitleEdit $titleEdit;
    /** @var array<string, TrackFlagEdit> */
    public array $flags;

    /**
     * @param array<string, TrackFlagEdit> $flags
     */
    public function __construct(
        int $sourceStreamOrder,
        ?string $uid,
        StreamKind $streamKind,
        ?string $languageEdit,
        TrackTitleEdit $titleEdit,
        array $flags,
    ) {
        $this->sourceStreamOrder = $sourceStreamOrder;
        $this->uid = $uid;
        $this->streamKind = $streamKind;
        $this->languageEdit = $languageEdit;
        $this->titleEdit = $titleEdit;
        $this->flags = $flags;
    }

}
