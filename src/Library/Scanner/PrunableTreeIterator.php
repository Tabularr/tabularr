<?php

declare(strict_types=1);

namespace App\Library\Scanner;

/**
 * A self-first walk whose loop body can refuse the descent into the directory it was just
 * handed.
 *
 * `RecursiveIteratorIterator` asks `callHasChildren()` before it yields an element, so a
 * decision the loop body makes arrives too late there. It asks `callGetChildren()` when it
 * descends, after the body has run, which is where this hands back an empty level instead.
 * The decision is keyed by path, so a directory that never descends cannot pass it on.
 *
 * A descent that fails to open its directory is recorded rather than lost, so the walk reports
 * the folders it really could not read instead of predicting them.
 *
 * @extends \RecursiveIteratorIterator<\RecursiveDirectoryIterator>
 */
final class PrunableTreeIterator extends \RecursiveIteratorIterator
{
    private ?string $pruned = null;

    /** @var list<string> */
    private array $unopened = [];

    /**
     * Walks `$directories` self-first, and past a child it cannot open (CATCH_GET_CHILD).
     *
     * @param ?\Closure(string): bool $untouched Whether an entry, by its path, is yielded without
     *     being asked whether it has children, which would stat() it.
     */
    public function __construct(
        \RecursiveDirectoryIterator $directories,
        private readonly ?\Closure  $untouched = null,
    ) {
        parent::__construct($directories, \RecursiveIteratorIterator::SELF_FIRST, \RecursiveIteratorIterator::CATCH_GET_CHILD);
    }

    #[\Override]
    public function callHasChildren(): bool
    {
        $current = $this->current();
        if ($this->untouched !== null && $current instanceof \SplFileInfo && ($this->untouched)($current->getPathname())) {
            return false;
        }

        return parent::callHasChildren();
    }

    /** Refuses the descent into `$pathname`, the directory the loop body was just handed. */
    public function pruneChildrenOf(string $pathname): void
    {
        $this->pruned = $pathname;
    }

    /**
     * The directories whose descent failed to open since the last call, in the walk's
     * spelling. Each is handed over once.
     *
     * @return list<string>
     */
    public function takeUnopenedDirectories(): array
    {
        $unopened = $this->unopened;
        $this->unopened = [];

        return $unopened;
    }

    /** @return \RecursiveIterator<array-key, mixed> */
    #[\Override]
    public function callGetChildren(): \RecursiveIterator
    {
        $current = $this->current();
        if ($this->pruned !== null && $current instanceof \SplFileInfo && $current->getPathname() === $this->pruned) {
            $this->pruned = null;

            return new \RecursiveArrayIterator([]);
        }

        try {
            return parent::callGetChildren();
            // @phpstan-ignore catch.swallowedException
        } catch (\UnexpectedValueException) {
            // The open is the verdict. isReadable() answered false for the levels of a Samba
            // symlink loop that a Windows service then opened and listed.
            if ($current instanceof \SplFileInfo) {
                $this->unopened[] = $current->getPathname();
            }

            return new \RecursiveArrayIterator([]);
        }
    }
}
