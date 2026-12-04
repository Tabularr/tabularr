<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Core\Logging\ConsoleOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The verdict that decides whether a process may echo at all.
 *
 * The interesting cases are the falsy spellings: a launcher (or a human debugging one)
 * that exports `APP_NO_CONSOLE=0` means "let me see the output", and reading that as
 * "silenced" because the string is non-empty would make the variable impossible to turn
 * back off without unsetting it.
 */
final class ConsoleOutputTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        putenv(ConsoleOutput::ENV_VAR);
        ConsoleOutput::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv(ConsoleOutput::ENV_VAR);
        ConsoleOutput::resetForTests();
        parent::tearDown();
    }

    public function testAnUnsetVariableLeavesTheConsoleAudible(): void
    {
        self::assertFalse(ConsoleOutput::isSilenced());
    }

    /**
     * @return list<array{string, bool}>
     */
    public static function spellings(): array
    {
        return [
            ['1', true],
            ['true', true],
            ['yes', true],
            ['TRUE', true],
            ['0', false],
            ['false', false],
            ['FALSE', false],
            ['', false],
            ['   ', false],
        ];
    }

    #[DataProvider('spellings')]
    public function testTheVariableIsReadForItsMeaningNotItsEmptiness(string $raw, bool $expected): void
    {
        putenv(ConsoleOutput::ENV_VAR . '=' . $raw);
        ConsoleOutput::resetForTests();

        self::assertSame($expected, ConsoleOutput::isSilenced());
    }

    /**
     * The sink is built once at boot from this verdict. If a later environment change
     * could flip it, the logger and its sink would disagree for the rest of the process.
     */
    public function testTheVerdictIsMemoizedForTheProcessLifetime(): void
    {
        putenv(ConsoleOutput::ENV_VAR . '=1');
        ConsoleOutput::resetForTests();
        self::assertTrue(ConsoleOutput::isSilenced());

        putenv(ConsoleOutput::ENV_VAR . '=0');

        self::assertTrue(ConsoleOutput::isSilenced(), 'The verdict must not change mid-process.');
    }
}
