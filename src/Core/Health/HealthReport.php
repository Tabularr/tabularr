<?php

declare(strict_types=1);

namespace App\Core\Health;

/**
 * What {@see SystemHealthService} found, as Settings, Status shows it: the issues it lists and how
 * many issues a person dismissed and it therefore leaves out.
 *
 * The page says that no problem was detected only when {@see self::allClear()} holds, which needs
 * every check to have answered, because a check that could not is a listed row, and no issue to
 * be hidden by a dismissal, because a dismissed issue is still there.
 */
final readonly class HealthReport
{
    /**
     * @param list<HealthIssue> $issues    The issues Status lists, worst first.
     * @param int               $dismissed The current issues a person dismissed, which it leaves out.
     */
    public function __construct(
        public array $issues,
        public int   $dismissed,
    ) {}

    /** Whether every check answered, found nothing, and nothing was dismissed. */
    public function allClear(): bool
    {
        return $this->issues === [] && $this->dismissed === 0;
    }
}
