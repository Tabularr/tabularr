<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

/**
 * What dismissing a task failure item on Settings → Status does to the runs it counts.
 *
 * The values are the stored spellings of `tasks.health_dismiss_review`. `Ask` shows a dialog
 * that offers the other two.
 */
enum HealthDismissReview: string
{
    case Ask = 'ask';
    case Review = 'review';
    case Keep = 'keep';

    /** The stored value as a case, or `Ask` for a value no case spells. */
    public static function fromStored(string $value): self
    {
        return self::tryFrom(trim($value)) ?? self::Ask;
    }
}
