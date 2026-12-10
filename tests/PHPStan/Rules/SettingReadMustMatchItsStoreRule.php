<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Config\SettingsRegistry;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * A registered setting must be read through the API for its own store.
 *
 * Every key has exactly one owner: config.json's `global_config` for deployment-shaped
 * keys (`store => file`), `app_settings` for preferences (`store => db`). Config offers a
 * reader family for each, and they are not interchangeable:
 *
 *   `settingString/Int/Bool()`      → app_settings   (`store => db`)
 *   `fileSettingString/Int/Bool()`  → config.json    (`store => file`)
 *
 * Crossing them fails silently and in the worst possible way: `setting*()` on a
 * file-backed key resolves through the app_settings map, misses, and returns the key's
 * registry default. So the read looks correct, type-checks, and ignores the document it
 * claims to read. A missing key and a key set to its default value are indistinguishable
 * from the caller's side, which is why nothing downstream can notice.
 *
 * This is not a theoretical hazard. All seven `server.*` keys shipped read with
 * `settingBool()` / `settingInt()`, which made the generated Caddyfile's knobs inert:
 * setting `server.worker_mode` to false in config.json changed nothing, because the value
 * was never read. Its convergence test passed the whole time. The keys were absent from
 * the real config.json, so the default and the document agreed by coincidence.
 *
 * Scope is deliberately narrow, matching {@see SettingReadMustUseRegistryDefaultRule}:
 * only literal keys that have a SettingsRegistry::definitions() row. A variable key is out of scope.
 *
 * @implements Rule<MethodCall>
 */
final class SettingReadMustMatchItsStoreRule implements Rule
{
    /**
     * Reader method => the store it actually reads.
     *
     * @var array<string, string>
     */
    private const array READER_STORE = [
        'settingString'     => SettingsRegistry::STORE_DB,
        'settingInt'        => SettingsRegistry::STORE_DB,
        'settingBool'       => SettingsRegistry::STORE_DB,
        'fileSettingString' => SettingsRegistry::STORE_FILE,
        'fileSettingInt'    => SettingsRegistry::STORE_FILE,
        'fileSettingBool'   => SettingsRegistry::STORE_FILE,
        'fileSettingStringList' => SettingsRegistry::STORE_FILE,
    ];

    /**
     * The reader to use instead, keyed by the wrong one.
     *
     * @var array<string, string>
     */
    private const array CORRECTION = [
        'settingString'     => 'fileSettingString',
        'settingInt'        => 'fileSettingInt',
        'settingBool'       => 'fileSettingBool',
        'fileSettingString' => 'settingString',
        'fileSettingInt'    => 'settingInt',
        'fileSettingBool'   => 'settingBool',
        'fileSettingStringList' => 'settingString',
    ];

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof MethodCall);

        if (!$node->name instanceof Identifier) {
            return [];
        }
        $method = $node->name->toString();
        if (!isset(self::READER_STORE[$method])) {
            return [];
        }

        // Only reads on a Config instance. Another class may name a method the same way.
        if (!(new ObjectType(\App\Config\Config::class))->isSuperTypeOf($scope->getType($node->var))->yes()) {
            return [];
        }

        $args = $node->getArgs();
        if ($args === []) {
            return [];
        }
        $keyNode = $args[0]->value;
        if (!$keyNode instanceof String_) {
            return [];
        }

        $key = $keyNode->value;
        if (!isset(SettingsRegistry::definitions()[$key])) {
            // A dynamic key cannot be classified statically. The registry and developer
            // save route enforce ownership for concrete persisted keys.
            return [];
        }

        $actualStore = SettingsRegistry::storeFor($key);
        if ($actualStore === self::READER_STORE[$method]) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                'Config::%s(\'%s\') reads the %s store, but \'%s\' is owned by %s. This does not '
                . 'fail loudly — it returns the registry default and ignores the real value, so the '
                . 'setting silently does nothing. Use Config::%s() instead.',
                $method,
                $key,
                self::READER_STORE[$method] === SettingsRegistry::STORE_FILE ? 'config.json' : 'app_settings',
                $key,
                $actualStore === SettingsRegistry::STORE_FILE ? 'config.json' : 'app_settings',
                self::CORRECTION[$method],
            ))
                ->identifier('settings.storeMismatch')
                ->line($node->getStartLine())
                ->build(),
        ];
    }
}
