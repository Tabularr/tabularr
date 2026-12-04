<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\ListenScope;
use App\Config\SettingsRegistry;
use PHPUnit\Framework\TestCase;

final class ListenScopeTest extends TestCase
{
    public function testStoredValuesParseIgnoringCaseAndSpace(): void
    {
        self::assertSame(ListenScope::Network, ListenScope::fromSetting(' Network '));
        self::assertSame(ListenScope::ThisComputer, ListenScope::fromSetting('this_computer'));
    }

    /** A typo cannot open the port, because it falls back to the registry default. */
    public function testAnUnknownValueFallsBackToThisComputer(): void
    {
        self::assertSame('this_computer', SettingsRegistry::defaultFor(ListenScope::SETTING));
        self::assertSame(ListenScope::ThisComputer, ListenScope::fromSetting('everywhere'));
        self::assertSame(ListenScope::ThisComputer, ListenScope::fromSetting(''));
    }

    public function testEachOptionHasAName(): void
    {
        self::assertSame('This Computer Only', ListenScope::ThisComputer->label());
        self::assertSame('Any Device on the Network', ListenScope::Network->label());
    }
}
