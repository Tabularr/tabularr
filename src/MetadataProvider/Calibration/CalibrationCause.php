<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

use App\MetadataProvider\Matching\TitleSimilarity;

/**
 * The likely cause of a wrong accept or a review whose truth is missing, read from the result
 * and the provider's own title for the truth. The first cause that fits is the one given.
 *
 * | Cause | Fits when |
 * |---|---|
 * | Not on the provider | No source names an id the provider holds |
 * | File matches another | The file's runtime matches the top candidate and not the true id, so the library's id may be wrong |
 * | Year differs | The searched year is more than one off the provider's |
 * | Name differs | The searched name is not close to the provider's title |
 * | Truth ranked low | The true id was found but placed below the three shown |
 * | Same name | The accepted candidate has the searched name too, a remake or a namesake |
 * | No year | The name was searched without a year |
 * | Search missed | The provider's answer did not hold the true id |
 */
enum CalibrationCause: string
{
    case NotOnProvider = 'not_on_provider';
    case FileFitsAnother = 'file_fits_another';
    case YearDiffers = 'year_differs';
    case NameDiffers = 'name_differs';
    case TruthRankedLow = 'truth_ranked_low';
    case SameName = 'same_name';
    case NoYear = 'no_year';
    case SearchMissed = 'search_missed';
    case Other = 'other';

    /** The similarity below which a searched name differs from the provider's title. */
    public const float NAME_CLOSE = 0.8;

    /** The runtime signal at or above which the file's runtime matches the top candidate. */
    public const float RUNTIME_FITS = 0.5;

    /** The similarity at or above which an accepted candidate has the searched name. */
    public const float SAME_NAME = 0.95;

    public function label(): string
    {
        return match ($this) {
            self::NotOnProvider  => 'Not on the provider',
            self::FileFitsAnother => 'File matches another',
            self::YearDiffers    => 'Year differs',
            self::NameDiffers    => 'Name differs',
            self::TruthRankedLow => 'Truth ranked low',
            self::SameName       => 'Same name',
            self::NoYear         => 'No year',
            self::SearchMissed   => 'Search missed',
            self::Other          => 'Other',
        };
    }

    /** The cause of one result. */
    public static function of(CalibrationResult $result): self
    {
        $top = $result->candidates[0] ?? null;
        $topTitle = $top['title'] ?? '';
        $truth = null;
        foreach ($result->candidates as $candidate) {
            if ($candidate['id'] === $result->truthId) {
                $truth = $candidate;
            }
        }
        $fitsAnother = $top !== null && $truth !== null && $top['id'] !== $truth['id']
            && ($top['signals']['runtime'] ?? 0.0) >= self::RUNTIME_FITS && ($truth['signals']['runtime'] ?? null) === 0.0;

        return match (true) {
            $result->truthState === CalibrationTruthState::NoProviderId                                                          => self::NotOnProvider,
            $fitsAnother                                                                                                        => self::FileFitsAnother,
            $result->queryYear !== null && $result->truthYear !== null && abs($result->queryYear - $result->truthYear) > 1      => self::YearDiffers,
            $result->truthTitle !== '' && TitleSimilarity::similarity($result->queryName, $result->truthTitle) < self::NAME_CLOSE => self::NameDiffers,
            $result->truthRank > CalibrationOutcome::REVIEW_SHOWN                                                               => self::TruthRankedLow,
            $topTitle !== '' && TitleSimilarity::similarity($result->queryName, $topTitle) >= self::SAME_NAME                   => self::SameName,
            $result->queryYear === null                                                                                         => self::NoYear,
            $result->truthRank === 0                                                                                            => self::SearchMissed,
            default                                                                                                             => self::Other,
        };
    }
}
