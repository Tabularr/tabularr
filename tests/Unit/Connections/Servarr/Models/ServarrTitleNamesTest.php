<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrTitleNames;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Library\TitleNames\TitleName;
use PHPUnit\Framework\TestCase;

/**
 * A Sonarr or Radarr item's other names come out as one deduplicated list, from the targeted
 * shape and the bulk projection alike, and the Haruhi captures from both Sonarrs give the
 * names the lab measured.
 */
final class ServarrTitleNamesTest extends TestCase
{
    public function testUnicodeCaseFoldingAndMainTitleWhitespace(): void
    {
        self::assertSame(['alternate||Été'], self::names(['alternateTitles' => ['ÄPFEL', 'Äpfel', 'Été', 'ÉTÉ']], '  äpfel  '));
        self::assertSame([], self::names(['alternateTitles' => ['äpfel']], 'ÄPFEL'));
    }

    public function testRadarrEntryObjectsAndTheOriginalTitleAreRead(): void
    {
        $item = [
            'originalTitle'   => '(500) Days of Summer',
            'alternateTitles' => [
                ['sourceType' => 'tmdb', 'movieMetadataId' => 1, 'title' => '(500) Dias com Ela', 'id' => 6],
                ['sourceType' => 'tmdb', 'movieMetadataId' => 1, 'title' => '500 días con ella', 'id' => 8],
            ],
        ];

        self::assertSame(
            ['alternate||(500) Dias com Ela', 'alternate||500 días con ella'],
            self::names($item, '(500) Days of Summer'),
            'An original title equal to the main title is dropped.',
        );
        self::assertSame(['original||Le Fabuleux Destin d\'Amélie Poulain'], self::names(['originalTitle' => 'Le Fabuleux Destin d\'Amélie Poulain'], 'Amélie'));
    }

    public function testSonarrSceneMappingRepeatsCollapseToOneEntry(): void
    {
        $item = [
            'alternateTitles' => [
                ['title' => 'American Dad', 'seasonNumber' => -1, 'sceneSeasonNumber' => 17, 'comment' => 'CHX'],
                ['title' => 'American Dad', 'seasonNumber' => -1, 'sceneOrigin' => 'scene', 'comment' => 'Scene'],
                ['title' => 'American Dad', 'seasonNumber' => -1, 'sceneOrigin' => 'tvdb'],
            ],
        ];

        self::assertSame(['alternate||American Dad'], self::names($item, 'American Dad!'));
    }

    public function testBlankAndNonScalarEntriesAreSkipped(): void
    {
        $item = [
            'alternateTitles' => [['title' => '   '], ['title' => null], ['seasonNumber' => 3], ['title' => ['nested']], ['title' => '  Tote Maedchen Luegen Nicht  ']],
            'translations'    => [['language' => ['name' => 'German']], 'no separator', ['title' => ['nested']]],
        ];

        self::assertSame(['alternate||Tote Maedchen Luegen Nicht'], self::names($item, 'A Series'));
    }

    public function testAnAbsentOrMalformedListIsAnEmptyResult(): void
    {
        self::assertSame([], self::names([], 'A Movie'));
        self::assertSame([], self::names(['alternateTitles' => null, 'translations' => 'nope'], 'A Movie'));
    }

    public function testABulkProjectedTranslationKeepsItsLanguage(): void
    {
        $item = ['translations' => ['German' . ServarrTypeMeta::JOINED_FIELD_SEPARATOR . 'Die Melancholie der Haruhi Suzumiya']];

        self::assertSame(['translation|German|Die Melancholie der Haruhi Suzumiya'], self::names($item, 'The Melancholy of Haruhi Suzumiya'));
    }

    public function testTheSonarr4HaruhiCaptureGivesItsAlternatesOnly(): void
    {
        self::assertSame(
            ['alternate||Suzumiya Haruhi no Yuuutsu', 'alternate||Die Melancholie der Haruhi Suzumiya'],
            self::names(self::capture('sonarr4-series-haruhi.json'), 'The Melancholy of Haruhi Suzumiya'),
        );
    }

    /**
     * Sonarr 5 after a refresh: the original title, nine distinct translations of the 13 TVDB
     * gives, and one alternate the translations do not already hold.
     */
    public function testTheSonarr5HaruhiCaptureGivesItsOriginalTranslationsAndAlternates(): void
    {
        self::assertSame(
            [
                'original||涼宮ハルヒの憂鬱',
                'translation|German|Die Melancholie der Haruhi Suzumiya',
                'translation|French|La Mélancolie de Haruhi Suzumiya',
                'translation|Italian|La malinconia di Haruhi Suzumiya',
                'translation|Korean|스즈미야 하루히의 우울',
                'translation|Portuguese|Suzumiya Haruhi no Yuuutsu',
                'translation|Russian|Меланхолия Харухи Судзумии',
                'translation|Spanish|La Melancolía de Haruhi Suzumiya',
                'translation|Chinese|凉宫春日的忧郁',
                'translation|Chinese|涼宮春日的憂鬱',
            ],
            self::names(self::capture('sonarr5-series-haruhi.json'), 'The Melancholy of Haruhi Suzumiya'),
        );
    }

    /**
     * @param array<string, mixed> $item
     * @return list<string> Each name as `kind|language|name`.
     */
    private static function names(array $item, ?string $mainTitle): array
    {
        return array_map(
            static fn(TitleName $name): string => $name->kind->value . '|' . ($name->language ?? '') . '|' . $name->name,
            ServarrTitleNames::fromApiItem($item, $mainTitle),
        );
    }

    /** @return array<string, mixed> */
    private static function capture(string $file): array
    {
        $decoded = json_decode((string) file_get_contents(__DIR__ . '/../../../../Fixtures/Servarr/' . $file), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
