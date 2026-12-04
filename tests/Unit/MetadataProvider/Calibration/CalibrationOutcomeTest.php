<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Calibration;

use App\Config\Model\MediaKind;
use App\MetadataProvider\Calibration\CalibrationOutcome;
use App\MetadataProvider\Calibration\CalibrationResult;
use App\MetadataProvider\Calibration\CalibrationTruthState;
use App\MetadataProvider\Calibration\NameStyle;
use PHPUnit\Framework\TestCase;

/**
 * How a title's answer is graded against its answer key: nothing found, the title floor, an
 * accept the key cannot check, and another record of the same title.
 */
final class CalibrationOutcomeTest extends TestCase
{
    public function testNothingFoundForATitleTheKeyHoldsNoProviderIdOfIsRight(): void
    {
        self::assertSame(CalibrationOutcome::NotFoundRight, CalibrationOutcome::grade(self::empty(CalibrationTruthState::NoProviderId), 0.85, 0.1, 0.9));
    }

    public function testNothingFoundForATitleTheProviderHoldsIsNoCandidate(): void
    {
        self::assertSame(CalibrationOutcome::NoCandidate, CalibrationOutcome::grade(self::empty(CalibrationTruthState::Clear), 0.85, 0.1, 0.9));
    }

    public function testATopTitleSignalBelowTheFloorGoesToReviewWhateverTheScore(): void
    {
        $result = self::found(0.7);

        self::assertSame(CalibrationOutcome::ReviewTop3, CalibrationOutcome::grade($result, 0.85, 0.1, 0.9));
        self::assertSame(CalibrationOutcome::ReviewTop3, CalibrationOutcome::grade($result, 0.85, 0.1, 0.7), 'A fuzzy title score passes a floor only when it is above it, as a live match grades it.');
        self::assertSame(CalibrationOutcome::AcceptedRight, CalibrationOutcome::grade($result, 0.85, 0.1, 0.69));
        self::assertSame(0.7, $result->topTitleSignal());
    }

    public function testAnAcceptTheKeyHoldsNoProviderIdOfWithNoLinkToCheckCannotBeChecked(): void
    {
        $result = self::accepted(CalibrationTruthState::NoProviderId, '', null, ['id' => '20', 'title' => 'Show', 'year' => 2020, 'ids' => ['tvdb' => '20']]);

        self::assertSame(CalibrationOutcome::AcceptedUnchecked, CalibrationOutcome::grade($result, 0.85, 0.1, 0.9));
    }

    public function testAnAcceptTheKeyHoldsNoProviderIdOfIsRightWhenItLinksAnIdASourceNames(): void
    {
        $result = self::accepted(CalibrationTruthState::NoProviderId, '', null, ['id' => '20', 'title' => 'Show', 'year' => 2020, 'ids' => ['tvdb' => '20', 'tmdb' => '30', 'imdb' => 'tt2']]);

        self::assertSame(CalibrationOutcome::AcceptedRight, CalibrationOutcome::grade($result, 0.85, 0.1, 0.9));
    }

    public function testAnAcceptTheKeyHoldsNoProviderIdOfIsWrongWhenItsLinksNameOnlyOtherIds(): void
    {
        $result = self::accepted(CalibrationTruthState::NoProviderId, '', null, ['id' => '20', 'title' => 'Show', 'year' => 2020, 'ids' => ['tvdb' => '20', 'imdb' => 'tt2']]);

        self::assertTrue($result->topContradictsTheNamedIds());
        self::assertSame(CalibrationOutcome::AcceptedWrong, CalibrationOutcome::grade($result, 0.85, 0.1, 0.9));
    }

    public function testAnotherRecordLinkedToAnIdASourceNamesIsADuplicate(): void
    {
        $result = self::accepted(CalibrationTruthState::Clear, 'Crossfire', 2019, ['id' => '20', 'title' => 'Show', 'year' => 2020, 'ids' => ['tvdb' => '20', 'tmdb' => '30']]);

        self::assertTrue($result->topLinksANamedId());
        self::assertSame(CalibrationOutcome::AcceptedDuplicate, CalibrationOutcome::grade($result, 0.85, 0.1, 0.9));
    }

    public function testABareRecordWithTheTruthsNameIsADuplicateWhenOneOfTheTwoHasNoYear(): void
    {
        $bare = ['id' => '20', 'title' => 'show', 'year' => 2020, 'ids' => ['tvdb' => '20']];

        self::assertSame(CalibrationOutcome::AcceptedDuplicate, CalibrationOutcome::grade(self::accepted(CalibrationTruthState::Clear, 'Show', null, $bare), 0.85, 0.1, 0.9));
        self::assertSame(CalibrationOutcome::AcceptedDuplicate, CalibrationOutcome::grade(self::accepted(CalibrationTruthState::Clear, 'Show', 2020, [...$bare, 'year' => null]), 0.85, 0.1, 0.9));
        self::assertSame(CalibrationOutcome::AcceptedWrong, CalibrationOutcome::grade(self::accepted(CalibrationTruthState::Clear, 'Show', 2020, $bare), 0.85, 0.1, 0.9));
    }

    public function testASameNamedRecordLinkedToAnotherIdIsWrong(): void
    {
        $result = self::accepted(CalibrationTruthState::Clear, 'Show', null, ['id' => '20', 'title' => 'Show', 'year' => 2020, 'ids' => ['tvdb' => '20', 'imdb' => 'tt9']]);

        self::assertFalse($result->topLinksANamedId());
        self::assertSame(CalibrationOutcome::AcceptedWrong, CalibrationOutcome::grade($result, 0.85, 0.1, 0.9));
    }

    public function testASameNamedRecordWhoseDetailsWereNotReadIsWrong(): void
    {
        $result = self::accepted(CalibrationTruthState::Clear, 'Show', null, ['id' => '20', 'title' => 'Show', 'year' => 2020, 'ids' => []]);

        self::assertSame(CalibrationOutcome::AcceptedWrong, CalibrationOutcome::grade($result, 0.85, 0.1, 0.9));
    }

    /** A clear truth found first, with a score and margin of 0.95 and the title signal given. */
    private static function found(float $title): CalibrationResult
    {
        return self::resultOf(CalibrationTruthState::Clear, '10', 'Show', 2020, [['id' => '10', 'title' => 'Show', 'year' => 2020, 'language' => 'en', 'rank' => 0, 'score' => 0.95, 'detailed' => true, 'signals' => ['title' => $title], 'ids' => ['tvdb' => '10']]]);
    }

    /**
     * Another id than the truth's accepted at 0.95, for a title the sources name as tvdb 10,
     * tmdb 30 and imdb tt1.
     *
     * @param array{id: string, title: string, year: ?int, ids: array<string, string>} $top
     */
    private static function accepted(CalibrationTruthState $state, string $truthTitle, ?int $truthYear, array $top): CalibrationResult
    {
        $candidate = [...$top, 'language' => 'en', 'rank' => 0, 'score' => 0.95, 'detailed' => $top['ids'] !== [], 'signals' => ['title' => 1.0]];

        return self::resultOf($state, $state === CalibrationTruthState::Clear ? '10' : '', $truthTitle, $truthYear, [$candidate]);
    }

    /** @param list<array{id: string, title: string, year: ?int, language: string, rank: int, score: float, detailed: bool, signals: array<string, ?float>, ids: array<string, string>}> $candidates */
    private static function resultOf(CalibrationTruthState $state, string $truthId, string $truthTitle, ?int $truthYear, array $candidates): CalibrationResult
    {
        return new CalibrationResult(
            1,
            1,
            NameStyle::AsNamed,
            MediaKind::Series,
            '/tv',
            2020,
            'English',
            'Show (2020)',
            'Show',
            2020,
            $state,
            $truthId,
            '',
            ['sonarr' => ['tvdb' => '10', 'tmdb' => '30'], 'folder' => ['imdb' => 'tt1']],
            $truthTitle,
            $truthYear,
            '',
            '',
            true,
            false,
            count($candidates),
            $candidates[0]['id'],
            0.95,
            0.95,
            $candidates[0]['id'] === $truthId ? 1 : 0,
            [],
            $candidates,
            CalibrationOutcome::Unanswered,
        );
    }

    private static function empty(CalibrationTruthState $state): CalibrationResult
    {
        return new CalibrationResult(
            1,
            1,
            NameStyle::AsNamed,
            MediaKind::Series,
            '/tv',
            2020,
            'English',
            'Show (2020)',
            'Show',
            2020,
            $state,
            $state === CalibrationTruthState::Clear ? '10' : '',
            '',
            [],
            '',
            null,
            '',
            '',
            true,
            false,
            0,
            '',
            0.0,
            0.0,
            0,
            [],
            [],
            CalibrationOutcome::Unanswered,
        );
    }
}
