<?php

declare(strict_types=1);

namespace App\Web\Help;

/**
 * One section of the shipped help, Guides or Manual, with its groups in menu order.
 */
final readonly class HelpSection
{
    /**
     * @param list<HelpGroup> $groups
     */
    public function __construct(
        public string $slug,
        public string $title,
        public array $groups,
    ) {}
}
