<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

use App\MetadataProvider\MetadataProviderFailure;

/**
 * How a metadata provider pass ended, as `runtime.metadataprovider_passes.outcome_kind` stores it.
 *
 * A pass that ran to its end is {@see Finished}. The other cases are the
 * {@see MetadataProviderFailure} reasons that end a pass early.
 */
enum MetadataProviderPassOutcome: string
{
    case Finished = 'finished';

    case RateLimited = 'rate_limited';

    case KeyRefused = 'key_refused';

    case Unreachable = 'unreachable';

    /** The outcome of a pass that `$endedBy` ended, or that ran to its end when null. */
    public static function fromEndedBy(?MetadataProviderFailure $endedBy): self
    {
        return match ($endedBy) {
            null                                 => self::Finished,
            MetadataProviderFailure::RateLimited => self::RateLimited,
            MetadataProviderFailure::KeyRefused  => self::KeyRefused,
            default                              => self::Unreachable,
        };
    }
}
