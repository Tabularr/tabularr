<?php

declare(strict_types=1);

namespace Tests\Support\Contracts;

/**
 * The result of {@see FixtureSampler::sample()}, the trimmed payload plus the original length of
 * every list that was cut, keyed by JSON pointer.
 *
 * The counts travel with the payload because a reader of the fixture needs them. See the
 * pagination note on {@see FixtureSampler}.
 */
final readonly class SampledBody
{
    /**
     * @param array<string, int> $trimmed JSON pointer => element count before trimming
     */
    public function __construct(
        public mixed $value,
        public array $trimmed,
    ) {}
}
