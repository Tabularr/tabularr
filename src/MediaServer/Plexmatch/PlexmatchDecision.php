<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/** The lines a series gets, or why it gets none. */
final readonly class PlexmatchDecision
{
    private function __construct(
        public ?PlexmatchRefusal $refusal,
        /** What Plex calls the order the reason or the plan is about. */
        public string $orderName,
        public string $order = '',
        public ?PlexmatchPlan $plan = null,
    ) {}

    public static function refused(PlexmatchRefusal $refusal, string $orderName = ''): self
    {
        return new self($refusal, $orderName);
    }

    public static function planned(PlexmatchPlan $plan, string $order, string $orderName): self
    {
        return $plan->lines === [] ? new self(PlexmatchRefusal::NoLines, $orderName, $order, $plan) : new self(null, $orderName, $order, $plan);
    }
}
