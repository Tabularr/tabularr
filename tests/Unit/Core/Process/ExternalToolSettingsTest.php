<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Process\ExternalTool;
use PHPUnit\Framework\TestCase;

/**
 * Keeps {@see ExternalTool} and the `tools.*_path` block of {@see SettingsRegistry} in
 * step, in both directions.
 *
 * A case with no registry row does not fail loudly. `fileSettingString()` throws only
 * for a key registered to the *wrong* store, and an unregistered key is a `LogicException`
 * nobody would hit until that specific tool ran on a machine where it mattered. A
 * registry row with no case is the quieter half: a key nothing reads, which looks like a
 * working knob in config.json and does nothing at all.
 */
final class ExternalToolSettingsTest extends TestCase
{
    public function testEveryToolHasAFileBackedKeyDefaultingToPathLookup(): void
    {
        foreach (ExternalTool::cases() as $tool) {
            $key = $tool->settingKey();

            self::assertArrayHasKey(
                $key,
                SettingsRegistry::SETTING_DEFAULTS,
                $tool->name . ' has no ' . $key . ' row, so its path can never be configured.',
            );
            self::assertSame(
                SettingsRegistry::STORE_FILE,
                SettingsRegistry::storeFor($key),
                $key . ' must live in config.json: a Windows service reads its environment at '
                . 'start, so this has to be answerable before any request is served.',
            );
            self::assertSame(
                '',
                SettingsRegistry::defaultFor($key),
                $key . ' must default to empty — that is what "resolve off PATH" means, and '
                . 'it is what keeps an upgrading deployment byte-identical.',
            );
        }
    }

    public function testNoToolsKeyExistsWithoutACaseToReadIt(): void
    {
        $registered = array_filter(
            array_keys(SettingsRegistry::SETTING_DEFAULTS),
            static fn(string $key): bool => str_starts_with($key, 'tools.'),
        );
        $owned = array_map(static fn(ExternalTool $t): string => $t->settingKey(), ExternalTool::cases());

        // The one tools key that names no tool, which ToolPathSettings reads.
        self::assertSame(['tools.trusted_folders'], array_values(array_diff($registered, $owned)));
        // A floor, so that deleting the enum's cases could not make this pass vacuously.
        self::assertCount(6, $owned);
    }
}
