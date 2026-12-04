<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

/**
 * What the allowance says of one request to the provider's address: whether it is answered, and
 * whether a refusal is kept for the Recent Requests list.
 */
enum PlexProviderAdmission
{
    /** The request took one off the allowance and is answered. */
    case Admitted;

    /** The allowance is used up, and this refusal is one of the first of its minute, which are kept. */
    case RefusedAndKept;

    /**
     * The allowance is used up or could not be counted, and the refusal is not kept, because a
     * caller that asks without end would otherwise make the app write a row for each request.
     */
    case Refused;

    public function isAdmitted(): bool
    {
        return $this === self::Admitted;
    }
}
