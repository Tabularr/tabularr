<?php

declare(strict_types=1);

namespace App\MediaManager;

/** Asks each adapter's {@see MediaManagerPathContexts} in module order and returns the first answer. */
final readonly class MediaManagerPathContextChain implements MediaManagerPathContexts
{
    /** @var list<MediaManagerPathContexts> */
    private array $contexts;

    public function __construct(MediaManagerPathContexts ...$contexts)
    {
        $this->contexts = array_values($contexts);
    }

    public function contextFor(string $titlePath): ?MediaManagerPathContext
    {
        foreach ($this->contexts as $contexts) {
            $context = $contexts->contextFor($titlePath);
            if ($context !== null) {
                return $context;
            }
        }

        return null;
    }

    public function libraryPathsOf(string $type): array
    {
        $paths = [];
        foreach ($this->contexts as $contexts) {
            array_push($paths, ...$contexts->libraryPathsOf($type));
        }

        return array_values(array_unique($paths));
    }
}
