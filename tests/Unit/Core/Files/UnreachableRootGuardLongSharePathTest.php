<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\MountTable;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\ReachesLongSharePaths;

/** The guard's probes reach a Windows share path past MAX_PATH, which PHP opens only in the device spelling. */
final class UnreachableRootGuardLongSharePathTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ReachesLongSharePaths;

    #[Group('long-share-path')]
    public function testAFileAndAFolderOnALongSharePathExist(): void
    {
        $local = PathNormalizer::toUnix($this->createTemporaryDirectory('longshare-guard'));
        $folder = $this->longShareFolder($local, self::longFolderName('a') . '/' . self::longFolderName('b'));
        file_put_contents($local . '/' . self::longFolderName('a') . '/' . self::longFolderName('b') . '/Movie.mkv', 'bytes');
        $guard = new UnreachableRootGuard(new SpyLogger(), new SettableMonotonicClock(), new \Tests\Support\Files\InProcessDiskQuestions(), new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'));

        self::assertTrue($guard->fileExists($folder . '/Movie.mkv'));
        self::assertTrue($guard->directoryExists($folder));
        self::assertFalse($guard->fileExists($folder . '/Missing.mkv'));
    }
}
