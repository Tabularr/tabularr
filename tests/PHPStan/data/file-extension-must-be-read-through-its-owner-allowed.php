<?php

declare(strict_types=1);

namespace App\Library\Exclusions;

/** Allowlisted as a class: the scan's filter reads the ending that keeps a waiting file unread. */
class FakeScanFilter
{
    public function accepts(string $path): bool
    {
        return pathinfo($path, PATHINFO_EXTENSION) !== 'tabularr-part';
    }
}

namespace App\Core\Database\Migration\Steps;

/** Allowlisted by its namespace. */
class FakeStep
{
    public function sides(string $path): string
    {
        return pathinfo($path, PATHINFO_EXTENSION);
    }
}

namespace Tests\Support;

/** Code outside the app is not enforced. */
class FakeHelper
{
    public function extension(string $path): string
    {
        return pathinfo($path, PATHINFO_EXTENSION);
    }
}
