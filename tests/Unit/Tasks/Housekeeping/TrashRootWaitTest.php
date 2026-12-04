<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Files\PathAnswerWait;
use App\Tasks\Housekeeping\TrashRootWait;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\HeldPathAnswerProbe;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\TrashLocationsFactory;

/**
 * A housekeeping run waits for the folders its trash lives in, says which one it waits for,
 * and goes on at once when every one answers.
 */
final class TrashRootWaitTest extends TestCase
{
    public function testASilentLibraryFolderIsWaitedForAndNamed(): void
    {
        $probe = new HeldPathAnswerProbe(['//nas/media/Series' => 1]);
        $lines = [];

        $waited = $this->wait($probe, '')->await(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertTrue($waited);
        self::assertSame(['Waiting for //nas/media/Series to answer, silent for 3 seconds.'], $lines);
        self::assertSame([['//nas/media/Series', '//nas/media/Movies']], array_column($probe->asked, 'paths'));
    }

    public function testFoldersThatAnswerDoNotHoldTheRun(): void
    {
        $probe = new HeldPathAnswerProbe();

        self::assertFalse($this->wait($probe, '//nas/media/Trash')->await(static function (string $line): void {}));
        self::assertSame([['//nas/media/Trash']], array_column($probe->asked, 'paths'));
    }

    private function wait(HeldPathAnswerProbe $probe, string $trashDir): TrashRootWait
    {
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($trashDir);
        $libraries = FixedLibraryRegistry::of([
            new Library('tv', 'TV', '', [new LibraryPath('//nas/media/Series', 'series', 1, null, false)]),
            new Library('movies', 'Movies', '', [new LibraryPath('//nas/media/Movies', 'movie', 1, null, false)]),
        ]);

        return new TrashRootWait(new PathAnswerWait($probe, new SpyLogger()), TrashLocationsFactory::forConfig($config, $libraries));
    }
}
