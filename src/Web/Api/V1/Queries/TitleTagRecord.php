<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

/**
 * One tag on one title, with every source that assigned it, such as `manual` for the user
 * and `integration` for a rule or a media manager.
 */
final readonly class TitleTagRecord
{
    /** @param list<string> $sources */
    public function __construct(
        public int $titleId,
        public int $tagId,
        public string $name,
        public array $sources,
        public string $tagKey = '',
    ) {}
}
