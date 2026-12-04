<?php

declare(strict_types=1);

namespace App\Backup\Recovery;

/**
 * What a version of Tabularr that finds newer data offers to put back: the newest backup an update
 * made before it changed the database, from a schema this version opens.
 */
final readonly class RestoreOffer
{
    public function __construct(
        public PreUpdateBackupName $name,
        public string              $path,
        public int                 $bytes,
    ) {}
}
