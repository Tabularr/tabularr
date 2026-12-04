<?php

declare(strict_types=1);

namespace App\Tasks\Triggers;

/** What a request to a trigger led to, stored in `runtime.trigger_receipts.outcome`. */
enum TriggerOutcome: string
{
    /** A task run was created, started at once or after a wait, and the receipt names it. */
    case Queued = 'queued';

    /** The launch was a soft refusal, such as the same task already running for the path. */
    case Skipped = 'skipped';

    /** The trigger is disabled, or the request named nothing to act on. */
    case Ignored = 'ignored';

    /** The calling app's connection test reached the trigger. */
    case Test = 'test';

    /** The request was refused, such as another trigger's token or a failed launch. */
    case Rejected = 'rejected';

    /** The outcome's name on the Triggers page. */
    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Accepted',
            self::Skipped => 'Skipped',
            self::Ignored => 'Ignored',
            self::Test => 'Test',
            self::Rejected => 'Rejected',
        };
    }
}
