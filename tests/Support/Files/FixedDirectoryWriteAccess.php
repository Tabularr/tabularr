<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Files\DirectoryWriteAccess;
use App\Core\Utils\PathNormalizer;
use Override;

/**
 * A {@see DirectoryWriteAccess} answering from a fixed set of directories instead of from
 * `runtime.directory_write_probes`.
 *
 * It is the double every by-name refusal uses: the player, the backup task, trash and the
 * output temp path. Each of those tests is about what the feature does with a refusal, not
 * about how the refusal was measured, and
 * {@see \Tests\Unit\Core\Files\DirectoryWriteProbeTest} is where the measuring is held.
 *
 * It mirrors {@see FixedWritePolicy}, including that the default is the permissive one, so a
 * test that has no opinion about writability does not have to state one.
 */
final class FixedDirectoryWriteAccess implements DirectoryWriteAccess
{
    /** @param array<string, string> $refusals normalized directory to the reason it is refused */
    private function __construct(private readonly array $refusals) {}

    /** Every directory is writable, which is what a test not about this wants. */
    public static function allWritable(): self
    {
        return new self([]);
    }

    /**
     * These directories are not writable, each with the reason a probe recorded.
     *
     * @param array<string, string> $refusals directory to detail, and an empty detail is a
     *        refusal a probe recorded no reason for
     */
    public static function refusing(array $refusals): self
    {
        $normalized = [];
        foreach ($refusals as $directory => $detail) {
            $normalized[PathNormalizer::normalize($directory)] = $detail;
        }

        return new self($normalized);
    }

    #[Override]
    public function notWritableDetail(string $path): ?string
    {
        return $this->refusals[PathNormalizer::normalize($path)] ?? null;
    }
}
