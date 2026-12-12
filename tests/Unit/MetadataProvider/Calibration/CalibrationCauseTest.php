<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Calibration;

use App\Config\Model\MediaKind;
use App\MetadataProvider\Calibration\CalibrationCause;
use App\MetadataProvider\Calibration\CalibrationOutcome;
use App\MetadataProvider\Calibration\CalibrationResult;
use App\MetadataProvider\Calibration\CalibrationTruthState;
use App\MetadataProvider\Calibration\NameStyle;
use PHPUnit\Framework\TestCase;

/** The cause a wrong accept or a missing truth is listed under. */
final class CalibrationCauseTest extends TestCase
{
    public function testAFileWhoseRuntimeMatchesTheAcceptedTitleAndNotTheKeyMatchesAnother(): void
    {
        $result = self::graded('Blue Room', 2022, 'Blue Room', 2022, [
            self::candidate('985392', 'Blue Room', 1.0),
            self::candidate('956885', 'Blue Room', 0.0),
        ]);

        self::assertSame(CalibrationCause::FileFitsAnother, CalibrationCause::of($result));
        self::assertSame('File matches another', CalibrationCause::FileFitsAnother->label());
    }

    public function testANamesakeWithoutRuntimeEvidenceIsTheSameName(): void
    {
        $result = self::graded('Blue Room', 2022, 'Blue Room', 2022, [
            self::candidate('985392', 'Blue Room', null),
            self::candidate('956885', 'Blue Room', null),
        ]);

        self::assertSame(CalibrationCause::SameName, CalibrationCause::of($result));
    }

    public function testASearchedYearFarFromTheProvidersComesFirst(): void
    {
        $result = self::graded('Heat', 1986, 'Heat', 1995, [self::candidate('1', 'Heat', 1.0)]);

        self::assertSame(CalibrationCause::YearDiffers, CalibrationCause::of($result));
    }

    public function testATruthTheSearchDidNotReturnIsASearchMiss(): void
    {
        $result = self::graded('Girl Bond', 2024, 'Girl Bond', 2024, [self::candidate('9', 'Bondage Girl', null)], truthRank: 0);

        self::assertSame(CalibrationCause::SearchMissed, CalibrationCause::of($result));
    }

    /** @return array{id: string, title: string, year: ?int, language: string, rank: int, score: float, detailed: bool, signals: array<string, ?float>, ids: array<string, string>} */
    private static function candidate(string $id, string $title, ?float $runtime): array
    {
        return ['id' => $id, 'title' => $title, 'year' => 2022, 'language' => 'en', 'rank' => 1, 'score' => 0.9, 'detailed' => true, 'signals' => ['title' => 1.0, 'runtime' => $runtime], 'ids' => []];
    }

    /** @param list<array{id: string, title: string, year: ?int, language: string, rank: int, score: float, detailed: bool, signals: array<string, ?float>, ids: array<string, string>}> $candidates */
    private static function graded(string $query, int $queryYear, string $truthTitle, int $truthYear, array $candidates, int $truthRank = 2): CalibrationResult
    {
        $truthId = $truthRank === 0 ? '7' : ($candidates[$truthRank - 1]['id'] ?? '7');

        return new CalibrationResult(
            1,
            1,
            NameStyle::AsNamed,
            MediaKind::Movie,
            '/movies',
            2020,
            'English',
            $query . ' (' . $queryYear . ')',
            $query,
            $queryYear,
            CalibrationTruthState::Clear,
            $truthId,
            '',
            [],
            $truthTitle,
            $truthYear,
            '',
            '',
            true,
            false,
            count($candidates),
            $candidates[0]['id'],
            0.9,
            0.2,
            $truthRank,
            [],
            $candidates,
            CalibrationOutcome::AcceptedWrong,
        );
    }
}
