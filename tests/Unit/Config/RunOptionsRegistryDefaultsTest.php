<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\Cli\OptionSpecRegistry;
use App\Config\Cli\RunOptions;
use App\Config\SettingsRegistry;
use App\Library\Extensions\ExtensionGroupService;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\TaskRunOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Registry defaults and stored rows occupy the same tier below task and run choices. */
final class RunOptionsRegistryDefaultsTest extends TestCase
{
    use AssertsResults;

    /** @return iterable<string, array{string, string, string, bool|int}> */
    public static function masterDefaults(): iterable
    {
        $mapping = (new \ReflectionClass(RunOptions::class))->getConstant('MASTER_DEFAULT_SETTINGS');
        self::assertIsArray($mapping);
        self::assertNotSame([], $mapping);
        foreach ($mapping as $setting => $option) {
            self::assertIsString($setting);
            self::assertIsString($option);
            $cliKey = null;
            foreach ((new OptionSpecRegistry())->all() as $spec) {
                if ($spec->overrideKey === $option) {
                    $cliKey = $spec->cliKey;
                    break;
                }
            }
            self::assertNotNull($cliKey, $option);
            $default = SettingsRegistry::definitions()[$setting]['type'] === 'bool'
                ? SettingsRegistry::defaultBool($setting)
                : SettingsRegistry::defaultInt($setting);
            yield $setting => [$setting, $option, $cliKey, $default];
        }
    }

    /** Missing rows resolve to the registered value for every mapped master option. */
    #[DataProvider('masterDefaults')]
    public function testEveryMissingRowUsesItsRegistryDefault(string $setting, string $option, string $cliKey, bool|int $default): void
    {
        $run = new RunOptions([]);
        $run->applyMasterDefaults([]);

        self::assertSame($default, MasterOptions::resolveDefaults([], $run)[$option]);
    }

    /** Stored rows yield to task defaults, presets and per-run values in order. */
    #[DataProvider('masterDefaults')]
    public function testEveryStoredRowAndHigherTierKeepsItsPrecedence(string $setting, string $option, string $cliKey, bool|int $default): void
    {
        $row = is_bool($default) ? !$default : $default + 1;
        $run = new RunOptions([]);
        $run->applyMasterDefaults([$setting => is_bool($row) ? ($row ? '1' : '0') : (string) $row]);
        self::assertSame($row, MasterOptions::resolveDefaults([], $run)[$option], 'Stored row');

        $attribute = new Task('test-task', 'Test task', false, defaults: [$option => $default]);
        $applier = new TaskOptionApplier($run, new TaskRunOptions(), self::createStub(ExtensionGroupService::class));
        self::assertSucceeded($applier->apply(array_filter($attribute->defaults, is_string(...), ARRAY_FILTER_USE_KEY), []));
        self::assertSame($default, MasterOptions::resolveDefaults([], $run)[$option], 'Task attribute');

        $lowerAttribute = new Task('test-task', 'Test task', false, defaults: [$option => $row]);
        $preset = self::assertSucceeded(TaskPreset::fromRow(['options_json' => json_encode([$option => $default], JSON_THROW_ON_ERROR)]));
        self::assertSucceeded($applier->apply(array_filter($lowerAttribute->defaults, is_string(...), ARRAY_FILTER_USE_KEY), $preset->options));
        self::assertSame($default, MasterOptions::resolveDefaults([], $run)[$option], 'Preset');

        $lowerPreset = self::assertSucceeded(TaskPreset::fromRow(['options_json' => json_encode([$option => $row], JSON_THROW_ON_ERROR)]));
        self::assertSucceeded($applier->apply(array_filter($lowerAttribute->defaults, is_string(...), ARRAY_FILTER_USE_KEY), array_merge($lowerPreset->options, [$option => $default])));
        self::assertSame($default, MasterOptions::resolveDefaults([], $run)[$option], 'Per-run value');
    }

    /** Explicit CLI flags survive hydration, later tiers and the boundary of the run they started, and end there. */
    #[DataProvider('masterDefaults')]
    public function testEveryCliFlagBeatsRegistryRowsAndHigherTiers(string $setting, string $option, string $cliKey, bool|int $default): void
    {
        $cli = is_bool($default) ? !$default : $default + 1;
        $run = new RunOptions([$cliKey => $cli]);
        $run->applyMasterDefaults([]);
        self::assertSame($cli, MasterOptions::resolveDefaults([], $run)[$option], 'Registry fallback');
        $run->applyMasterDefaults([$setting => is_bool($default) ? ($default ? '1' : '0') : (string) $default]);
        self::assertSame($cli, MasterOptions::resolveDefaults([], $run)[$option], 'Stored row');
        $applier = new TaskOptionApplier($run, new TaskRunOptions(), self::createStub(ExtensionGroupService::class));
        self::assertSucceeded($applier->apply([$option => $default], [$option => $default]));
        self::assertSame($cli, MasterOptions::resolveDefaults([], $run)[$option], 'Task and run tiers');
        $run->beginRun([$option => $default], ofCommandLine: true);
        self::assertSame($cli, MasterOptions::resolveDefaults([], $run)[$option], 'The run the command line started');
        $run->beginRun([$option => $default]);
        self::assertSame($default, MasterOptions::resolveDefaults([], $run)[$option], 'The next run of the queue');
    }

    /** A new run discards the previous override and restores the registered default. */
    #[DataProvider('masterDefaults')]
    public function testBeginRunRestoresRegistryDefaultsAfterAnOverride(string $setting, string $option, string $cliKey, bool|int $default): void
    {
        $run = new RunOptions([]);
        $run->applyMasterDefaults([]);
        $previous = is_bool($default) ? !$default : $default + 1;
        $run->beginRun([$option => $previous]);
        self::assertSame($previous, MasterOptions::resolveDefaults([], $run)[$option]);

        $run->beginRun();

        self::assertSame($default, MasterOptions::resolveDefaults([], $run)[$option]);
    }
}
