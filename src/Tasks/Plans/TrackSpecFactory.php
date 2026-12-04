<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagEdit;

/** Constructs immutable executable stream specifications. */
final class TrackSpecFactory
{
    /**
     * @param array<string, TrackFlagEdit> $flags
     */
    public static function create(
        int $sourceStreamOrder,
        ?string $uid,
        StreamKind $streamKind,
        ?string $languageEdit,
        TrackTitleEdit $titleEdit,
        array $flags,
    ): TrackSpec {
        return new TrackSpec(
            sourceStreamOrder: $sourceStreamOrder,
            uid              : $uid,
            streamKind       : $streamKind,
            languageEdit     : $languageEdit,
            titleEdit        : $titleEdit,
            flags            : $flags,
        );
    }
}
