<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Files\SameFileOnDisk;
use App\Core\Platform\HostPlatform;

/** A disk whose files are the given identities, counting what it is asked. */
final class FakeSameFileOnDisk extends SameFileOnDisk
{
    public int $questions = 0;

    /**
     * @param array<string, string|false|null> $identities Each path, mapped to its device and inode.
     * @param \Closure(): void|null $whileAsked What else happens while the first question waits.
     */
    public function __construct(
        HostPlatform $platform,
        private readonly array $identities,
        private ?\Closure $whileAsked = null,
    ) {
        parent::__construct(null, $platform);
    }

    protected function identities(string $first, string $second): array
    {
        $this->questions++;
        $happens = $this->whileAsked;
        $this->whileAsked = null;
        if ($happens !== null) {
            $happens();
        }

        return [$this->identities[$first] ?? null, $this->identities[$second] ?? null];
    }
}
