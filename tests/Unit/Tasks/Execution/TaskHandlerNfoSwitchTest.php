<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\NfoWriteGate;
use App\Core\Models\LogLevel;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Metadata\WriteNfoFiles;
use App\Tasks\User\Metadata\WritePlexmatchFiles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\BuildsLaunchDoors;

/**
 * While Allow Tabularr to Write NFO Files is off, Write NFO Files is refused at every door that starts it,
 * before a job exists, with the sentence that names the setting and its page. Other tasks start as before.
 */
#[AllowMockObjectsWithoutExpectations]
final class TaskHandlerNfoSwitchTest extends TestCase
{
    use BuildsLaunchDoors;

    private const string ROOT = '/media/Movies';

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function doors(): iterable
    {
        foreach (self::launchInputs(new TaskRegistry()->keyFor(WriteNfoFiles::class), [self::ROOT . '/Alien (1979)/Alien (1979).mkv']) as $door => $input) {
            yield $door => [$input];
        }
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('doors')]
    public function testEveryDoorRefusesWriteNfoFilesWhileTheSwitchIsOff(array $input): void
    {
        $result = $this->launchHandler($this->config(false), [self::ROOT])->launch($input);

        self::assertTrue($result->isFailure(), 'The launch was not refused.');
        self::assertSame(NfoWriteGate::taskRefusal('Write NFO Files'), $result->getMessage());
        self::assertSame(LogLevel::Warning, $result->getLogLevel(), 'A refused schedule or trigger leaves one Events row.');
        self::assertSame([], $this->createdJobs, 'A refused launch creates no job.');
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('doors')]
    public function testEveryDoorStartsItWhileTheSwitchIsOn(array $input): void
    {
        $result = $this->launchHandler($this->config(true), [self::ROOT])->launch($input);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(1, $this->createdJobs);
    }

    public function testAnotherTaskStartsWhileTheSwitchIsOff(): void
    {
        $result = $this->launchHandler($this->config(false), [self::ROOT])->launch([
            'task_key' => new TaskRegistry()->keyFor(WritePlexmatchFiles::class),
            'target_paths' => [self::ROOT . '/Alien (1979)/Alien (1979).mkv'],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    private function config(bool $nfoWriting): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(0);
        $config->method('settingBool')->willReturnCallback(static fn(string $key): bool => $key === NfoWriteGate::SETTING ? $nfoWriting : SettingsRegistry::defaultBool($key));

        return $config;
    }
}
