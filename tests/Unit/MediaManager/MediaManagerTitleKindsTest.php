<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Config\Model\MediaKind;
use App\MediaManager\MediaManagerTitleKinds;
use PHPUnit\Framework\TestCase;

/** Covers {@see MediaManagerTitleKinds}, over the installed catalog. */
final class MediaManagerTitleKindsTest extends TestCase
{
    public function testEachKindNamesTheMediaManagersWhoseLibraryHoldsIt(): void
    {
        self::assertSame(['radarr'], MediaManagerTitleKinds::typesFor(MediaKind::Movie));
        self::assertSame(['sonarr'], MediaManagerTitleKinds::typesFor(MediaKind::Series));
        self::assertSame(['lidarr'], MediaManagerTitleKinds::typesFor(MediaKind::Music));
    }
}
