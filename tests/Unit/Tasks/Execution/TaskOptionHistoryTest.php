<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Utils\Cast;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Tasks/Execution/TaskOptionHistory.php
 *
 * What every option declares it was before is read for every saved set of options, so each
 * declaration must hold: an earlier name is never a name an option has now, a value it reads as
 * is one the option takes, and each changed default names a version this code has reached.
 */
final class TaskOptionHistoryTest extends TestCase
{
    public function testEveryDeclarationOfEveryTaskHolds(): void
    {
        $versions = [];
        $checked = 0;
        foreach ($this->fieldSets() as $owner => $fields) {
            $current = [];
            foreach ($fields as $field) {
                $current[Cast::toString($field['key'] ?? '')] = true;
            }
            foreach ($fields as $field) {
                $key = Cast::toString($field['key'] ?? '');
                $where = $owner . ' option ' . $key;
                foreach (self::map($field['earlier_keys'] ?? []) as $earlier => $reading) {
                    self::assertArrayNotHasKey($earlier, $current, $where . ' declares an earlier name another option has now, so a saved value of that option would move.');
                    if (is_array($reading)) {
                        self::assertSame(['off', 'on'], self::sortedKeys($reading), $where . ' reads a switch as on and off.');
                        foreach ($reading as $value) {
                            self::assertTrue(self::takes($field, $value), $where . ' reads an earlier switch as "' . Cast::toString($value) . '", which it does not take.');
                        }
                    } else {
                        self::assertContains($reading, [TaskOptionHistory::SAME, TaskOptionHistory::NONE], $where);
                    }
                    $checked++;
                }
                foreach (self::map($field['earlier_values'] ?? []) as $earlier => $now) {
                    self::assertTrue(self::takes($field, $now), $where . ' reads "' . $earlier . '" as a value it does not take.');
                    self::assertFalse(self::takes($field, $earlier) && self::hasChoices($field), $where . ' still offers "' . $earlier . '", which it reads as another value.');
                    $checked++;
                }
                foreach (is_array($field['earlier_defaults'] ?? null) ? $field['earlier_defaults'] : [] as $change) {
                    self::assertIsArray($change, $where);
                    $version = Cast::toInt($change['version'] ?? 0);
                    self::assertGreaterThanOrEqual(1, $version, $where . ' names the version that changed the default.');
                    self::assertLessThanOrEqual(TaskOptionHistory::VERSION, $version, $where . ' names a version TaskOptionHistory::VERSION has not reached, so no saved set reads as older.');
                    self::assertArrayHasKey('value', $change, $where . ' names the old default.');
                    self::assertContains($change['saved'] ?? null, [TaskOptionHistory::FOLLOW, TaskOptionHistory::KEEP], $where);
                    $versions[] = $version;
                    $checked++;
                }
            }
        }

        self::assertGreaterThan(0, $checked, 'Finished Output declares the Auto-accept Output switch, so at least one declaration is read.');
        self::assertSame(TaskOptionHistory::VERSION, $versions === [] ? 0 : max($versions), 'TaskOptionHistory::VERSION is the version of the newest changed default.');
    }

    /** @return iterable<string, list<array<string, mixed>>> */
    private function fieldSets(): iterable
    {
        $master = array_map(static fn(array $field): array => Cast::toStringKeyedArray($field), MasterOptions::SCHEMA);
        yield 'Master' => $master;
        foreach ((new TaskRegistry())->all() as $definition) {
            $fields = [];
            foreach ($definition->getDeclaredOptionsSchema() as $field) {
                if (is_array($field)) {
                    $fields[] = Cast::toStringKeyedArray($field);
                }
            }
            $masterFields = array_map(static fn(array $field): array => Cast::toStringKeyedArray($field), $definition->getDeclaredMasterOptionsSchema());
            yield $definition->getLabel() => [...$fields, ...$masterFields];
        }
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        return is_array($value) ? Cast::toStringKeyedArray($value) : [];
    }

    /**
     * @param array<array-key, mixed> $map
     * @return list<string>
     */
    private static function sortedKeys(array $map): array
    {
        $keys = array_map('strval', array_keys($map));
        sort($keys);

        return $keys;
    }

    /** @param array<string, mixed> $field */
    private static function hasChoices(array $field): bool
    {
        return is_array($field['options'] ?? null) && $field['options'] !== [];
    }

    /**
     * Whether the field takes the value: one of its choices when it lists them, any value otherwise.
     *
     * @param array<string, mixed> $field
     */
    private static function takes(array $field, mixed $value): bool
    {
        if (!self::hasChoices($field)) {
            return true;
        }
        foreach (Cast::toList($field['options']) as $choice) {
            $choiceValue = is_array($choice) ? ($choice['value'] ?? null) : $choice;
            if (Cast::toString($choiceValue) === Cast::toString($value)) {
                return true;
            }
        }

        return false;
    }
}
