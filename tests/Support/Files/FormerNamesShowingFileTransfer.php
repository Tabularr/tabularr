<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Files\FileTransfer;
use Override;

/**
 * A {@see FileTransfer} on a share that still shows a file at the name a killed rename took from it.
 *
 * {@see show()} makes such a name of a hard link, because every question but the listing of the folder
 * finds the file at both names on the share too. {@see isThere()} is what asks the listing, so it takes
 * the link away and answers that nothing is there.
 */
final class FormerNamesShowingFileTransfer extends FileTransfer
{
    /** @var array<string, true> */
    private array $former = [];

    /** @var list<string> Each name whose folder was listed, in order. */
    public array $asked = [];

    /** Shows the file at `$path` at the name it had as well. */
    public function show(string $former, string $path): void
    {
        link($path, $former);
        $this->former[$former] = true;
    }

    #[Override]
    public function isThere(string $path): bool
    {
        $this->asked[] = $path;
        if (isset($this->former[$path])) {
            unset($this->former[$path]);
            unlink($path);
        }

        return parent::isThere($path);
    }
}
