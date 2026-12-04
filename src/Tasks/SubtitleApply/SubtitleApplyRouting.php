<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameOutcome;

/**
 * How an Apply splits: one route per task that will run, and the sources no task will
 * process, each with the reason step 2 lists under "Can't be processed".
 *
 * A Name and language Apply also carries each source's outcome, and lists under `unchanged`
 * the sources it leaves as they are, because nothing about them changes or their new name
 * is taken and skipped. `inventory` is the listing the routing read, which step 2 draws its
 * rows from; it is null for Upload.
 */
final readonly class SubtitleApplyRouting
{
    /**
     * @param list<SubtitleApplyRoute> $routes
     * @param list<array{key: string, reason: string}> $refused
     * @param list<string> $unchanged
     * @param array<string, SubtitleNameOutcome> $outcomes keyed by source key
     */
    public function __construct(
        public array              $routes,
        public array              $refused,
        public array              $unchanged = [],
        public array              $outcomes = [],
        public ?SubtitleInventory $inventory = null,
    ) {}

    /** Whether at least one route launched a job. */
    public function launchedAny(): bool
    {
        foreach ($this->routes as $route) {
            if ($route->job !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The routes with their jobs, keeping the refusals, outcomes and listing.
     *
     * @param list<SubtitleApplyRoute> $routes
     */
    public function withRoutes(array $routes): self
    {
        return new self($routes, $this->refused, $this->unchanged, $this->outcomes, $this->inventory);
    }

    /** @return array{routes: list<array<string, mixed>>, refused: list<array{key: string, reason: string}>, unchanged: list<string>} */
    public function toArray(): array
    {
        return [
            'routes' => array_map(static fn(SubtitleApplyRoute $route): array => $route->toArray(), $this->routes),
            'refused' => $this->refused,
            'unchanged' => $this->unchanged,
        ];
    }
}
