<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/** What happened when a media manager sent its test message to an address. */
enum MediaManagerWebhookReach: string
{
    /** The address answered the test as this app answers it. */
    case Reached = 'reached';

    /** Something answered at the address, but not as this app answers the test. */
    case Refused = 'refused';

    /** Nothing answered at the address, from where the media manager runs. */
    case NoAnswer = 'no_answer';
}
