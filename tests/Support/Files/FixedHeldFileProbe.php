<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Files\HeldFileProbe;
use Override;

/**
 * A {@see HeldFileProbe} that answers held for the paths it was given, and records each ask.
 *
 * A path given a count answers free for that many asks and held after them, which stands in
 * for a writer that opens the file between two asks.
 */
final class FixedHeldFileProbe implements HeldFileProbe
{
    /** @var list<string> Every path asked about, in order. */
    public array $asked = [];

    /**
     * @param array<string, int> $held The free answers each held path gives before it is held.
     */
    public function __construct(private readonly array $held = []) {}

    /** A probe that holds each of `$paths` from the first ask. */
    public static function holding(string ...$paths): self
    {
        return new self(array_fill_keys($paths, 0));
    }

    #[Override]
    public function isHeldWithoutReadSharing(string $path): bool
    {
        $this->asked[] = $path;
        if (!array_key_exists($path, $this->held)) {
            return false;
        }
        $earlier = count(array_keys($this->asked, $path, true)) - 1;

        return $earlier >= $this->held[$path];
    }
}
