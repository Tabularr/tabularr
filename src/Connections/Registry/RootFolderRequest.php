<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * The one GET a {@see ConnectionRootFolders} reader asks for, and the service name its
 * failure sentences use.
 */
final readonly class RootFolderRequest
{
    /** @param list<string> $headers */
    public function __construct(
        public string $url,
        #[\SensitiveParameter]
        public array $headers,
        public string $label,
    ) {}
}
