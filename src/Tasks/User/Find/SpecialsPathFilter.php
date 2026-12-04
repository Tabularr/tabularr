<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

/**
 * The `exclude_paths` default of a season finder, which leaves the Specials folder out.
 *
 * Specials are extras whose runtime, audio and release differ from the season by nature, so
 * they would fill a finder's results. The default is a path filter rather than a switch, so a
 * library that names the folder differently edits the pattern.
 */
final class SpecialsPathFilter
{
    /** @var list<string> */
    public const array EXCLUDE_PATHS = ['#/Specials/#'];
}
