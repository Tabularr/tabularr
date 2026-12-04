<?php

declare(strict_types=1);

namespace Tests\Support;

use Attribute;

/**
 * The folders of the repository a test class reads whole, such as every view under src/Web/Views,
 * named from the repository's root.
 *
 * `php tools/gate.php check` reads this attribute as text and runs the test with the guards when a
 * changed file is in one of these folders or below one, because such a test can fail on a file
 * that does not name it. A test that only renders one view, or makes a temporary folder of the
 * same name, reads no folder of the repository and declares none. GateDeclaredFoldersTest checks
 * that every declared folder exists.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ReadsFolders
{
    /** @var list<string> */
    public array $folders;

    public function __construct(string ...$folders)
    {
        $this->folders = array_values($folders);
    }
}
