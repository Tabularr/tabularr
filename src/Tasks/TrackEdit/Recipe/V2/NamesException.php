<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

/**
 * One exception of Track Names: a track with the role takes this template instead of the
 * setting's own template.
 */
final readonly class NamesException
{
    public function __construct(
        public NamesRole $role,
        public string $template,
    ) {}

    /** @return array{role: string, template: string} */
    public function toArray(): array
    {
        return ['role' => $this->role->value, 'template' => $this->template];
    }
}
