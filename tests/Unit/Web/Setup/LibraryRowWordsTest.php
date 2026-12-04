<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Setup;

use App\Config\Model\MediaKind;
use App\Web\Setup\LibraryRowWords;
use PHPUnit\Framework\TestCase;

/**
 * A library row's badge names its kinds, and a library whose folders have no kind says Other, as
 * the Media Type of Setup's Add Library dialog and of Settings -> Libraries call it.
 */
final class LibraryRowWordsTest extends TestCase
{
    public function testTheBadgeNamesTheKindsOrOtherForNone(): void
    {
        self::assertSame('Other', LibraryRowWords::kind([]));
        self::assertSame('Movie', LibraryRowWords::kind([MediaKind::Movie]));
        self::assertSame('Series and Music', LibraryRowWords::kind([MediaKind::Series, MediaKind::Music]));
    }
}
