<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Utils\DateFormatter;
use App\Core\Utils\NameMark;

/**
 * How a failed run came to be marked reviewed, stored in `jobs.review_source`.
 *
 * The Reviewed badge's title reads {@see badgeTitle()}, so every reviewed run says why it is
 * off the error list.
 */
enum ReviewSource: string
{
    /** The user marked the run on the Task Dashboard. */
    case Manual = 'manual';

    /** A retry of the run was launched. */
    case Retry = 'retry';

    /** The user agreed to review the runs a dismissed Health alert counted. */
    case Health = 'health';

    /**
     * The badge title for a run reviewed this way.
     *
     * `$retryJobId` names the retry for {@see self::Retry}, and a run with no stored retry
     * says only that it was retried. `$ranAgain` says Run Again started that retry, so the title
     * says the run was run again as it.
     */
    public function badgeTitle(?string $reviewedAt, ?DateFormatter $dateFormatter, ?int $retryJobId = null, bool $ranAgain = false): string
    {
        return match ($this) {
            self::Manual => 'Marked reviewed on ' . self::when($reviewedAt, $dateFormatter),
            self::Retry  => $retryJobId !== null && $retryJobId > 0
                ? ($ranAgain ? 'Reviewed when it was run again as #' : 'Reviewed when it was retried as #') . $retryJobId
                : 'Reviewed when it was retried',
            self::Health => NameMark::fromStars('Reviewed when the *Health* alert was dismissed'),
        };
    }

    /** The stored instant as the user's configured date, or the raw text when no formatter is present. */
    private static function when(?string $reviewedAt, ?DateFormatter $dateFormatter): string
    {
        $reviewedAt = $reviewedAt ?? '';
        if ($dateFormatter === null || $reviewedAt === '') {
            return $reviewedAt;
        }

        return $dateFormatter->absolute($reviewedAt);
    }
}
