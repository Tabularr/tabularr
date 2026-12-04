<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Config\SettingsRegistry;
use App\Web\Config\PresetMenuDescriptions;
use App\Web\Config\SettingsPage;
use PHPUnit\Framework\TestCase;

/**
 * The preset descriptions setting of the Media Table settings page, which decides whether a
 * preset menu draws a preset's description under its name or shows it on hover.
 */
final class PresetMenuDescriptionsTest extends TestCase
{
    public function testAutomaticIsTheDefaultAndOwnsEveryValueItDoesNotKnow(): void
    {
        self::assertSame('automatic', SettingsRegistry::SETTING_DEFAULTS[PresetMenuDescriptions::SETTING]['default']);
        self::assertSame(PresetMenuDescriptions::Automatic, PresetMenuDescriptions::fromSetting(null));
        self::assertSame(PresetMenuDescriptions::Automatic, PresetMenuDescriptions::fromSetting('sometimes'));
        self::assertSame(PresetMenuDescriptions::Show, PresetMenuDescriptions::fromSetting(' Show '));
        self::assertSame(PresetMenuDescriptions::Hide, PresetMenuDescriptions::fromSetting('hide'));
    }

    public function testTheMediaTableSettingsPageOwnsIt(): void
    {
        self::assertContains(PresetMenuDescriptions::SETTING, SettingsPage::MediaTable->keys());
    }

    public function testTheMenuOffersEveryChoiceByName(): void
    {
        self::assertSame(
            [['value' => 'automatic', 'label' => 'Automatic'], ['value' => 'show', 'label' => 'Show'], ['value' => 'hide', 'label' => 'Hide']],
            PresetMenuDescriptions::options(),
        );
    }
}
