<?php

declare(strict_types=1);

namespace App\Updates;

/**
 * The earlier version of the Mac app that an update replaced and could not delete, because another
 * account of the Mac owns it. {@see OldMacAppSearch} finds it on the disk.
 */
final readonly class OldMacApp
{
    public function __construct(
        /** The folder it lies in, such as `/Applications`. */
        public string $parent,
        /** Its own hidden folder, such as `.Tabularr.app.update-812`. */
        public string $name,
        /** Its version, such as `0.2.0`. */
        public string $version,
    ) {}
}
