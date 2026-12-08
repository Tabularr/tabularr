<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Library\Scanner\RefusedShareScans;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The folders a scan refused while their share was marked are kept per share until a scan covers them. */
final class RefusedShareScansTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAFolderIsOwedOnceAndSettledByTheScanThatCoversIt(): void
    {
        $directory = $this->createTemporaryDirectory('refused-share-scans') . '/' . RefusedShareScans::DIRECTORY;
        $scans = new RefusedShareScans($directory);

        $scans->owe('/mnt/nas', '/mnt/nas/Series');
        $scans->owe('/mnt/nas', '/mnt/nas/Series');
        $scans->owe('/mnt/nas', '/mnt/nas/Movies');
        $scans->owe('//nas/media', '//nas/media/Films');

        self::assertSame(['/mnt/nas' => ['/mnt/nas/Series', '/mnt/nas/Movies'], '//nas/media' => ['//nas/media/Films']], self::sorted($scans->all()));

        // A folder refused again after the duty read the record stays owed.
        $scans->settle('/mnt/nas', ['/mnt/nas/Series']);
        self::assertSame(['/mnt/nas' => ['/mnt/nas/Movies'], '//nas/media' => ['//nas/media/Films']], self::sorted($scans->all()));

        $scans->settle('/mnt/nas', ['/mnt/nas/Movies']);
        $scans->settle('//nas/media', ['//nas/media/Films']);
        self::assertSame([], $scans->all());
        self::assertSame([], glob($directory . '/*') ?: [], 'a settled share leaves no record behind');
    }

    /**
     * @param array<string, list<string>> $owed
     * @return array<string, list<string>>
     */
    private static function sorted(array $owed): array
    {
        uksort($owed, static fn(string $left, string $right): int => strcmp($right, $left));

        return $owed;
    }
}
