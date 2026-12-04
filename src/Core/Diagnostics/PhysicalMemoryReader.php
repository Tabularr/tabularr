<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * Asks the operating system for its physical memory where no `/proc` exists to read.
 * {@see HostResources} asks it on Windows, and a test states the answer through it.
 */
interface PhysicalMemoryReader
{
    /** The machine's memory now, or null when the operating system could not be asked. */
    public function read(): ?PhysicalMemory;
}
