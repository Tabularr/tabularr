<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Paths;

use App\Library\Paths\CompanionFolderNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The folders that hold part of the title around them: seasons, extras, discs and disc trees. */
final class CompanionFolderNamesTest extends TestCase
{
    #[DataProvider('companions')]
    public function testACompanionFolderIsRecognized(string $name): void
    {
        self::assertTrue(CompanionFolderNames::isCompanionFolder($name));
    }

    /** @return array<string, array{string}> */
    public static function companions(): array
    {
        return [
            'season' => ['Season 01'],
            'season without a space' => ['Season1'],
            'specials' => ['Specials'],
            'extras in any case' => ['EXTRAS'],
            'featurettes' => ['Featurettes'],
            'behind the scenes' => ['Behind The Scenes'],
            'a release sample' => ['Sample'],
            'release subtitles' => ['Subs'],
            'a cd' => ['CD1'],
            'a disc' => ['Disc 2'],
            'a part' => ['Part.3'],
            'a blu-ray tree' => ['BDMV'],
            'a dvd tree in any case' => ['video_ts'],
        ];
    }

    #[DataProvider('titles')]
    public function testATitleFolderIsNotACompanion(string $name): void
    {
        self::assertFalse(CompanionFolderNames::isCompanionFolder($name));
    }

    /** @return array<string, array{string}> */
    public static function titles(): array
    {
        return [
            'a show' => ['Bluey (2018)'],
            'an album' => ['Album (2001)'],
            'a word without a number' => ['Disc'],
            'an extras word inside a name' => ['The Extras (2005)'],
            'a season pack' => ['Show.S01.1080p-GROUP'],
            'a disc word inside a name' => ['BDMV Collection'],
        ];
    }
}
