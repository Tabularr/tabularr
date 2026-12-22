<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/** The flagged side: a presenter that reads what a file is from its last extension. */
class FakeStagedRow
{
    public function format(string $path): string
    {
        return pathinfo($path, PATHINFO_EXTENSION); // flagged
    }

    /** The array pathinfo() returns with no flag holds the extension too. */
    public function parts(string $path): string
    {
        return pathinfo($path)['extension'] ?? ''; // flagged
    }

    /** The flag's number is the same flag. */
    public function byNumber(string $path): string
    {
        return \pathinfo($path, 4); // flagged
    }

    /** A flag that returns no extension is not flagged. */
    public function name(string $path): string
    {
        return pathinfo($path, PATHINFO_FILENAME);
    }
}

namespace App\Library\Rename;

class FakeNameBuilder
{
    /** Allowlisted by its method alone. */
    public function freeName(string $path): string
    {
        return pathinfo($path, PATHINFO_EXTENSION);
    }

    /** A method of the class that the allowlist does not name is still flagged. */
    public function other(string $path): string
    {
        return pathinfo($path, PATHINFO_EXTENSION); // flagged
    }
}
