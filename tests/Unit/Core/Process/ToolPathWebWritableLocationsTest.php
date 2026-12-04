<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Config\AppDataRoot;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolIdentityCheck;
use App\Core\Process\ToolLocator;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\ToolPathSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;
use Tests\Support\ManagedTools;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;

/**
 * Every place a web request can put a file, each holding a program named like the tool.
 *
 * No path here may start. A request reaches each of them with no sign-in where sign-in is off for
 * local addresses, and the spy proves the app never spawned the file to ask its version.
 */
final class ToolPathWebWritableLocationsTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use PinsATemporaryDataRoot;

    private string|false $originalPath = false;
    private string $media = '';

    protected function setUp(): void
    {
        $this->pinTemporaryDataRoot();
        $this->media = $this->createTemporaryDirectory('web-writable-library');
        $this->originalPath = getenv('PATH');
        putenv('PATH=' . $this->createTemporaryDirectory('tool-path-empty'));
    }

    protected function tearDown(): void
    {
        putenv($this->originalPath === false ? 'PATH' : 'PATH=' . $this->originalPath);
        $this->unpinTemporaryDataRoot();
    }

    /** @return iterable<string, array{string}> */
    public static function webWritable(): iterable
    {
        yield 'a library folder, where Upload Files and Import Files land' => ['{media}/Film (2020)'];
        yield 'a task output folder in a library' => ['{media}/.tabularr-output'];
        yield 'a library trash folder' => ['{media}/.trash'];
        yield 'the temp directory' => ['{root}/temp'];
        yield 'the transcode directory' => ['{root}/transcode'];
        yield 'the backup directory' => ['{root}/backups'];
        yield 'the log directory' => ['{root}/logs'];
        yield 'the runtime directory, where subtitle uploads stage' => ['{root}/runtime/received'];
        yield 'the image cache' => ['{root}/cache'];
        yield 'the support exports' => ['{root}/support'];
        yield 'the Export Table View as CSV files' => ['{root}/exports'];
        yield 'the tasks folder' => ['{root}/tasks'];
        yield 'the scripts folder' => ['{root}/scripts'];
        yield 'the system temp folder' => ['{temp}'];
    }

    #[DataProvider('webWritable')]
    public function testAProgramThereIsRefusedAndNeverStarted(string $folder): void
    {
        $folder = strtr($folder, ['{media}' => $this->media, '{root}' => AppDataRoot::resolve(), '{temp}' => $this->createTemporaryDirectory('tool-path-planted')]);
        if (!is_dir($folder)) {
            mkdir($folder, 0o777, true);
        }
        $planted = $folder . '/ffmpeg' . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        file_put_contents($planted, "#!/bin/sh\nexit 0\n");
        chmod($planted, 0o755);

        try {
            $this->assertRefused($planted);
        } finally {
            @unlink($planted);
        }
    }

    public function testAProgramOutsideEveryKnownLocationIsStillRefused(): void
    {
        $folder = $this->createTemporaryDirectory('a-library-that-was-removed');
        $planted = $folder . '/ffmpeg' . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        file_put_contents($planted, "#!/bin/sh\nexit 0\n");
        chmod($planted, 0o755);

        $this->assertRefused($planted);
    }

    /** A hand-listed folder is the way a custom location keeps working. */
    public function testTheSameProgramRunsOnceAPersonListsItsFolder(): void
    {
        $folder = $this->createTemporaryDirectory('tools-by-hand');
        $tool = $folder . '/my-ffmpeg' . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        file_put_contents($tool, "#!/bin/sh\nexit 0\n");
        chmod($tool, 0o755);

        $spy = $this->spy();
        $settings = $this->settings($tool, [$folder]);
        $availability = ToolAvailabilityFactory::over($settings, ManagedTools::none(), $spy);

        self::assertSame((string) realpath($tool), str_replace('/', DIRECTORY_SEPARATOR, (string) $availability->locate(ExternalTool::Ffmpeg)));
        self::assertSame(1, $spy->calls);
    }

    private function assertRefused(string $planted): void
    {
        $spy = $this->spy();
        $settings = $this->settings($planted, []);
        $availability = ToolAvailabilityFactory::over($settings, ManagedTools::none(), $spy);
        $locator = new ToolLocator($settings, ManagedTools::none(), []);

        self::assertNotNull($locator->refusal(ExternalTool::Ffmpeg, $planted));
        self::assertNull($locator->locateCandidate(ExternalTool::Ffmpeg, $planted));
        self::assertNull($availability->location(ExternalTool::Ffmpeg));
        self::assertStringContainsString('tools.trusted_folders', $availability->unavailableReason(ExternalTool::Ffmpeg));
        self::assertSame(0, $spy->calls, 'The refused file was started to ask its version.');

        // The command a caller with no pre-flight would spawn names neither the file nor the tool on PATH.
        self::assertSame(ToolPathResolver::neverRuns(ExternalTool::Ffmpeg), (new ToolPathResolver($settings, $availability))->path(ExternalTool::Ffmpeg));
    }

    /** @param list<string> $trusted */
    private function settings(string $path, array $trusted): ToolPathSettings
    {
        $config = $this->createTemporaryDirectory('tool-path-config') . '/config.json';
        file_put_contents($config, (string) json_encode([
            'schema_version' => 2,
            'global_config'  => ['tools.ffmpeg_path' => $path, 'tools.trusted_folders' => $trusted],
        ], JSON_UNESCAPED_SLASHES));

        return new ToolPathSettings(new \App\Config\Config([], $config));
    }

    /** @return ToolIdentityCheck&object{calls: int} */
    private function spy(): ToolIdentityCheck
    {
        return new class implements ToolIdentityCheck {
            public int $calls = 0;

            public function mismatch(ExternalTool $tool, string $path): ?string
            {
                $this->calls++;

                return null;
            }
        };
    }
}
