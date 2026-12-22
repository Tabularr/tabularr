<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Services;

use App\Core\Utils\RowCast;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\ScannedFile;
use App\Library\Services\LiveFileRegistrar;
use Tests\Support\Library\EpisodeLibraryTest;

/**
 * A file that a task registers and a library scan finds at the same moment lands on the identity
 * chain once. Write .plexmatch Files registers every file of a series Sonarr just imported, while
 * the folder watcher's library scan of the same folder runs, and the scan decides a file is new
 * when it walks it but writes it later, so the write itself finds the row the other one made and
 * takes it rather than add a second live row for the same path.
 */
final class OneLiveRowForAPathTest extends EpisodeLibraryTest
{
    public function testAScanThatWritesAFileTheRegistrarAddedSinceItsWalkTakesThatRow(): void
    {
        $this->season();
        $path = $this->write($this->season . '/Goedam - S01E01.mkv', 'the bytes of the first episode');
        $titlePath = $this->titlePath($path);
        // The scan walked the folder and found the file new, before anything held it.
        $walked = $this->scannedAsAWalkFindsIt($path, $titlePath);

        $registered = $this->registrar()->register($path, $titlePath);
        self::assertNotNull($registered);
        $written = $this->registrar()->insertNewFileRow($walked);

        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'), 'The library holds one live row for the file.');
        self::assertSame(RowCast::int($registered['media_file_id'] ?? null), $written->getValue()->mediaFileId, 'The scan takes the row the registrar made.');
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM media_items'), 'The file is on one line.');
    }

    public function testARegistrarThatFindsTheRowAScanWroteSinceItLookedTakesThatRow(): void
    {
        $this->season();
        $path = $this->write($this->season . '/Goedam - S01E02.mkv', 'the bytes of the second episode');
        $this->scan();
        $scanned = $this->scannedAsAWalkFindsIt($path, $this->titlePath($path));

        $written = $this->registrar()->insertNewFileRow($scanned);

        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'));
        self::assertSame($this->fileId('Goedam - S01E02.mkv'), $written->getValue()->mediaFileId);
    }

    private function scannedAsAWalkFindsIt(string $path, string $titlePath): ScannedFile
    {
        $build = new \ReflectionMethod(LiveFileRegistrar::class, 'buildScannedFile');
        $scanned = $build->invoke($this->registrar(), $path, $titlePath);
        self::assertInstanceOf(ScannedFile::class, $scanned);

        return $scanned;
    }

    private function registrar(): LiveFileRegistrar
    {
        $registrar = $this->container()->get(LiveFileRegistrar::class);
        self::assertInstanceOf(LiveFileRegistrar::class, $registrar);

        return $registrar;
    }

    private function titlePath(string $path): string
    {
        $resolver = $this->container()->get(TitlePathResolver::class);
        self::assertInstanceOf(TitlePathResolver::class, $resolver);

        return $resolver->getTitlePath($path);
    }
}
