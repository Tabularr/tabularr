<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Splitting\SplitSidecarRows;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedInstallPreparer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Accept of a waiting split lists the files that describe the original again, so an NFO file, a
 * thumbnail, or a picture in the original's Jellyfin `.trickplay` folder that arrived while the
 * split waited goes to the trash with the original, and a file still in the folder whose trash path
 * another file took gets a new one.
 */
final class StagedInstallPreparerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;
    private string $trash;
    private string $source;

    /** @var list<string> */
    private array $tracked = [];

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('staged-prepare');
        $this->dir = $root . '/Show/Season 01';
        $this->trash = $root . '/trash';
        mkdir($this->dir . '/.tmp', 0777, true);
        mkdir($this->trash);
        $this->source = $this->dir . '/Show - S01E01-E02.mkv';
        file_put_contents($this->source, 'original');
        file_put_contents($this->dir . '/.tmp/Show - S01E01.a1b2c3d4.mkv', 'part 1');
    }

    public function testASplitListsTheFilesThatArrivedWhileItWaited(): void
    {
        file_put_contents($this->dir . '/Show - S01E01-E02.nfo', 'nfo');
        file_put_contents($this->dir . '/Show - S01E01-E02-thumb.jpg', 'thumb');
        file_put_contents($this->dir . '/Show - S01E01-E02.en.srt', 'subtitle');
        mkdir($this->dir . '/Show - S01E01-E02.trickplay/320 - 10x10', 0777, true);
        file_put_contents($this->dir . '/Show - S01E01-E02.trickplay/320 - 10x10/0.jpg', 'tile');
        mkdir($this->dir . '/Show - S01E01.trickplay');
        file_put_contents($this->dir . '/Show - S01E01.trickplay/0.jpg', 'another video\'s tile');

        $files = $this->prepare($this->waitingSplit());

        $added = array_slice($files, 2);
        self::assertSame([
            [$this->dir . '/Show - S01E01-E02-thumb.jpg', $this->trash . '/Show - S01E01-E02-thumb.jpg'],
            [$this->dir . '/Show - S01E01-E02.nfo', $this->trash . '/Show - S01E01-E02.nfo'],
            [$this->dir . '/Show - S01E01-E02.trickplay/320 - 10x10/0.jpg', $this->trash . '/0.jpg'],
        ], array_map(static fn(StagedFile $file): array => [$file->tempPath, $file->finalPath], $added));
        foreach ($added as $file) {
            self::assertSame(StagedFileRole::Archive, $file->role);
            self::assertSame(OutputKind::TrashConsumed, $file->kind);
        }
        self::assertSame(array_map(static fn(StagedFile $file): string => $file->tempPath, $added), $this->tracked);
    }

    public function testAFileTheRowAlreadyNamesIsNotListedTwice(): void
    {
        file_put_contents($this->dir . '/Show - S01E01-E02.nfo', 'nfo');
        $files = [...$this->waitingSplit(), new StagedFile($this->dir . '/Show - S01E01-E02.nfo', $this->trash . '/kept.nfo', StagedFileRole::Archive, OutputKind::TrashConsumed)];

        self::assertSame($files, $this->prepare($files));
        self::assertSame([], $this->tracked);
    }

    public function testASplitWhoseOriginalHasLeftListsNothingNew(): void
    {
        file_put_contents($this->dir . '/Show - S01E01-E02.nfo', 'nfo');
        unlink($this->source);
        $files = $this->waitingSplit();

        self::assertSame($files, $this->prepare($files));
    }

    public function testAnOriginalWhoseTrashPathWasTakenGetsANewOne(): void
    {
        file_put_contents($this->trash . '/Show - S01E01-E02.mkv', 'another file');
        $files = $this->waitingSplit();

        $prepared = $this->prepare($files, $this->trash . '/Show - S01E01-E02 (2).mkv');

        self::assertSame($this->trash . '/Show - S01E01-E02 (2).mkv', $prepared[1]->finalPath);
    }

    /** @return list<StagedFile> */
    private function waitingSplit(): array
    {
        return [
            new StagedFile($this->dir . '/.tmp/Show - S01E01.a1b2c3d4.mkv', $this->dir . '/Show - S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent),
            new StagedFile($this->source, $this->trash . '/Show - S01E01-E02.mkv', StagedFileRole::Archive, OutputKind::Trash),
        ];
    }

    /**
     * @param list<StagedFile> $files
     * @return list<StagedFile>
     */
    private function prepare(array $files, ?string $freshTrashPath = null): array
    {
        $trashRoot = $this->trash;
        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('getTrashFile')->willReturnCallback(static fn(string $path): Result => Result::successWithString($freshTrashPath ?? $trashRoot . '/' . basename($path)));
        $rows = self::createStub(SplitSidecarRows::class);
        $rows->method('track')->willReturnCallback(function (array $paths): void {
            foreach ($paths as $path) {
                if (is_string($path)) {
                    $this->tracked[] = $path;
                }
            }
        });
        $resultHandler = new ResultHandler(FileTransferFactory::silentLogger());
        $preparer = new StagedInstallPreparer(
            $trash,
            self::createStub(FileInstaller::class),
            new SidecarFiles(FileTransferFactory::sameDevice(), $resultHandler, FixedLongNameConfig::policy(), \Tests\Support\Library\OwedSidecarMovesFactory::repository()),
            $rows,
            $resultHandler,
        );

        $result = $preparer->prepare($files, new TaskRunFile($this->source));
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }
}
