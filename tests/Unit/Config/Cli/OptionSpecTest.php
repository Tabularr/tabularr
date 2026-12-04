<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Cli;

use App\Config\Cli\OptionSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see OptionSpec::isRepeatable} and {@see OptionSpec::isPath}. The two type
 * predicates {@see \App\Config\Cli\CliArgsParser} uses to decide whether a flag accumulates
 * into a list and whether its values are filesystem paths. Both are driven off the
 * {@see OptionSpec}'s `type`, so the matrix is asserted across every TYPE_* constant.
 */
final class OptionSpecTest extends TestCase
{
    private function specOfType(string $type): OptionSpec
    {
        return new OptionSpec(
            cliKey: 'x',
            overrideKey: 'x',
            type: $type,
            apply: null,
            helpArg: '<x>',
            helpText: 'help',
        );
    }

    #[DataProvider('typeExpectations')]
    public function testIsRepeatable(string $type, bool $repeatable, bool $path): void
    {
        self::assertSame($repeatable, $this->specOfType($type)->isRepeatable());
    }

    #[DataProvider('typeExpectations')]
    public function testIsPath(string $type, bool $repeatable, bool $path): void
    {
        self::assertSame($path, $this->specOfType($type)->isPath());
    }

    /**
 * @return array<string, array{string, bool, bool}>
 */
    public static function typeExpectations(): array
    {
        return [
            // type, isRepeatable, isPath
            'bool'            => [OptionSpec::TYPE_BOOL,            false, false],
            'int'             => [OptionSpec::TYPE_INT,             false, false],
            'string'          => [OptionSpec::TYPE_STRING,          false, false],
            'repeatable'      => [OptionSpec::TYPE_REPEATABLE,      true,  false],
            'path-repeatable' => [OptionSpec::TYPE_PATH_REPEATABLE, true,  true],
        ];
    }
}
