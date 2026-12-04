<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\ClaimCodeSwitch;
use App\Config\SettingsRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The claim code is off unless the environment variable or config.json turns it on, and a
 * variable that is not empty wins, so any value but the four words for off turns it on.
 */
final class ClaimCodeSwitchTest extends TestCase
{
    private string|false $before = false;

    protected function setUp(): void
    {
        $this->before = getenv(ClaimCodeSwitch::ENV_VAR);
        putenv(ClaimCodeSwitch::ENV_VAR);
    }

    protected function tearDown(): void
    {
        putenv(ClaimCodeSwitch::ENV_VAR . ($this->before === false ? '' : '=' . $this->before));
    }

    public function testItIsOffByDefault(): void
    {
        self::assertFalse(SettingsRegistry::defaultBool(ClaimCodeSwitch::SETTING));
        self::assertFalse(ClaimCodeSwitch::decide(null));
        self::assertFalse((new ClaimCodeSwitch(static fn(): mixed => null))->isOn());
    }

    /** A variable that is not set is no answer, so a stored on stays on. */
    public function testAStoredOnHoldsWhenTheVariableIsNotSet(): void
    {
        self::assertFalse(getenv(ClaimCodeSwitch::ENV_VAR));
        self::assertTrue(ClaimCodeSwitch::decide(true));
        self::assertTrue((new ClaimCodeSwitch(static fn(): bool => true))->isOn());
    }

    /** @return list<array{string, mixed, bool}> */
    public static function variableAndStored(): array
    {
        return [
            ['1', null, true],
            ['TRUE', null, true],
            [' yes ', false, true],
            ['On', false, true],
            ['0', true, false],
            ['false', true, false],
            ['No', true, false],
            ['off', true, false],
            // An empty variable leaves the stored value in charge.
            ['', true, true],
            ['', null, false],
            ['   ', true, true],
            ['   ', null, false],
            // Any other value turns the claim code on, because a person who set it wants the code.
            ['enabled', true, true],
            ['enabled', null, true],
            ['enabled', false, true],
            ['1 # on', null, true],
            ['2', false, true],
            ['-1', false, true],
            ['off # for now', false, true],
            ['nein', false, true],
            ["\e[31m", null, true],
        ];
    }

    #[DataProvider('variableAndStored')]
    public function testAVariableThatIsNotEmptyWinsAndOnlyTheWordsForOffTurnItOff(string $variable, mixed $stored, bool $on): void
    {
        putenv(ClaimCodeSwitch::ENV_VAR . '=' . $variable);

        self::assertSame($on, ClaimCodeSwitch::decide($stored));
    }

    /**
     * A value that is not one of the eight words is handed back for the line in the start's
     * output, without what a terminal would act on.
     */
    public function testAValueOutsideTheWordsIsHandedBackAsPrintableText(): void
    {
        self::assertNull(ClaimCodeSwitch::unlistedVariable());
        foreach (['', '  ', '1', ' OFF ', 'yes', 'No'] as $listed) {
            putenv(ClaimCodeSwitch::ENV_VAR . '=' . $listed);
            self::assertNull(ClaimCodeSwitch::unlistedVariable(), $listed);
        }

        putenv(ClaimCodeSwitch::ENV_VAR . '= 1 # on ');
        self::assertSame('1 # on', ClaimCodeSwitch::unlistedVariable());
        putenv(ClaimCodeSwitch::ENV_VAR . "=a\e[31m\"b\u{e9}");
        self::assertSame('a?[31m?b??', ClaimCodeSwitch::unlistedVariable());
        putenv(ClaimCodeSwitch::ENV_VAR . '=' . str_repeat('x', 200));
        self::assertSame(str_repeat('x', 40), ClaimCodeSwitch::unlistedVariable());
    }

    /** @return list<array{mixed, bool}> */
    public static function storedValues(): array
    {
        return [[true, true], [false, false], ['1', true], ['0', false], [1, true], [0, false], ['', false], [[], false], [1.0, false]];
    }

    #[DataProvider('storedValues')]
    public function testAStoredValueIsReadAsConfigJsonHoldsIt(mixed $stored, bool $on): void
    {
        self::assertSame($on, ClaimCodeSwitch::decide($stored));
    }
}
