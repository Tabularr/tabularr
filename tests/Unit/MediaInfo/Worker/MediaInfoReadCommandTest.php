<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Worker;

use App\Config\Config;
use App\Core\Process\CommandLine;
use App\MediaInfo\DetailedMediaInfoMode;
use App\MediaInfo\MediaInfoParseSpeed;
use App\MediaInfo\Worker\MediaInfoReadCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/** The mediainfo command one read runs, built for both platforms on whichever runs the suite. */
final class MediaInfoReadCommandTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * A configured mediainfo runs in place of the bare name, as one argument however many
     * spaces its folder holds. A quoted value would reach the loader with the quotes inside
     * the filename.
     */
    public function testAConfiguredMediaInfoRunsAsOneArgument(): void
    {
        $binary = $this->plantMediaInfo();
        $command = new MediaInfoReadCommand(
            ToolPaths::configured(['mediainfo' => $binary]),
            ToolAvailabilityFactory::configured(['mediainfo' => $binary]),
            $this->config(MediaInfoParseSpeed::Standard),
        );

        self::assertNull($command->unavailable());
        self::assertSame(
            [$binary, '--Output=JSON', '/films/a.mkv'],
            $command->forFile('/films/a.mkv', MediaInfoParseSpeed::Standard)->spawnArgv(false),
        );
    }

    /** @return iterable<string, array{MediaInfoParseSpeed, list<string>}> */
    public static function speeds(): iterable
    {
        yield 'Standard, as mediainfo has always been given it' => [MediaInfoParseSpeed::Standard, ['--Output=JSON', '/films/a.mkv']];
        yield 'Fast' => [MediaInfoParseSpeed::Fast, ['--Output=JSON', '--ParseSpeed=0', '/films/a.mkv']];
    }

    /**
     * Standard adds nothing, so a Standard read is the command every earlier read ran, and the
     * file the path names stays the last argument at every speed.
     *
     * @param list<string> $arguments
     */
    #[DataProvider('speeds')]
    public function testTheSpeedDecidesTheArgumentsBeforeThePath(MediaInfoParseSpeed $speed, array $arguments): void
    {
        $argv = $this->command(MediaInfoParseSpeed::Standard)->forFile('/films/a.mkv', $speed)->spawnArgv(false);

        self::assertSame(['mediainfo', ...$arguments], $argv);
    }

    /** The setting is read each time, so a change reaches the next read without a restart. */
    public function testTheSpeedIsReadFromTheSettingEachTimeItIsAsked(): void
    {
        $stored = [DetailedMediaInfoMode::Automatic->value, DetailedMediaInfoMode::DuringTheScan->value];
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(static function () use (&$stored): string {
            return array_shift($stored) ?? '';
        });
        $command = new MediaInfoReadCommand(ToolPaths::offPath(), ToolAvailabilityFactory::configured([]), $config);

        self::assertSame([MediaInfoParseSpeed::Fast, MediaInfoParseSpeed::Standard], [$command->parseSpeed(), $command->parseSpeed()]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function longWindowsPaths(): iterable
    {
        $name = str_repeat('Long Folder Name ', 16) . '/A Film (2019).mkv';
        yield 'a drive' => ['D:/Media/' . $name, '\\\\?\\D:\\Media\\' . str_replace('/', '\\', $name)];
        yield 'a share' => ['//nas/media/' . $name, '\\\\?\\UNC\\nas\\media\\' . str_replace('/', '\\', $name)];
    }

    /**
     * A Windows path past MAX_PATH reaches mediainfo in the spelling it opens, the long-path
     * prefix, because mediainfo opens the stored spelling as nothing.
     */
    #[DataProvider('longWindowsPaths')]
    public function testAWindowsPathPastMaxPathReachesMediaInfoInTheSpellingItOpens(string $stored, string $spelled): void
    {
        $argv = $this->command(MediaInfoParseSpeed::Standard)->forFile($stored, MediaInfoParseSpeed::Standard)->spawnArgv(true);

        self::assertSame(['mediainfo', '--Output=JSON', $spelled], $argv);
    }

    /** Linux has no MAX_PATH to spell around, so a long path reaches mediainfo as stored. */
    public function testALongPathReachesMediaInfoAsStoredOffWindows(): void
    {
        $stored = '/media/' . str_repeat('Long Folder Name ', 16) . '/A Film (2019).mkv';

        $argv = $this->command(MediaInfoParseSpeed::Standard)->forFile($stored, MediaInfoParseSpeed::Standard)->spawnArgv(false);

        self::assertSame(['mediainfo', '--Output=JSON', $stored], $argv);
    }

    /** A stand-in program runs where mediainfo is missing, and is what a read starts. */
    public function testAStandInRunsWhereMediaInfoIsMissing(): void
    {
        $missing = __DIR__ . '/no-such-directory/mediainfo';
        $command = new MediaInfoReadCommand(
            ToolPaths::configured(['mediainfo' => $missing]),
            ToolAvailabilityFactory::configured(['mediainfo' => $missing]),
            $this->config(MediaInfoParseSpeed::Standard),
            CommandLine::create('php')->with('stand-in.php'),
        );

        self::assertNull($command->unavailable());
        self::assertSame(
            ['php', 'stand-in.php', '--Output=JSON', '/films/a.mkv'],
            $command->forFile('/films/a.mkv', MediaInfoParseSpeed::Standard)->spawnArgv(false),
        );
    }

    private function command(MediaInfoParseSpeed $speed): MediaInfoReadCommand
    {
        return new MediaInfoReadCommand(ToolPaths::offPath(), ToolAvailabilityFactory::configured([]), $this->config($speed));
    }

    private function config(MediaInfoParseSpeed $speed): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturn(($speed === MediaInfoParseSpeed::Standard ? DetailedMediaInfoMode::DuringTheScan : DetailedMediaInfoMode::Automatic)->value);

        return $config;
    }

    /** A real program in a folder with a space, in its canonical spelling. */
    private function plantMediaInfo(): string
    {
        $folder = $this->createTemporaryDirectory('media-tools') . '/media tools';
        mkdir($folder);
        $binary = $folder . '/mediainfo' . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        file_put_contents($binary, '');
        chmod($binary, 0o755);

        return (string) realpath($binary);
    }
}
