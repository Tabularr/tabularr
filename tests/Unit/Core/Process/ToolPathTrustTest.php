<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathTrust;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What proves an administrator chose a program. The write permission and the steps to a path are
 * handed in, so the POSIX rule is proved on every host.
 */
final class ToolPathTrustTest extends TestCase
{
    private string|false $originalPath = false;

    protected function setUp(): void
    {
        $this->originalPath = getenv('PATH');
        putenv('PATH=/on-path/bin');
    }

    protected function tearDown(): void
    {
        putenv($this->originalPath === false ? 'PATH' : 'PATH=' . $this->originalPath);
    }

    /** @return iterable<string, array{ExternalTool, string, bool}> */
    public static function names(): iterable
    {
        yield 'the name' => [ExternalTool::Ffmpeg, '/opt/ffmpeg/ffmpeg', true];
        yield 'a Windows program' => [ExternalTool::Ffmpeg, 'C:\\Tools\\FFMPEG.EXE', true];
        yield 'a version' => [ExternalTool::Ffmpeg, '/usr/bin/ffmpeg-7.1', true];
        yield 'a version with no separator' => [ExternalTool::Ffmpeg, '/usr/bin/ffmpeg7', true];
        yield 'mixed case on MediaInfo' => [ExternalTool::MediaInfo, 'C:/Tools/MediaInfo.exe', true];
        yield 'a bare name' => [ExternalTool::MkvMerge, 'mkvmerge', true];
        yield 'an interpreter' => [ExternalTool::Ffmpeg, '/usr/bin/python3', false];
        yield 'a shell' => [ExternalTool::Ffmpeg, '/bin/sh', false];
        yield 'another tool' => [ExternalTool::Ffmpeg, '/usr/bin/ffprobe', false];
        yield 'a name that starts like the tool' => [ExternalTool::Ffmpeg, '/usr/bin/ffmpeg-evil', false];
        yield 'a script extension' => [ExternalTool::Ffmpeg, '/usr/bin/ffmpeg.php', false];
        yield 'a proc entry' => [ExternalTool::Ffmpeg, '/proc/self/exe', false];
    }

    #[DataProvider('names')]
    public function testAProgramMustCarryTheToolName(ExternalTool $tool, string $typed, bool $carries): void
    {
        self::assertSame($carries, ToolPathTrust::carriesTheToolName($tool, $typed));
    }

    public function testAnAccountThatCannotChangeTheFileProvesAChoice(): void
    {
        self::assertNull($this->posix([])->refusal(ExternalTool::Ffmpeg, '/opt/ffmpeg/ffmpeg', '/opt/ffmpeg/ffmpeg'));
    }

    /** @return iterable<string, array{string}> */
    public static function writableSteps(): iterable
    {
        yield 'the file' => ['/opt/ffmpeg/ffmpeg'];
        yield 'its folder' => ['/opt/ffmpeg'];
        yield 'a folder above it' => ['/opt'];
    }

    #[DataProvider('writableSteps')]
    public function testAnyStepTheAccountCanChangeIsRefused(string $writable): void
    {
        $refusal = $this->posix([$writable])->refusal(ExternalTool::Ffmpeg, '/opt/ffmpeg/ffmpeg', '/opt/ffmpeg/ffmpeg');

        self::assertNotNull($refusal);
        self::assertStringContainsString('tools.trusted_folders', $refusal);
    }

    /** A link in an unwritable folder that passes through a writable one can be re-aimed. */
    public function testALinkThroughAWritableFolderIsRefused(): void
    {
        $trust = new ToolPathTrust(
            [],
            false,
            static fn(string $path): bool => $path === '/srv/media',
            static fn(string $path): array => ['/', '/usr', '/usr/bin', '/srv', '/srv/media', '/usr/bin/ffmpeg-real'],
        );

        self::assertNotNull($trust->refusal(ExternalTool::Ffmpeg, '/usr/bin/ffmpeg', '/usr/bin/ffmpeg-real'));
    }

    public function testALinkThatCannotBeReadIsRefused(): void
    {
        $trust = new ToolPathTrust([], false, static fn(string $path): bool => false, static fn(string $path): ?array => null);

        self::assertNotNull($trust->refusal(ExternalTool::Ffmpeg, '/usr/bin/ffmpeg', '/usr/bin/ffmpeg'));
    }

    public function testAnInterpreterIsRefusedThoughTheAccountCannotChangeIt(): void
    {
        $refusal = $this->posix([])->refusal(ExternalTool::Ffmpeg, '/usr/bin/python3', '/usr/bin/python3');

        self::assertNotNull($refusal);
        self::assertStringContainsString('not named ffmpeg', $refusal);
    }

    public function testAFolderListedByHandAllowsAnyProgramInIt(): void
    {
        $trust = new ToolPathTrust(['/srv/tools'], false, static fn(string $path): bool => true, self::steps(...));

        self::assertNull($trust->refusal(ExternalTool::Ffmpeg, '/srv/tools/my-wrapper.sh', '/srv/tools/my-wrapper.sh'));
        self::assertNull($trust->refusal(ExternalTool::Ffmpeg, '/SRV/TOOLS/ffmpeg', '/srv/tools/ffmpeg'));
    }

    public function testALinkOutOfAListedFolderIsNotTrustedForTheListing(): void
    {
        $trust = new ToolPathTrust(['/srv/tools'], false, static fn(string $path): bool => true, self::steps(...));

        self::assertNotNull($trust->refusal(ExternalTool::Ffmpeg, '/srv/tools/ffmpeg', '/srv/media/ffmpeg'));
    }

    public function testAListedFolderDoesNotCoverANameThatOnlyStartsLikeIt(): void
    {
        $trust = new ToolPathTrust(['/srv/tools'], false, static fn(string $path): bool => true, self::steps(...));

        self::assertNotNull($trust->refusal(ExternalTool::Ffmpeg, '/srv/tools-old/ffmpeg', '/srv/tools-old/ffmpeg'));
    }

    public function testAFolderOnPathProvesAChoiceThoughTheAccountCanWriteIt(): void
    {
        $trust = new ToolPathTrust([], false, static fn(string $path): bool => true, self::steps(...));

        self::assertNull($trust->refusal(ExternalTool::Ffmpeg, '/on-path/bin/ffmpeg', '/on-path/bin/ffmpeg'));
        self::assertNull($trust->refusal(ExternalTool::Ffmpeg, 'ffmpeg', '/on-path/bin/ffmpeg'));
    }

    /**
     * Windows has `C:\\Windows` on PATH and the service writes `C:\\Windows\\Temp`, so a folder on PATH
     * vouches for what PATH can find and nothing below it.
     */
    public function testAFolderBelowOneOnPathProvesNothing(): void
    {
        // PATH is split on the host's separator, and on Linux and macOS that is the `:` of `C:`.
        $system = PHP_OS_FAMILY === 'Windows' ? 'C:/Windows' : '/opt/system';
        putenv('PATH=' . $system . PATH_SEPARATOR . '/on-path/bin');
        try {
            $trust = new ToolPathTrust([], true);
            self::assertNull($trust->refusal(ExternalTool::Ffmpeg, $system . '/ffmpeg.exe', $system . '/ffmpeg.exe'));
            self::assertNotNull($trust->refusal(ExternalTool::Ffmpeg, $system . '/Temp/ffmpeg.exe', $system . '/Temp/ffmpeg.exe'));
            self::assertNotNull($trust->refusal(ExternalTool::Ffmpeg, '/on-path/bin/below/ffmpeg', '/on-path/bin/below/ffmpeg'));

            $writable = new ToolPathTrust([], false, static fn(string $path): bool => true, self::steps(...));
            self::assertNotNull($writable->refusal(ExternalTool::Ffmpeg, '/on-path/bin/below/ffmpeg', '/on-path/bin/below/ffmpeg'));
        } finally {
            putenv('PATH=/on-path/bin');
        }
    }

    public function testAnAccountThatWritesEverywhereMustUseAFolderOfInstalledPrograms(): void
    {
        $trust = new ToolPathTrust([], true);

        self::assertNotNull($trust->refusal(ExternalTool::Ffmpeg, 'D:/Media/ffmpeg.exe', 'D:/Media/ffmpeg.exe'));
        self::assertNotNull($trust->refusal(ExternalTool::Ffmpeg, '/srv/media/ffmpeg', '/srv/media/ffmpeg'));
    }

    public function testARelativePathIsJudgedByWhereItLands(): void
    {
        $trust = new ToolPathTrust([], true);

        self::assertNotNull($trust->refusal(ExternalTool::Ffmpeg, 'media/ffmpeg', 'D:/Media/ffmpeg'));
    }

    /** @param list<string> $writable */
    private function posix(array $writable): ToolPathTrust
    {
        return new ToolPathTrust(
            [],
            false,
            static fn(string $path): bool => in_array($path, $writable, true),
            self::steps(...),
        );
    }

    /** @return list<string> */
    private static function steps(string $path): array
    {
        $steps = ['/'];
        $current = '';
        foreach (explode('/', trim($path, '/')) as $part) {
            $current .= '/' . $part;
            $steps[] = $current;
        }

        return $steps;
    }
}
