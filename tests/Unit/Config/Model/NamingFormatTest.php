<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Model;

use App\Config\Model\MediaKind;
use App\Config\Model\NamingFormat;
use App\Config\SettingsRegistry;
use App\MediaTable\Presets\UiPresetDefaults;
use PHPUnit\Framework\TestCase;

/**
 * Each Naming Format is a setting with a source, starts from its built-in format, and the built-in
 * episode and movie formats are the ones the built-in Template presets carry.
 */
final class NamingFormatTest extends TestCase
{
    public function testEveryFormatIsASettingThatStartsFromItsBuiltInFormat(): void
    {
        $definitions = SettingsRegistry::definitions();
        foreach (NamingFormat::cases() as $format) {
            self::assertSame($format->builtIn(), $definitions[$format->key()]['default'] ?? null, $format->label());
            self::assertSame('automatic', $definitions[$format->sourceKey()]['default'] ?? null, $format->label());
            self::assertNotSame('', $format->fallback(), $format->label());
        }
    }

    /**
     * The two formats the version tag and Long Name Handling read start empty, so neither changes
     * for a person without Sonarr or Radarr, and a rename uses the built-in format in their place.
     */
    public function testTheFormatsTheVersionTagReadsStartEmpty(): void
    {
        self::assertSame('', NamingFormat::StandardEpisode->builtIn());
        self::assertSame('', NamingFormat::StandardMovie->builtIn());
        self::assertSame(UiPresetDefaults::TRASH_STANDARD, NamingFormat::StandardEpisode->fallback());
        self::assertSame(UiPresetDefaults::TRASH_MOVIE, NamingFormat::StandardMovie->fallback());
        self::assertSame(UiPresetDefaults::TRASH_DAILY, NamingFormat::DailyEpisode->builtIn());
        self::assertSame(UiPresetDefaults::TRASH_ANIME, NamingFormat::AnimeEpisode->builtIn());
    }

    public function testEachKindListsItsFormatsInThePageOrder(): void
    {
        self::assertSame([NamingFormat::StandardEpisode, NamingFormat::DailyEpisode, NamingFormat::AnimeEpisode, NamingFormat::SeriesFolder, NamingFormat::SeasonFolder], NamingFormat::ofKind(MediaKind::Series));
        self::assertSame([NamingFormat::StandardMovie, NamingFormat::MovieFolder], NamingFormat::ofKind(MediaKind::Movie));
        self::assertSame([], NamingFormat::ofKind(MediaKind::Music));
    }
}
