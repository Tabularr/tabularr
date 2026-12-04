<?php

declare(strict_types=1);

namespace Tests\Support;

use Attribute;

/**
 * The constants of these names a test class reads from every PHP file of a folder of the
 * repository, named from the repository's root, such as every `FILE_NAME` under src.
 *
 * `php tools/gate.php check` reads this attribute as text and runs the test with the guards when a
 * changed PHP file in the folder, or below it, declares a constant of one of these names, because
 * such a test can fail on a class that does not name it. WindowsDataDeletionTest reads every
 * `FILE_NAME` under src that way, and a check that did not choose it passed a branch with a new file
 * in the data root that the landing then refused.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ReadsConstants
{
    /** @var list<string> */
    public array $names;

    public function __construct(public string $folder, string ...$names)
    {
        $this->names = array_values($names);
    }
}
