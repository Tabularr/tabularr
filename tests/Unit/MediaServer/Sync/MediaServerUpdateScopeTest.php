<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\MediaServer\Sync\MediaServerUpdateScope;
use PHPUnit\Framework\TestCase;

final class MediaServerUpdateScopeTest extends TestCase
{
    /** A refreshing pass, or one with no scope, updates every title. */
    public function testARefreshOrAnUnscopedPassCoversEveryTitle(): void
    {
        foreach ([MediaServerUpdateScope::of(true, ['/media/Show']), MediaServerUpdateScope::of(false, null)] as $scope) {
            self::assertTrue($scope->coversEveryTitle());
            self::assertTrue($scope->holds('/media/Other'));
            self::assertTrue($scope->titleAnswer(7));
        }
    }

    /**
     * A plain pass updates a title at or under one of its paths, and not a sibling whose
     * name only begins the same way.
     */
    public function testAPlainPassHoldsOnlyTitlesUnderItsPaths(): void
    {
        $scope = MediaServerUpdateScope::of(false, ['/media/Series/Show', ' ', '/media/Movies/']);

        self::assertFalse($scope->coversEveryTitle());
        self::assertTrue($scope->holds('/media/Series/Show'));
        self::assertTrue($scope->holds('/media/Movies/Film (2001)'));
        self::assertFalse($scope->holds('/media/Series/Show 2'));
        self::assertFalse($scope->holds('/media/Series'));
        self::assertNull($scope->titleAnswer(7));

        $scope->rememberTitle(7, false);

        self::assertFalse($scope->titleAnswer(7));
    }

    /** A drive root and a share hold the folders under them, as PathNormalizer spells them. */
    public function testADriveRootAndAShareHoldTheirFolders(): void
    {
        $scope = MediaServerUpdateScope::of(false, ['C:\\', '//nas/media/']);

        self::assertTrue($scope->holds('C:\\Videos\\Film (2001)'));
        self::assertTrue($scope->holds('//nas/media/Show'));
        self::assertFalse($scope->holds('D:/Videos/Film (2001)'));
        self::assertFalse($scope->holds('//nas/media2/Show'));
    }

    /**
     * A first scan's scope holds every title folder it found, and each title of the walk asks
     * once. A lookup that read every scope path cost 7.4 ms per title at production's 46,500
     * titles, about six minutes per server pass, so a lookup reads the folder's own ancestors.
     */
    public function testALookupCostsNoMoreWithEveryTitleFolderInScope(): void
    {
        $paths = [];
        for ($i = 0; $i < 10000; $i++) {
            $paths[] = '/media/Series/TV-MAIN/Show ' . $i . ' (20' . ($i % 25) . ')';
        }
        $scope = MediaServerUpdateScope::of(false, [...$paths, '/media/Videos']);

        $started = hrtime(true);
        foreach ($paths as $path) {
            self::assertTrue($scope->holds($path));
        }
        self::assertTrue($scope->holds('/media/Videos/Film (2001)'));
        self::assertFalse($scope->holds('/media/Series/TV-MAIN/Show 10001 (2001)'));
        $seconds = (hrtime(true) - $started) / 1e9;

        self::assertLessThan(1.0, $seconds, sprintf('10,000 lookups over 10,001 paths took %.1f s.', $seconds));
    }
}
