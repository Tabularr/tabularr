<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\SettingsRegistry;
use App\Core\Files\NfoWriteGate;
use App\Web\Config\SettingsPage;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Allow Tabularr to Write NFO Files is on the Scanning settings page, which holds Tabularr's other NFO
 * choice, in the section the refusals name, and its description leads with what turning it off does.
 */
final class NfoWriteSettingViewTest extends TestCase
{
    public function testTheScanningPageOffersTheSwitchInTheSectionTheRefusalsName(): void
    {
        $page = fn(string $value): string => new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views')->render('pages/settings/scanning.php', [
            'values' => [NfoWriteGate::SETTING => $value], 'defaults' => SettingsRegistry::SETTING_DEFAULTS,
        ]);

        self::assertContains(NfoWriteGate::SETTING, SettingsPage::Scanning->keys());
        self::assertMatchesRegularExpression('/<form id="settings-scanning-form".*<section class="settings-section" id="' . NfoWriteGate::SECTION . '">.*' . NfoWriteGate::SECTION_TITLE . '.*data-setting-key="' . NfoWriteGate::SETTING . '"/s', $page('1'));
        self::assertStringContainsString('>' . NfoWriteGate::NAME . '<', $page('1'));
        self::assertMatchesRegularExpression('/settings-row-desc">When this is off, Tabularr only reads NFO files and never writes, fills, or deletes one/', $page('1'));
        self::assertStringContainsString('name="' . NfoWriteGate::SETTING . '" value="1"', $page('1'));
        self::assertStringContainsString('name="' . NfoWriteGate::SETTING . '" value="0"', $page('0'));
    }
}
