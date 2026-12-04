<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Files\WritePolicy;
use App\Core\Files\WriteRefusal;
use App\Core\Files\WriteVerdict;
use App\Core\Utils\PathNormalizer;
use Override;

/**
 * A {@see WritePolicy} answering from a fixed decision instead of config.json.
 *
 * It is the double every layer that asks the policy uses: the task launch, the batch loop,
 * `FileTransfer`, restore and the sweepers. Each of those tests is about what the layer does
 * with a refusal, not about how the refusal was decided, and
 * {@see \Tests\Unit\Library\Access\LibraryWriteAccessTest} is where the deciding is
 * held.
 *
 * The verdict wording matches the real authority's, so a test may assert the sentence a user
 * would see.
 */
final class FixedWritePolicy implements WritePolicy
{
    /**
     * @param list<string> $readOnlyRoots normalized library roots the user set to read only
     * @param list<string> $notWritableRoots normalized library roots a write probe refused
     */
    private function __construct(
        private readonly bool  $globalReadOnly,
        private readonly array $readOnlyRoots,
        private readonly array $notWritableRoots = [],
    ) {}

    /** Everything is writable, which is what a test not about access wants. */
    public static function readAndWrite(): self
    {
        return new self(false, []);
    }

    /** The general setting is "Read Only", so every path is refused. */
    public static function globallyReadOnly(): self
    {
        return new self(true, []);
    }

    /**
     * The general setting is "Read and Write" and a write probe of these roots failed.
     *
     * @param list<string> $roots
     */
    public static function notWritableUnder(array $roots): self
    {
        return new self(false, [], array_map(
            static fn(string $root): string => PathNormalizer::normalize($root),
            $roots,
        ));
    }

    /**
     * The general setting is "Read and Write" and these library roots are read only.
     *
     * @param list<string> $roots
     */
    public static function readOnlyUnder(array $roots): self
    {
        return new self(false, array_map(
            static fn(string $root): string => PathNormalizer::normalize($root),
            $roots,
        ));
    }

    #[Override]
    public function isReadOnly(): bool
    {
        return $this->globalReadOnly;
    }

    #[Override]
    public function verdictFor(string $path): WriteVerdict
    {
        if ($this->globalReadOnly) {
            return WriteVerdict::refused(WriteRefusal::GlobalReadOnly, WritePolicy::GLOBAL_READ_ONLY_MESSAGE);
        }

        $normalized = PathNormalizer::normalize($path);
        foreach ($this->readOnlyRoots as $root) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($root, $normalized)) {
                return WriteVerdict::refused(
                    WriteRefusal::LibraryReadOnly,
                    'This library is read only: ' . PathNormalizer::forDisplay($root)
                    . '. Change its access in Settings → Libraries.',
                );
            }
        }

        foreach ($this->notWritableRoots as $root) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($root, $normalized)) {
                return WriteVerdict::refused(
                    WriteRefusal::LibraryNotWritable,
                    'Tabularr cannot write to ' . PathNormalizer::forDisplay($root)
                    . ': Permission denied. Fix the ownership and permissions, or mark this'
                    . ' library read only in Settings → Libraries.',
                );
            }
        }

        return WriteVerdict::allowed();
    }

    /** The path's own verdict. Where a link leads is held in {@see \Tests\Unit\Library\Access\LibraryWriteAccessTest}. */
    #[Override]
    public function inPlaceVerdictFor(string $path): WriteVerdict
    {
        return $this->verdictFor($path);
    }

    /** The path's own verdict. Where a folder leads is held in {@see \Tests\Unit\Library\Access\LibraryWriteAccessTest}. */
    #[Override]
    public function placementVerdictFor(string $path): WriteVerdict
    {
        return $this->verdictFor($path);
    }
}
