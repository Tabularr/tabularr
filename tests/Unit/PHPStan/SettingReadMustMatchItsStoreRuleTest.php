<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\SettingReadMustMatchItsStoreRule;

/**
 * @extends RuleTestCase<SettingReadMustMatchItsStoreRule>
 */
final class SettingReadMustMatchItsStoreRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new SettingReadMustMatchItsStoreRule();
    }

    public function testFlagsOnlyCrossStoreReadsOfRegisteredKeys(): void
    {
        $fileKeyFromDb = static fn(string $method, string $key, string $fix): string => sprintf(
            'Config::%s(\'%s\') reads the app_settings store, but \'%s\' is owned by config.json. '
            . 'This does not fail loudly — it returns the registry default and ignores the real '
            . 'value, so the setting silently does nothing. Use Config::%s() instead.',
            $method,
            $key,
            $key,
            $fix,
        );

        $dbKeyFromFile = sprintf(
            'Config::%s(\'%s\') reads the config.json store, but \'%s\' is owned by app_settings. '
            . 'This does not fail loudly — it returns the registry default and ignores the real '
            . 'value, so the setting silently does nothing. Use Config::%s() instead.',
            'fileSettingString',
            'general.theme',
            'general.theme',
            'settingString',
        );

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/setting-read-must-match-its-store.php'],
            [
                // The shipped bug: server.* is config.json-owned, read from app_settings.
                [$fileKeyFromDb('settingBool', 'server.worker_mode', 'fileSettingBool'), 35],
                [$fileKeyFromDb('settingInt', 'server.php_threads', 'fileSettingInt'), 41],
                // The inverse mistake, which is equally silent.
                [$dbKeyFromFile, 47],
                // Lines 23 and 29 are the correct pairings and must NOT appear here;
                // neither may the unregistered key (56) or the variable key (62).
            ],
        );
    }
}
