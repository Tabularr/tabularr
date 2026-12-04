<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\Model\MediaKind;

/**
 * One library a service keeps, with its name, the kind of media it holds, and its folders as
 * the service names them.
 *
 * A media server reports its own libraries. A media manager keeps no named library, so each
 * of its root folders is one, named after the folder. `$kind` is null for a library that
 * mixes kinds, such as a Jellyfin library with no collection type.
 */
final readonly class HeldLibrary
{
    /** @param list<string> $folders the distinct folders in the order the service reports them */
    public function __construct(
        public string     $name,
        public ?MediaKind $kind,
        public array      $folders,
    ) {}
}
