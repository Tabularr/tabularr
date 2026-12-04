<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

use App\MetadataProvider\Matching\MatchVerdict;

/**
 * What became of one title in a calibration, graded against its answer key at an accept score,
 * a margin and a title floor.
 *
 * Another id accepted for a clear truth is a duplicate record when the candidate's details link
 * it to an id a source names for the title, or when it is a bare record of the truth: no link,
 * the truth's name, and no year on one of the two. Any other is wrong. A pick for a title the
 * key holds no provider id of is graded by its links: right when one is an id a source names,
 * wrong when they name only other ids in the schemes the sources name, and unchecked otherwise.
 *
 * | Outcome | Meaning | Cost to a user |
 * |---|---|---|
 * | Accepted, right | Above every threshold, the true id | None |
 * | Accepted, wrong | Above the threshold, another id | Silent wrong metadata |
 * | Accepted, may be right | Above the threshold, another id, with the key's id gone or moved | A folder to check |
 * | Accepted, duplicate record | Above the threshold, another record of the same title | Metadata from the other record, often thinner |
 * | Accepted, cannot be checked | Above the threshold, with no provider id in the key and no link to check it by | Unknown |
 * | Review, truth in the top three | Below the threshold, the true id among the three shown | One click |
 * | Review, truth missing | Below the threshold, the true id not shown | A search by hand |
 * | No candidate | The provider found nothing for a title it holds | A search by hand |
 * | Not found, right | The provider found nothing, and the key holds no id of it | None |
 * | Source right, source wrong | Folder level: a source's id answered before the matcher ran | None, or a wrong source |
 * | Set aside | The sources disagree, so nothing is graded | A finding for review |
 * | Unanswered | The provider gave no answer, or a rescore found none recorded | Not graded |
 */
enum CalibrationOutcome: string
{
    case AcceptedRight = 'accepted_right';
    case AcceptedWrong = 'accepted_wrong';
    case AcceptedMaybeRight = 'accepted_maybe_right';
    case AcceptedDuplicate = 'accepted_duplicate';
    case AcceptedUnchecked = 'accepted_unchecked';
    case ReviewTop3 = 'review_top3';
    case ReviewMissing = 'review_missing';
    case NoCandidate = 'no_candidate';
    case NotFoundRight = 'not_found_right';
    case SourceRight = 'source_right';
    case SourceWrong = 'source_wrong';
    case SetAside = 'set_aside';
    case Unanswered = 'unanswered';

    /** The place in review a true id still counts as shown. */
    public const int REVIEW_SHOWN = 3;

    public function label(): string
    {
        return match ($this) {
            self::AcceptedRight      => 'Accepted, right',
            self::AcceptedWrong      => 'Accepted, wrong',
            self::AcceptedMaybeRight => 'Accepted, may be right',
            self::AcceptedDuplicate  => 'Accepted, duplicate record',
            self::AcceptedUnchecked  => 'Accepted, cannot be checked',
            self::ReviewTop3         => 'Review, truth in the top three',
            self::ReviewMissing      => 'Review, truth missing',
            self::NoCandidate        => 'No candidate',
            self::NotFoundRight      => 'Not found, right',
            self::SourceRight        => 'Source answered, right',
            self::SourceWrong        => 'Source answered, wrong',
            self::SetAside           => 'Set aside',
            self::Unanswered         => 'Unanswered',
        };
    }

    /**
     * The order a results page lists outcomes in, wrong accepts first.
     *
     * @return list<self>
     */
    public static function listOrder(): array
    {
        return [
            self::AcceptedWrong,
            self::AcceptedMaybeRight,
            self::AcceptedUnchecked,
            self::AcceptedDuplicate,
            self::ReviewMissing,
            self::ReviewTop3,
            self::NoCandidate,
            self::AcceptedRight,
            self::NotFoundRight,
            self::SourceWrong,
            self::SourceRight,
            self::SetAside,
            self::Unanswered,
        ];
    }

    /** The outcome of one result at an accept score, a margin and a title floor. */
    public static function grade(CalibrationResult $result, float $acceptScore, float $margin, float $titleFloor): self
    {
        if ($result->sourceAnswer !== '') {
            return $result->truthId !== '' && $result->sourceAnswerId === $result->truthId ? self::SourceRight : self::SourceWrong;
        }
        if ($result->truthState === CalibrationTruthState::Disagree) {
            return self::SetAside;
        }
        if (!$result->answered || $result->truthState === CalibrationTruthState::Unknown) {
            return self::Unanswered;
        }
        if ($result->candidateCount === 0) {
            // Nothing found is the right answer for a title the key holds no provider id of.
            return $result->truthState === CalibrationTruthState::NoProviderId ? self::NotFoundRight : self::NoCandidate;
        }
        if (MatchVerdict::passes($result->topScore, $result->margin, $result->topTitleSignal(), $result->queryForm, $acceptScore, $margin, $titleFloor)) {
            return self::accepted($result);
        }

        return $result->truthRank >= 1 && $result->truthRank <= self::REVIEW_SHOWN ? self::ReviewTop3 : self::ReviewMissing;
    }

    private static function accepted(CalibrationResult $result): self
    {
        $clear = $result->truthState === CalibrationTruthState::Clear;
        $noId = $result->truthState === CalibrationTruthState::NoProviderId;

        return match (true) {
            $clear && $result->topId === $result->truthId                                                => self::AcceptedRight,
            $clear && ($result->topLinksANamedId() || $result->topIsBareRecordOfTruth())                 => self::AcceptedDuplicate,
            $noId && $result->topLinksANamedId()                                                         => self::AcceptedRight,
            $noId && $result->topContradictsTheNamedIds()                                                => self::AcceptedWrong,
            $noId                                                                                        => self::AcceptedUnchecked,
            $result->truthState === CalibrationTruthState::Gone                                          => self::AcceptedMaybeRight,
            $result->truthState === CalibrationTruthState::Moved && $result->topId === $result->movedTo  => self::AcceptedMaybeRight,
            default                                                                                      => self::AcceptedWrong,
        };
    }
}
