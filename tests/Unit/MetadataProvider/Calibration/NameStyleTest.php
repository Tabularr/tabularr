<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Calibration;

use App\Config\Model\MediaKind;
use App\Library\Scanner\TitleMetadataParser;
use App\MetadataProvider\Calibration\CalibrationSampler;
use App\MetadataProvider\Calibration\CalibrationTitle;
use App\MetadataProvider\Calibration\MatcherCalibration;
use App\MetadataProvider\Calibration\NameStyle;
use App\MetadataProvider\Matching\MatchEvidence;
use PHPUnit\Framework\TestCase;

/** The generated name styles, the sample, and the folder path the anchors read at Folder level. */
final class NameStyleTest extends TestCase
{
    public function testEachStyleNamesTheOfficeAsThePlanShows(): void
    {
        $office = self::title('/tv/The Office (US) (2005) {tvdb-73244}', MediaKind::Series, [1 => 6, 9 => 23]);

        self::assertSame('The Office (US) (2005)', NameStyle::AsNamed->apply($office));
        self::assertSame('The Office (US)', NameStyle::NoYear->apply($office));
        self::assertSame('The.Office.US.S01-S09.1080p.WEB-DL.x264-GROUP', NameStyle::ReleaseName->apply($office));
        self::assertSame('the office us', NameStyle::LowerCase->apply($office));
        self::assertSame('Office (US), The (2005)', NameStyle::ArticleMoved->apply($office));
        self::assertNull(NameStyle::Localized->apply($office), 'A title with no other original title has no localized name.');
        $typo = NameStyle::Typo->apply($office);
        self::assertNotNull($typo);
        self::assertNotSame('The Office (US) (2005)', $typo);
        self::assertStringEndsWith(' (2005)', $typo);
        self::assertSame($typo, NameStyle::Typo->apply($office), 'The slip is chosen by the id, so a rerun repeats it.');
    }

    public function testAStyleThatChangesNothingDoesNotApply(): void
    {
        $plain = self::title('/movies/Heat {tmdb-949}', MediaKind::Movie);

        self::assertNull(NameStyle::NoYear->apply($plain));
        self::assertNull(NameStyle::ArticleMoved->apply($plain));
        self::assertSame('Heat.1080p.BluRay.x264-GROUP', NameStyle::ReleaseName->apply($plain));
        self::assertSame('Schindlers.List.1993.1080p.BluRay.x264-GROUP', NameStyle::ReleaseName->apply(self::title("/movies/Schindler's List (1993) {tmdb-424}", MediaKind::Movie)));
    }

    public function testLocalizedNamesTheOriginalTitleWithItsYear(): void
    {
        $title = self::title('/tv/A Secret in Prague (2026) {tvdb-476744}', MediaKind::Series, [], 'Lihim sa Prague');

        self::assertSame('Lihim sa Prague (2026)', NameStyle::Localized->apply($title));
    }

    public function testEveryGeneratedNameParsesBackToItsTitleAndYear(): void
    {
        $movie = self::title('/movies/Blade Runner 2049 (2017) {tmdb-335984}', MediaKind::Movie);

        self::assertSame(['title' => 'Blade Runner 2049', 'year' => 2017], TitleMetadataParser::folderTitleAndYear((string) NameStyle::ReleaseName->apply($movie)));
        self::assertSame(['title' => 'Blade Runner 2049', 'year' => 2017], TitleMetadataParser::folderTitleAndYear((string) NameStyle::AsNamed->apply($movie)));
    }

    public function testFolderLevelCutsOnlyTheIdTokensFromThePath(): void
    {
        self::assertSame('/tv/The Office (US) (2005)', MatcherCalibration::withoutFolderIds('/tv/The Office (US) (2005) {tvdb-73244}'));
        self::assertSame('/movies/Heat (1995)', MatcherCalibration::withoutFolderIds('/movies/Heat (1995) [imdbid-tt0113277] {tmdb-949}'));
    }

    public function testAStratifiedSampleGivesEachStratumItsShareAndRepeatsWithItsSeed(): void
    {
        $titles = [];
        for ($id = 1; $id <= 100; $id++) {
            $titles[] = ['id' => $id, 'stratum' => $id <= 75 ? 'movie|/m|1990|English' : 'series|/s|2010|Korean'];
        }

        $sample = CalibrationSampler::sample($titles, 20, 'seed');

        self::assertCount(20, $sample);
        self::assertCount(15, array_filter($sample, static fn(int $id): bool => $id <= 75));
        self::assertSame($sample, CalibrationSampler::sample($titles, 20, 'seed'));
        self::assertNotSame($sample, CalibrationSampler::sample($titles, 20, 'other'));
        self::assertSame(range(1, 100), CalibrationSampler::sample($titles, 500, 'seed'));
    }

    /** @param array<int, int> $seasons */
    private static function title(string $path, MediaKind $kind, array $seasons = [], string $original = ''): CalibrationTitle
    {
        return new CalibrationTitle(7, $kind, $path, dirname($path), 2005, 'English', $original, new MatchEvidence($seasons));
    }
}
