<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Cli;

use App\Config\Cli\OptionSpec;
use App\Config\Cli\OptionSpecRegistry;
use App\Config\CliOptions;
use PHPUnit\Framework\TestCase;

final class OptionSpecRegistryTest extends TestCase
{
    private OptionSpecRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new OptionSpecRegistry();
    }

    public function testCliKeysAreUnique(): void
    {
        $cliKeys = array_map(static fn(OptionSpec $s): string => $s->cliKey, $this->registry->all());
        $this->assertSame(array_values(array_unique($cliKeys)), $cliKeys, 'Duplicate cliKey in registry.');
    }

    /** A flag is its option key with dashes, so one name works on the command line, in the API, and in a preset. */
    public function testEveryFlagIsItsOptionKeyWithDashes(): void
    {
        foreach ($this->registry->all() as $spec) {
            if ($spec->overrideKey === null || in_array($spec->cliKey, ['dir', 'file'], true)) {
                continue;
            }
            self::assertSame(str_replace('_', '-', $spec->overrideKey), $spec->cliKey, $spec->overrideKey);
        }
    }

    /** Every master option of the Run Task panel is a flag of the same name. */
    public function testEveryMasterOptionHasItsFlag(): void
    {
        $flags = array_map(static fn(OptionSpec $s): string => $s->cliKey, $this->registry->all());
        foreach (\App\Tasks\Execution\Models\MasterOptions::keys() as $key) {
            self::assertContains(str_replace('_', '-', $key), $flags, $key);
        }
    }

    public function testOverrideKeysAreUnique(): void
    {
        $overrideKeys = array_values(array_filter(
            array_map(static fn(OptionSpec $s): ?string => $s->overrideKey, $this->registry->all()),
            static fn(?string $k): bool => $k !== null,
        ));
        $this->assertSame(array_values(array_unique($overrideKeys)), $overrideKeys, 'Duplicate overrideKey in registry.');
    }

    public function testParseOnlyOptionsHaveNoApplyOrOverrideKey(): void
    {
        // `option` is parse-only for a different reason than list/run: it is registered
        // solely so CliArgsParser accepts the flag (it exits(1) on an unknown option).
        // Its values are task options, not CliOptions, so they are read separately by
        // CliTaskRunner via TaskOptionArgParser. Hence no apply/overrideKey.
        // `outside-library` is per run and read by CliTaskRunner alone, for the same reason.
        foreach ($this->registry->all() as $spec) {
            if (in_array($spec->cliKey, ['list', 'run', 'option', 'outside-library'], true)) {
                $this->assertNull($spec->apply, "Parse-only option {$spec->cliKey} should have null apply.");
                $this->assertNull($spec->overrideKey, "Parse-only option {$spec->cliKey} should have null overrideKey.");
                continue;
            }
            $this->assertNotNull($spec->apply, "Option {$spec->cliKey} should have an apply closure.");
            $this->assertNotNull($spec->overrideKey, "Option {$spec->cliKey} should have an overrideKey.");
        }
    }

    public function testEveryApplyClosureRunsAgainstFreshCliOptions(): void
    {
        // Guards against a typo'd setter reference in any spec: applying a representative
        // value must not throw for any option that carries an apply closure (a wrong
        // setter name is an "undefined method" fatal that fails this test).
        $applied = 0;
        $withApply = 0;
        foreach ($this->registry->all() as $spec) {
            $apply = $spec->apply;
            if ($apply === null) {
                continue;
            }
            $withApply++;
            $options = new CliOptions();
            $value = match ($spec->type) {
                OptionSpec::TYPE_BOOL => true,
                OptionSpec::TYPE_INT => 3,
                OptionSpec::TYPE_STRING => 'x',
                default => ['a', 'b'],
            };
            $apply($options, $value);
            $applied++;
        }

        // Assert the loop actually exercised every apply closure. Otherwise an
        // all-null (or empty) registry would pass this smoke test vacuously.
        $this->assertGreaterThan(0, $withApply, 'The registry must carry apply closures.');
        $this->assertSame($withApply, $applied, 'Every apply closure must run without throwing.');
    }

    /**
 * Round 8-b. {@see testEveryApplyClosureRunsAgainstFreshCliOptions()} above runs
 * every closure but asserts only that none of them throws, so a closure that writes
 * *nothing* scored as covered: eleven `MethodCallRemoval` mutants sat on the setter
 * calls inside the repeatable specs, and one `FunctionCallRemoval` on the shared
 * `$string` factory, all of them escaping.
 *
 * This asserts the effect instead of the absence of a fatal. Every apply closure
 * must move `CliOptions` off its baseline. State is compared over the object's
 * declared properties rather than its getters, so a setter whose value no getter
 * exposes still counts.
 *
 * Values are tried in pairs because "different from the default" is per-option:
 * `--required-title-tag-mode` maps anything but `all` onto its own default `any`, so
 * one probe value cannot be distinguishable for every spec at once.
 */
    public function testEveryApplyClosureActuallyChangesCliOptions(): void
    {
        $baseline = self::stateOf(new CliOptions());
        $checked = 0;

        foreach ($this->registry->all() as $spec) {
            $apply = $spec->apply;
            if ($apply === null) {
                continue;
            }

            $candidates = match ($spec->type) {
                OptionSpec::TYPE_BOOL => [true, false],
                OptionSpec::TYPE_INT => [4242, 7],
                OptionSpec::TYPE_STRING => ['zz-mutation-probe', 'all'],
                default => [['zz-mutation-probe'], ['a', 'b']],
            };

            $moved = false;
            foreach ($candidates as $candidate) {
                $options = new CliOptions();
                $apply($options, $candidate);
                if (self::stateOf($options) !== $baseline) {
                    $moved = true;
                    break;
                }
            }

            $this->assertTrue(
                $moved,
                "Option --{$spec->cliKey}: its apply closure left CliOptions untouched for every probe value.",
            );
            $checked++;
        }

        $this->assertGreaterThan(0, $checked, 'The registry must carry apply closures.');
    }

    /**
 * `all()` memoizes. Kills `30:AssignCoalesce`, which turns `??=` into a plain
 * assignment and rebuilds the whole table on every call. Invisible to any test that
 * only looks at the values, because the rebuilt table is equal, just not identical.
 */
    public function testTheSpecTableIsBuiltOnceAndReused(): void
    {
        $first = $this->registry->all();
        $second = $this->registry->all();

        $this->assertSame($first[0], $second[0], 'all() must hand back the same spec objects, not rebuild them.');
    }

    /**
 * A repeatable option handed a bare scalar still yields a one-element list. Kills
 * `208:ArrayItemRemoval`, which empties the non-array branch. So a single
 * `--filter x` would silently set no filter at all.
 */
    public function testARepeatableApplyWrapsABareScalarIntoAList(): void
    {
        $apply = $this->specFor('filters')->apply;
        $this->assertNotNull($apply);
        $options = new CliOptions();

        $apply($options, 'solo');

        $this->assertSame(['solo'], $options->getFilters());
    }

    /**
 * The list is cast to strings and repacked. Kills `209:UnwrapArrayMap` (the ints
 * arrive unconverted) and `209:UnwrapArrayValues` (a gapped input keeps its keys).
 * Both of which `assertSame` separates and `assertEquals` would not.
 */
    public function testARepeatableApplyCastsToStringsAndRepacksTheKeys(): void
    {
        $apply = $this->specFor('filters')->apply;
        $this->assertNotNull($apply);

        $options = new CliOptions();
        $apply($options, [1, 2]);
        $this->assertSame(['1', '2'], $options->getFilters(), 'values must be cast to string');

        $gapped = new CliOptions();
        $apply($gapped, [3 => 'x', 7 => 'y']);
        $this->assertSame(['x', 'y'], $gapped->getFilters(), 'keys must be repacked into a list');
    }

    /**
 * A snapshot of every declared property, for comparing two CliOptions instances
 * without naming the 30-odd getters (or missing the ones with none).
 *
 * @return array<string, mixed>
 */
    private static function stateOf(CliOptions $options): array
    {
        $state = [];
        foreach ((new \ReflectionClass(CliOptions::class))->getProperties() as $property) {
            $state[$property->getName()] = $property->getValue($options);
        }

        return $state;
    }

    public function testBoolApplyUpdatesCliOptions(): void
    {
        $apply = $this->specFor('dry-run')->apply;
        $this->assertNotNull($apply);
        $options = new CliOptions();
        $this->assertFalse($options->isDryRun());
        $apply($options, true);
        $this->assertTrue($options->isDryRun());
    }

    public function testIntApplyCoercesStringValue(): void
    {
        $apply = $this->specFor('mediainfo-workers')->apply;
        $this->assertNotNull($apply);
        $options = new CliOptions();
        $apply($options, '6');
        $this->assertSame(6, $options->getMediaInfoWorkers());
    }

    public function testRepeatableApplyBuildsStringList(): void
    {
        $apply = $this->specFor('filters')->apply;
        $this->assertNotNull($apply);
        $options = new CliOptions();
        $apply($options, ['a', 'b']);
        $this->assertSame(['a', 'b'], $options->getFilters());
    }

    private function specFor(string $cliKey): OptionSpec
    {
        foreach ($this->registry->all() as $spec) {
            if ($spec->cliKey === $cliKey) {
                return $spec;
            }
        }
        $this->fail("No spec for cliKey {$cliKey}");
    }
}
