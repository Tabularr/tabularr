<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Access;

use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MountMapResolver;
use App\Library\Access\LibraryPathPresence;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The question an import and a restore ask about each library path.
 *
 * The case worth the file is the one about what it does not do. The answer comes from a stat,
 * and a folder it is asked about keeps its listing and its modified time.
 *
 * Mirrors: src/Library/Access/LibraryPathPresence.php.
 */
final class LibraryPathPresenceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The modified time the folder is given, a moment long past. */
    private const int UNTOUCHED_TIME = 1_700_000_000;

    public function testAnExistingFolderIsPresentAndUntouched(): void
    {
        $folder = $this->createTemporaryDirectory('presence');
        file_put_contents($folder . '/Film (2020).mkv', '');
        touch($folder, self::UNTOUCHED_TIME);
        clearstatcache();
        $listing = scandir($folder);

        $exists = $this->presence()->exists($folder);

        clearstatcache();
        self::assertSame([true, $listing, self::UNTOUCHED_TIME], [$exists, scandir($folder), filemtime($folder)]);
    }

    public function testAMissingFolderAndAnEmptyPathAreAbsent(): void
    {
        $missing = $this->createTemporaryDirectory('presence') . '/not-here';

        self::assertSame([false, false], [$this->presence()->exists($missing), $this->presence()->exists('')]);
    }

    /** A share that gives no answer reads as absent, so the import names it as a path this machine lacks. */
    public function testASilentShareIsAbsent(): void
    {
        $presence = new LibraryPathPresence($this->resolver(), ProbeGuardFactory::silentShare('//nas/media'));

        self::assertFalse($presence->exists('//nas/media/Films'));
    }

    private function presence(): LibraryPathPresence
    {
        return new LibraryPathPresence($this->resolver(), ProbeGuardFactory::probesEverything());
    }

    private function resolver(): MountMapResolver
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));

        return new MountMapResolver($config, self::createStub(LoggerInterface::class));
    }
}
