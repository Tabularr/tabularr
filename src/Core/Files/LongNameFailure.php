<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Why a name could not be written, carried as a Result's failure reason.
 *
 * {@see LongNamePolicy} sets it, and the batch processor reads it anywhere in a failure's
 * cause chain to skip the file with the refusal rather than count it as an error.
 */
enum LongNameFailure
{
    /** The summary a skipped file shows. */
    public const string SUMMARY = 'The new name is too long';

    /** The name does not fit the limits of the mode in effect. */
    case Refused;
}
