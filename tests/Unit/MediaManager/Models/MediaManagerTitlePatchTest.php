<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerTitlePatch;
use PHPUnit\Framework\TestCase;

final class MediaManagerTitlePatchTest extends TestCase
{
    public function testAPatchIsEmptyOnlyWithoutValues(): void
    {
        self::assertTrue((new MediaManagerTitlePatch([]))->isEmpty());

        $patch = new MediaManagerTitlePatch(['monitored' => false, 'seriesType' => 'daily']);
        self::assertFalse($patch->isEmpty());
        self::assertSame(['monitored' => false, 'seriesType' => 'daily'], $patch->values);
    }
}
