<?php

declare(strict_types=1);

namespace Tests\Support\Contracts;

/**
 * A recorded body after decoding, and whether getting there meant salvaging a truncated list.
 *
 * The flag travels with the value because everything downstream has to know. A salvaged body is
 * a prefix of what the server sent, the complete leading elements of an array whose transfer the
 * recorder abandoned on purpose. Its true length is unknown, so the sampler's "this list held N"
 * report cannot be written for it, and a reader of the committed file must not take three
 * records as the endpoint returning three.
 */
final readonly class DecodedBody
{
    public function __construct(
        public mixed $value,
        public bool  $truncated,
    ) {}
}
