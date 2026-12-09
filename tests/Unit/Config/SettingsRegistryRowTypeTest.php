<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\SettingsRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Keeps PHPStan checking every field of every setting row, however many settings the
 * registry holds.
 *
 * PHPStan infers a constant array's shape row by row only up to 256 rows, the limit
 * ConstantArrayTypeBuilder::ARRAY_COUNT_LIMIT names, and reads a longer one as a plain array
 * of scalars, in which a misused field passes with no error. The registry therefore keeps its
 * rows in several private lists below that limit, each returned through a method that declares
 * the SettingDefinition row type, and every reader takes the joined rows from
 * {@see SettingsRegistry::definitions()}. These tests fail when a list grows past the limit,
 * when a list is read without its typed method, or when two lists declare the same key, which
 * the join would drop without a word.
 */
final class SettingsRegistryRowTypeTest extends TestCase
{
    /** The most rows whose shapes PHPStan infers one by one in a constant array. */
    private const int PHPSTAN_ROW_LIMIT = 256;

    public function testNoListOfSettingRowsHoldsMoreRowsThanPHPStanTypesOneByOne(): void
    {
        foreach (self::rowLists() as $name => $rows) {
            self::assertLessThanOrEqual(
                self::PHPSTAN_ROW_LIMIT,
                count($rows),
                sprintf(
                    'SettingsRegistry::%s holds %d setting rows, and PHPStan stops checking each row\'s fields past %d. '
                    . 'Split it into two lists, each returned through a method with @return array<string, SettingDefinition>.',
                    $name,
                    count($rows),
                    self::PHPSTAN_ROW_LIMIT,
                ),
            );
        }
    }

    public function testEveryListOfSettingRowsIsPrivateAndReadOnlyThroughItsTypedMethod(): void
    {
        $source = (string) file_get_contents((string) (new \ReflectionClass(SettingsRegistry::class))->getFileName());

        foreach (array_keys(self::rowLists()) as $name) {
            $constant = new \ReflectionClassConstant(SettingsRegistry::class, $name);
            self::assertTrue($constant->isPrivate(), sprintf('SettingsRegistry::%s is read outside its typed method, so it must be private.', $name));

            $typedReturn = '/\/\*\* @return array<string, SettingDefinition> \*\/\s+private static function \w+\(\): array\s+\{\s+return self::'
                . preg_quote($name, '/') . ';\s+\}/';
            self::assertMatchesRegularExpression($typedReturn, $source, sprintf(
                'SettingsRegistry::%s needs a method with @return array<string, SettingDefinition> that returns it, '
                . 'because that return type is what makes PHPStan check each of its rows.',
                $name,
            ));
            self::assertSame(1, preg_match_all('/self::' . preg_quote($name, '/') . '\b/', $source), sprintf(
                'SettingsRegistry::%s is read somewhere other than its typed method.',
                $name,
            ));
        }
    }

    public function testDefinitionsHoldsEveryRowOfEveryListAndNoKeyIsInTwoLists(): void
    {
        $count = 0;
        foreach (self::rowLists() as $name => $rows) {
            $count += count($rows);
            foreach ($rows as $key => $row) {
                self::assertSame($row, SettingsRegistry::definitions()[$key] ?? null, sprintf(
                    'The row for %s in SettingsRegistry::%s is not the row definitions() returns, so another list declares the same key.',
                    $key,
                    $name,
                ));
            }
        }

        self::assertSame($count, count(SettingsRegistry::definitions()));
    }

    /**
     * Every constant on the registry whose value is a list of setting rows, keyed by the
     * constant's name.
     *
     * @return array<string, array<array-key, mixed>>
     */
    private static function rowLists(): array
    {
        $lists = [];
        foreach ((new \ReflectionClass(SettingsRegistry::class))->getReflectionConstants() as $constant) {
            $value = $constant->getValue();
            if (is_array($value) && $value !== [] && array_filter($value, self::isSettingRow(...)) === $value) {
                $lists[$constant->getName()] = $value;
            }
        }
        self::assertNotSame([], $lists, 'SettingsRegistry declares no list of setting rows.');

        return $lists;
    }

    private static function isSettingRow(mixed $row): bool
    {
        return is_array($row) && isset($row['type'], $row['category'], $row['store']) && array_key_exists('default', $row);
    }
}
