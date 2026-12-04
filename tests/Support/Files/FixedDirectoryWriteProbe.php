<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\WriteProbeResult;
use Override;

/**
 * A {@see DirectoryWriteProbe} answering from a fixed map instead of from a filesystem.
 *
 * Every caller of the real probe is about what it does with the answer rather than about how
 * the answer was measured, and making a directory genuinely unwritable is platform-specific.
 * {@see \Tests\Unit\Core\Files\DirectoryWriteProbeTest} holds the measuring, on a real
 * directory, with the lever this platform has.
 *
 * A directory with no entry probes writable, so a test states only the refusals it is about.
 */
final class FixedDirectoryWriteProbe extends DirectoryWriteProbe
{
    /**
     * Every directory this probe was asked about, in the order it was asked.
     *
     * @var list<string>
     */
    public array $probed = [];

    /**
     * @param array<string, WriteProbeResult> $answers directory to what the probe finds there
     * @param list<string> $refused directories Windows keeps the account out of
     */
    public function __construct(private readonly array $answers = [], private readonly array $refused = []) {}

    #[Override]
    public function refusesAccess(string $directory): bool
    {
        return in_array($directory, $this->refused, true);
    }

    #[Override]
    public function probe(string $directory, bool $requireOwnership = false): WriteProbeResult
    {
        $this->probed[] = $directory;

        return $this->answers[$directory] ?? WriteProbeResult::writable(1);
    }
}
