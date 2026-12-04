<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\Loading\ConfigDocumentLoader;
use App\Config\SettingsRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Makes the store classification self-verifying against the config.json template.
 *
 * Every setting key has exactly one writable store (docs/CODING_STANDARDS.md,
 * "Settings storage. One owner per key"). The classification lives in
 * SettingsRegistry::SETTING_DEFAULTS, and the template is the shape of a fresh
 * install. So the two must agree: a `file` key that is missing from the template's
 * `global_config` would read as its default forever, and a `db` key that appears there
 * would be a shadow row waiting to happen. Either mistake fails the build here rather
 * than months later on someone's NAS.
 */
final class SettingDefaultsStoreTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $templateGlobalConfig;

    protected function setUp(): void
    {
        // Read through the app's own loader rather than file_get_contents + json_decode:
        // the template carries a UTF-8 BOM, and ConfigDocumentLoader is the single place
        // that knows to strip it. Hand-rolling the read here would drift from production.
        $result = (new ConfigDocumentLoader())->load(__DIR__ . '/../../../src/Config/.config.json.template');
        self::assertTrue($result->isSuccess(), 'config template must load: ' . $result->getMessage());

        $document = $result->getValue();
        self::assertArrayHasKey('global_config', $document);
        self::assertIsArray($document['global_config']);

        /** @var array<string, mixed> $globalConfig */
        $globalConfig = $document['global_config'];
        $this->templateGlobalConfig = $globalConfig;
    }

    public function testEverySettingDeclaresAStore(): void
    {
        foreach (SettingsRegistry::SETTING_DEFAULTS as $key => $def) {
            self::assertContains(
                $def['store'],
                [SettingsRegistry::STORE_FILE, SettingsRegistry::STORE_DB],
                sprintf('Setting "%s" must declare store=file or store=db.', $key),
            );
        }
    }

    public function testEveryFileBackedKeyExistsInTheTemplateGlobalConfig(): void
    {
        foreach (SettingsRegistry::fileBackedKeys() as $key) {
            self::assertArrayHasKey(
                $key,
                $this->templateGlobalConfig,
                sprintf(
                    'Setting "%s" is store=file but missing from .config.json.template global_config, '
                    . 'so a fresh install would never see a configured value for it.',
                    $key,
                ),
            );
        }
    }

    public function testNoDbBackedKeyAppearsInTheTemplateGlobalConfig(): void
    {
        foreach (SettingsRegistry::SETTING_DEFAULTS as $key => $def) {
            if ($def['store'] !== SettingsRegistry::STORE_DB) {
                continue;
            }

            self::assertArrayNotHasKey(
                $key,
                $this->templateGlobalConfig,
                sprintf(
                    'Setting "%s" is store=db but present in .config.json.template global_config — '
                    . 'that is the dual-write shape this design removed.',
                    $key,
                ),
            );
        }
    }

    public function testStoreForDefaultsToDbForUnknownKeys(): void
    {
        self::assertSame(SettingsRegistry::STORE_DB, SettingsRegistry::storeFor('not.a.real.key'));
    }

    public function testFileBackedKeysMatchTheDeclaredClassification(): void
    {
        $expected = [];
        foreach (SettingsRegistry::SETTING_DEFAULTS as $key => $def) {
            if ($def['store'] === SettingsRegistry::STORE_FILE) {
                $expected[] = $key;
            }
        }

        self::assertSame($expected, SettingsRegistry::fileBackedKeys());
        self::assertNotEmpty($expected, 'the file-backed set must not silently become empty');
    }
}
