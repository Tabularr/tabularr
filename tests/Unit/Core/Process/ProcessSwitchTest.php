<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Background\BackgroundSupervisor;
use App\Core\Process\ProcessSwitch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** An install sets none of the switches, so an unset variable leaves every part on. */
final class ProcessSwitchTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach (ProcessSwitch::cases() as $switch) {
            putenv($switch->value);
        }
        parent::tearDown();
    }

    public function testAnUnsetVariableLeavesThePartOn(): void
    {
        foreach (ProcessSwitch::cases() as $switch) {
            putenv($switch->value);
            self::assertFalse($switch->isOff(), $switch->value);
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function values(): array
    {
        return [
            'one'            => ['1', true],
            'yes'            => ['yes', true],
            'zero'           => ['0', false],
            'false'          => ['false', false],
            'false in caps'  => [' FALSE ', false],
            'blank'          => [' ', false],
        ];
    }

    #[DataProvider('values')]
    public function testEverySwitchReadsItsValueTheSameWay(string $value, bool $off): void
    {
        foreach (ProcessSwitch::cases() as $switch) {
            putenv($switch->value . '=' . $value);
            self::assertSame($off, $switch->isOff(), $switch->value);
        }
    }

    /** One switch never answers for another, so a preview can allow requests and no job. */
    public function testASwitchReadsItsOwnVariable(): void
    {
        foreach (ProcessSwitch::cases() as $switch) {
            putenv($switch->value);
        }
        putenv('APP_DISABLE_JOBS=1');

        self::assertTrue(ProcessSwitch::Jobs->isOff());
        self::assertFalse(ProcessSwitch::OutboundRequests->isOff());
        self::assertFalse(ProcessSwitch::BackgroundRunner->isOff());
    }

    public function testARefusalNamesItsVariable(): void
    {
        foreach (ProcessSwitch::cases() as $switch) {
            self::assertStringContainsString($switch->value, $switch->refusal());
        }
        self::assertSame(BackgroundSupervisor::DISABLED_SUMMARY, ProcessSwitch::BackgroundRunner->refusal());
    }
}
