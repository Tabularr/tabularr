<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use App\Config\SettingsRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Every setting a tool asks `SettingsRegistry` about is declared there. PHPStan does not read
 * `tools/`, and the registry throws for a key it does not declare, so a retired setting a tool
 * still names stops the tool at its first run.
 */
final class ToolSettingKeysAreRegisteredTest extends TestCase
{
    public function testEveryKeyAToolAsksTheRegistryAboutIsDeclared(): void
    {
        $root = dirname(__DIR__, 3) . '/tools';
        $unknown = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all("#SettingsRegistry::\\w+\\(\\s*'([a-z0-9_.]+)'#", $source, $matches);
            foreach ($matches[1] as $key) {
                if (!isset(SettingsRegistry::SETTING_DEFAULTS[$key])) {
                    $unknown[] = substr($file->getPathname(), strlen($root) + 1) . ': ' . $key;
                }
            }
        }

        self::assertSame([], $unknown, 'A tool names a setting the registry does not declare.');
    }
}
