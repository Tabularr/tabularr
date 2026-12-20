<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

/**
 * The plan of one run, kept as the text of its row until a reader asks for it.
 *
 * {@see TaskJob} is readonly and is copied, so the one value that changes is here. Holding either the
 * text or the array, never both, keeps the plan of a move of 50,000 files from being in memory twice.
 */
final class StoredPlan
{
    /** @param array<string, mixed>|string $plan The plan, or its text, which {@see TaskJob::fromRow()} has checked is JSON. */
    public function __construct(private array|string $plan) {}

    /** @return array<string, mixed> */
    public function decoded(): array
    {
        if (is_string($this->plan)) {
            $this->plan = TaskJob::decodeOptions($this->plan, $problem);
        }

        return $this->plan;
    }
}
