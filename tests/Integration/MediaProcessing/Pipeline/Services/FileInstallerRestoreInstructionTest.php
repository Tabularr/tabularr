<?php

declare(strict_types=1);

namespace Tests\Integration\MediaProcessing\Pipeline\Services;

use App\Config\Cli\RunOptions;
use App\Core\Models\Result;
use App\Core\Process\ExecutableSearch;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Metadata\VersionTagWrap;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Streaming\HlsSessionStopper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\LedgeredOutputTempPaths;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Executes the logged restore instruction against disposable installed files. */
final class FileInstallerRestoreInstructionTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string, bool}> */
    public static function restoreCases(): iterable
    {
        foreach ([false, true] as $renamed) {
            $shape = $renamed ? 'renamed' : 'same path';
            yield $shape . ' plain' => ['Episode.mkv', $renamed];
            yield $shape . ' quoted Unicode' => ["★ Starlight 🎬 - 100% Real & 'Quoted' #2!.mkv", $renamed];
            yield $shape . ' shell syntax' => ["Episode ' ; touch INJECTED ; ' \$(touch EXPANDED) `touch BACKTICK`.mkv", $renamed];
        }
    }

    #[DataProvider('restoreCases')]
    public function testInstructionRestoresOriginalBytes(string $name, bool $renamed): void
    {
        $fixture = $this->install($name, $renamed);

        $exit = $this->execute($fixture['instruction'], $fixture['directory']);

        self::assertSame(0, $exit, (string) file_get_contents($fixture['directory'] . '/stderr'));
        self::assertSame('original bytes', file_get_contents($fixture['original']));
        self::assertFileDoesNotExist($fixture['trash']);
        if ($renamed) {
            self::assertFileDoesNotExist($fixture['installed']);
        }
        foreach (['INJECTED', 'EXPANDED', 'BACKTICK'] as $marker) {
            self::assertFileDoesNotExist($fixture['directory'] . '/' . $marker);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function pathShapes(): iterable
    {
        yield 'same path' => [false];
        yield 'renamed' => [true];
    }

    #[DataProvider('pathShapes')]
    public function testFailedRestorePreservesInstalledBytes(bool $renamed): void
    {
        $fixture = $this->install('Episode.mkv', $renamed);
        $unavailable = $fixture['trash'] . '.unavailable';
        self::assertTrue(rename($fixture['trash'], $unavailable));

        $exit = $this->execute($fixture['instruction'], $fixture['directory']);

        self::assertNotSame(0, $exit);
        self::assertSame('installed bytes', file_get_contents($fixture['installed']));
        self::assertSame('original bytes', file_get_contents($unavailable));
    }

    /** @return array{directory: string, original: string, installed: string, trash: string, instruction: string} */
    private function install(string $name, bool $renamed): array
    {
        $directory = $this->createTemporaryDirectory('restore-instruction');
        $original = $directory . '/' . $name;
        $installed = $renamed ? $directory . '/installed ' . $name : $original;
        $trash = $directory . '/trash/' . $name;
        $temp = $directory . '/output.mkv';
        self::assertTrue(mkdir($directory . '/trash'));
        file_put_contents($original, 'original bytes');
        file_put_contents($temp, 'installed bytes');

        $trashPaths = self::createStub(TrashPathProvider::class);
        $trashPaths->method('getTrashFile')->willReturn(Result::successWithString($trash));
        $trashPaths->method('toTrashRelative')->willReturn($name);
        $tags = self::createStub(VersionTagEditor::class);
        $tags->method('getNewVersionPath')->willReturn($installed);
        $styles = self::createStub(VersionTagStyleFactory::class);
        $styles->method('fromConfig')->willReturn(new VersionTagStyle(
            $renamed,
            'CM',
            VersionTagWrap::Brackets,
            VersionTagPlacement::CustomFormats,
            '',
            '',
        ));
        $options = self::createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn(false);
        $logger = new SpyLogger();
        $installer = new FileInstaller(
            FileTransferFactory::sidecarFiles(),
            $trashPaths,
            $tags,
            $styles,
            $options,
            $logger,
            new ResultHandler($logger),
            FileTransferFactory::sameDevice(),
            new LedgeredOutputTempPaths($directory),
            FixedLongNameConfig::policy(),
            self::createStub(HlsSessionStopper::class),
        );

        $result = $installer->installNewVersion(new TaskRunFile($original), $temp);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('original bytes', file_get_contents($trash));
        self::assertSame('installed bytes', file_get_contents($installed));

        $messages = [];
        foreach ($logger->entries as $entry) {
            if ($entry['category'] === 'TO RESTORE' && is_string($entry['message'])) {
                $messages[] = $entry['message'];
            }
        }
        self::assertCount(1, $messages);
        $instruction = preg_replace('/^: (?:POSIX shell: )?/', '', $messages[0]);
        self::assertNotNull($instruction);

        return compact('directory', 'original', 'installed', 'trash', 'instruction');
    }

    /** Runs the instruction in a POSIX shell with every referenced file inside the fixture. */
    private function execute(string $instruction, string $directory): int
    {
        $search = new ExecutableSearch();
        $shell = $search->locate('sh');
        if ($shell === null && PHP_OS_FAMILY === 'Windows') {
            $git = $search->locate('git');
            if ($git !== null) {
                $shell = $search->locate(dirname($git) . '/../bin/sh.exe');
            }
        }
        self::assertNotNull($shell, 'Restore instruction tests require a POSIX shell, such as Git for Windows sh.');
        $process = proc_open(
            [$shell, '-c', $instruction],
            [0 => ['pipe', 'r'], 1 => ['file', $directory . '/stdout', 'w'], 2 => ['file', $directory . '/stderr', 'w']],
            $pipes,
            $directory,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);

        return proc_close($process);
    }
}
