<?php

declare(strict_types=1);

namespace PresetSite\GitHub;

use SensitiveParameter;

/**
 * Sends one request to GitHub.
 */
interface HttpTransport
{
    /**
     * The answer, or null when there was none.
     *
     * @param list<string> $headers
     */
    public function send(string $method, string $url, #[SensitiveParameter] array $headers, #[SensitiveParameter] string $body): ?HttpReply;
}
