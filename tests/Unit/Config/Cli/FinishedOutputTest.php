<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Cli;

use App\Config\Cli\FinishedOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Config/Cli/FinishedOutput.php
 *
 * A task takes the stricter of its own Finished Output and the setting, so Always Wait means always,
 * and a value that equals the task's default was chosen by nobody.
 */
final class FinishedOutputTest extends TestCase
{
    /** @return iterable<string, array{string|null, string, FinishedOutput}> */
    public static function ownValues(): iterable
    {
        yield 'no own value follows Install' => [null, 'install', FinishedOutput::Install];
        yield 'no own value follows Always Wait' => [null, 'always-wait', FinishedOutput::AlwaysWait];
        yield 'a task that waits when unsure under Install' => ['wait-when-unsure', 'install', FinishedOutput::WaitWhenUnsure];
        yield 'a task that waits when unsure under Always Wait' => ['wait-when-unsure', 'always-wait', FinishedOutput::AlwaysWait];
        yield 'a task that always waits under Install' => ['always-wait', 'install', FinishedOutput::AlwaysWait];
        yield 'a task that always waits under Wait When Unsure' => ['always-wait', 'wait-when-unsure', FinishedOutput::AlwaysWait];
        yield 'a setting that names no choice reads as Install' => ['wait-when-unsure', 'later', FinishedOutput::WaitWhenUnsure];
    }

    #[DataProvider('ownValues')]
    public function testTheStricterOfTheTasksValueAndTheSettingHolds(?string $own, string $setting, FinishedOutput $expected): void
    {
        $declared = ['delay_seconds' => 3] + ($own === null ? [] : [FinishedOutput::OPTION => $own]);

        self::assertSame($expected, FinishedOutput::defaultOf($declared, $setting));
        $under = FinishedOutput::underSetting($declared, $setting);
        self::assertSame(3, $under['delay_seconds']);
        self::assertSame($own === null ? null : $expected->value, $under[FinishedOutput::OPTION] ?? null, 'A task that declares none goes on declaring none.');
    }

    public function testAValueThatEqualsTheDefaultIsLeftOutAndAnotherIsKept(): void
    {
        self::assertSame(['a' => 1], FinishedOutput::withoutDefault(['a' => 1, 'finished_output' => 'install'], FinishedOutput::Install));
        self::assertSame(['finished_output' => 'install'], FinishedOutput::withoutDefault(['finished_output' => 'install'], FinishedOutput::AlwaysWait));
        self::assertSame([], FinishedOutput::withoutDefault([], FinishedOutput::Install));
    }
}
