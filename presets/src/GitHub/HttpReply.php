<?php

declare(strict_types=1);

namespace PresetSite\GitHub;

use JsonException;
use SensitiveParameter;

/**
 * GitHub's answer: its status and its body.
 */
final readonly class HttpReply
{
    public function __construct(
        public int $status,
        #[SensitiveParameter]
        private string $body,
    ) {}

    /**
     * The body as the object it holds, and empty when it holds none.
     *
     * @return array<array-key, mixed>
     */
    public function object(): array
    {
        try {
            $data = json_decode($this->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($data) ? $data : [];
    }
}
