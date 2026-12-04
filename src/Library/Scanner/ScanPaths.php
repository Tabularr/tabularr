<?php

declare(strict_types=1);

namespace App\Library\Scanner;

/**
 * Paths a scan hands a media server, a media manager, or a metadata provider, such as its
 * changed titles or its scanned folders, each one inside the scan's {@see ScanFence}, with the
 * fence itself, so the receiver also keeps whatever it adds of its own, such as an owed read,
 * inside the same folders. A path outside the fence is dropped when the value is made, so no
 * caller can hand on one.
 */
final readonly class ScanPaths
{
    /** @param list<string> $paths */
    private function __construct(public ScanFence $fence, public array $paths) {}

    /**
     * The paths the fence holds, with the fence. {@see ScanFence::select()} is the way a caller
     * makes one.
     *
     * @param list<string> $paths
     */
    public static function inside(ScanFence $fence, array $paths): self
    {
        $trimmed = [];
        foreach ($paths as $path) {
            if (trim($path) !== '') {
                $trimmed[] = $path;
            }
        }

        return new self($fence, $fence->keep($trimmed));
    }

    public function isEmpty(): bool
    {
        return $this->paths === [];
    }
}
