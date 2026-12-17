<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\Config\Config;
use App\MediaProcessing\Subtitles\Cleaning\SavedCleaningStrings;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use PHPUnit\Framework\TestCase;

/**
 * The Strings to Keep and Strings to Remove saved on Settings, Subtitles: one string per line,
 * joined before a run's own lists, and added to once whatever its case.
 */
final class SavedCleaningStringsTest extends TestCase
{
    public function testEachLineIsAStringAndABlankLineIsNone(): void
    {
        self::assertSame(['Harbor Lights', 'synced, corrected by Ann'], SavedCleaningStrings::lines("  Harbor Lights \r\n\n   \nsynced, corrected by Ann\n"));
        self::assertSame([], SavedCleaningStrings::lines(''));
    }

    public function testTheSavedStringsComeBeforeTheRunsOwnAndCountOnce(): void
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(static fn(string $key): string => match ($key) {
            SavedCleaningStrings::KEEP_SETTING => "Harbor Lights\nwatching, mom",
            SavedCleaningStrings::REMOVE_SETTING => 'Visit our site',
            default => '',
        });
        $run = new SubtitleCleaningOptions(purgeThreshold: 5, stringsToKeep: ['HARBOR LIGHTS', 'Ann'], stringsToRemove: []);

        $joined = (new SavedCleaningStrings($config))->joinedWith($run);

        self::assertSame(['Harbor Lights', 'watching, mom', 'Ann'], $joined->stringsToKeep);
        self::assertSame(['Visit our site'], $joined->stringsToRemove);
        self::assertSame(5, $joined->purgeThreshold, 'the run keeps every other option');
        self::assertSame(['Harbor Lights', 'watching, mom'], (new SavedCleaningStrings($config))->joinedWith(null)->stringsToKeep);
    }

    public function testAStringIsAddedAtTheEndOnceAndOnOneLine(): void
    {
        self::assertSame("Harbor Lights\nVisit our site", SavedCleaningStrings::adding("Harbor Lights\n", 'Visit our site'));
        self::assertSame('Harbor Lights', SavedCleaningStrings::adding('Harbor Lights', ' harbor lights '));
        self::assertSame("Harbor Lights\nThanks for watching, friends", SavedCleaningStrings::adding('Harbor Lights', "Thanks for\nwatching, friends"));
        self::assertSame('', SavedCleaningStrings::adding('', '  '));
    }
}
