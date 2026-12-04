<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MatchQueryForm;
use App\MetadataProvider\Matching\MatchSignal;
use App\MetadataProvider\Matching\MatchVerdict;
use App\MetadataProvider\Matching\TitleSimilarity;

/**
 * One row of `runtime.metadataprovider_calibration_results`: one title under one name style,
 * its answer key, what answered it and how it was graded.
 *
 * `$sourceAnswer` names the source whose id answered at Folder level, '' when the matcher ran.
 * `$queryForm` is how the matcher wrote the name of the search that found the candidates.
 * `$truthRank` is the 1-based place of the key's id among the candidates, 0 when absent, and a
 * moved id counts at the id it moved to. `$signalTops` holds, for each signal, the candidate
 * that signal alone would rank first. `$candidates` keeps the best few with their signals and
 * the ids their details link them to, empty for a candidate whose details were not read.
 */
final readonly class CalibrationResult
{
    /** The signal top of a signal whose highest value several candidates share. */
    public const string TIED = '~tied';

    /** Two signal values closer than this are a tie. */
    private const float TIE_TOLERANCE = 0.000001;

    /**
     * @param array<string, array<string, string>> $named
     * @param array<value-of<MatchSignal>, string> $signalTops
     * @param list<array{id: string, title: string, year: ?int, language: string, rank: int, score: float, detailed: bool, signals: array<string, ?float>, ids: array<string, string>}> $candidates
     */
    public function __construct(
        public int $runId,
        public int $mediaTitleId,
        public NameStyle $style,
        public MediaKind $kind,
        public string $libraryPath,
        public ?int $decade,
        public string $language,
        public string $folderName,
        public string $queryName,
        public ?int $queryYear,
        public CalibrationTruthState $truthState,
        public string $truthId,
        public string $movedTo,
        public array $named,
        public string $truthTitle,
        public ?int $truthYear,
        public string $sourceAnswer,
        public string $sourceAnswerId,
        public bool $answered,
        public bool $withoutYear,
        public int $candidateCount,
        public string $topId,
        public float $topScore,
        public float $margin,
        public int $truthRank,
        public array $signalTops,
        public array $candidates,
        public CalibrationOutcome $outcome,
        public MatchQueryForm $queryForm = MatchQueryForm::AsWritten,
    ) {}

    /** The row of a title the matcher searched for, graded at the registry's thresholds. */
    public static function fromVerdict(int $runId, CalibrationTitle $title, NameStyle $style, CalibrationTruth $truth, MatchVerdict $verdict): self
    {
        $expected = $truth->state === CalibrationTruthState::Moved ? $truth->movedTo : $truth->providerId;
        $truthRank = 0;
        foreach ($verdict->candidates as $place => $candidate) {
            if ($expected !== '' && $candidate->providerId === $expected) {
                $truthRank = $place + 1;
                break;
            }
        }
        $top = $verdict->top();

        return self::graded(new self(
            $runId,
            $title->mediaTitleId,
            $style,
            $title->kind,
            $title->libraryPath,
            $title->decade(),
            $title->language,
            $title->folderName(),
            $verdict->query->name,
            $verdict->query->year,
            $truth->state,
            $truth->providerId,
            $truth->movedTo,
            $truth->named,
            $truth->title,
            $truth->year,
            '',
            '',
            $verdict->answered,
            $verdict->withoutYear,
            count($verdict->candidates),
            $top === null ? '' : $top->providerId,
            $top === null ? 0.0 : $top->score,
            $verdict->margin(),
            $truthRank,
            self::signalTops($verdict->candidates),
            array_map(self::candidateRow(...), array_slice($verdict->candidates, 0, SettingsRegistry::METADATA_PROVIDER_MATCH_CANDIDATES_KEPT)),
            CalibrationOutcome::Unanswered,
            $verdict->form,
        ));
    }

    /** The row of a title a source's id answered at Folder level, before the matcher ran. */
    public static function fromSource(int $runId, CalibrationTitle $title, NameStyle $style, string $name, ?int $year, CalibrationTruth $truth, string $source, string $providerId): self
    {
        return self::graded(new self(
            $runId,
            $title->mediaTitleId,
            $style,
            $title->kind,
            $title->libraryPath,
            $title->decade(),
            $title->language,
            $title->folderName(),
            $name,
            $year,
            $truth->state,
            $truth->providerId,
            $truth->movedTo,
            $truth->named,
            $truth->title,
            $truth->year,
            $source,
            $providerId,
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
        ));
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $named = [];
        foreach (RowCast::jsonToMap($row['named_json'] ?? null, $problem) as $source => $ids) {
            $named[$source] = is_array($ids) ? array_map(RowCast::string(...), array_filter($ids, is_string(...), ARRAY_FILTER_USE_KEY)) : [];
        }
        $tops = [];
        $storedTops = RowCast::jsonToMap($row['signal_tops_json'] ?? null, $problem);
        foreach (MatchSignal::cases() as $signal) {
            if (isset($storedTops[$signal->value])) {
                $tops[$signal->value] = RowCast::string($storedTops[$signal->value]);
            }
        }
        $candidates = [];
        foreach (RowCast::jsonToMap($row['candidates_json'] ?? null, $problem) as $candidate) {
            if (is_array($candidate)) {
                $candidates[] = self::candidateFromArray($candidate);
            }
        }

        return new self(
            RowCast::int($row['run_id'] ?? null),
            RowCast::int($row['media_title_id'] ?? null),
            NameStyle::tryFrom(RowCast::string($row['style'] ?? null)) ?? NameStyle::AsNamed,
            MediaKind::tryFrom(RowCast::string($row['kind'] ?? null)) ?? MediaKind::Movie,
            RowCast::string($row['library_path'] ?? null),
            RowCast::nullableInt($row['decade'] ?? null),
            RowCast::string($row['language'] ?? null),
            RowCast::string($row['folder_name'] ?? null),
            RowCast::string($row['query_name'] ?? null),
            RowCast::nullableInt($row['query_year'] ?? null),
            CalibrationTruthState::tryFrom(RowCast::string($row['truth_state'] ?? null)) ?? CalibrationTruthState::Unknown,
            RowCast::string($row['truth_id'] ?? null),
            RowCast::string($row['moved_to'] ?? null),
            $named,
            RowCast::string($row['truth_title'] ?? null),
            RowCast::nullableInt($row['truth_year'] ?? null),
            RowCast::string($row['source_answer'] ?? null),
            RowCast::string($row['source_answer_id'] ?? null),
            RowCast::bool($row['answered'] ?? null),
            RowCast::bool($row['without_year'] ?? null),
            RowCast::int($row['candidate_count'] ?? null),
            RowCast::string($row['top_id'] ?? null),
            RowCast::float($row['top_score'] ?? null),
            RowCast::float($row['margin'] ?? null),
            RowCast::int($row['truth_rank'] ?? null),
            $tops,
            $candidates,
            CalibrationOutcome::tryFrom(RowCast::string($row['outcome'] ?? null)) ?? CalibrationOutcome::Unanswered,
            MatchQueryForm::tryFrom(RowCast::string($row['query_form'] ?? null)) ?? MatchQueryForm::AsWritten,
        );
    }

    /** This result graded again at an accept score, a margin and a title floor. */
    public function outcomeAt(float $acceptScore, float $margin, float $titleFloor = SettingsRegistry::METADATA_PROVIDER_MATCH_TITLE_FLOOR): CalibrationOutcome
    {
        return CalibrationOutcome::grade($this, $acceptScore, $margin, $titleFloor);
    }

    /** The title signal of the top candidate, 0 when there is none or it has no value. */
    public function topTitleSignal(): float
    {
        return $this->candidates[0]['signals'][MatchSignal::Title->value] ?? 0.0;
    }

    /**
     * Whether the top candidate's details link it to an id a source names for this title, in any
     * scheme, so the provider itself says the candidate is the title the library holds.
     */
    public function topLinksANamedId(): bool
    {
        $top = $this->candidates[0] ?? null;
        foreach ($top['ids'] ?? [] as $scheme => $id) {
            if ($id !== ($top['id'] ?? '') && $this->namesId($scheme, $id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the top candidate's details link it, in a scheme a source names an id in, only to
     * ids no source names, so the provider itself says the candidate is another title.
     */
    public function topContradictsTheNamedIds(): bool
    {
        $top = $this->candidates[0] ?? null;
        $differs = false;
        foreach ($top['ids'] ?? [] as $scheme => $id) {
            if ($id === ($top['id'] ?? '') || $id === '' || !$this->namesScheme($scheme)) {
                continue;
            }
            if ($this->namesId($scheme, $id)) {
                return false;
            }
            $differs = true;
        }

        return $differs;
    }

    /** Whether a source or the folder names an id in this scheme for the title. */
    private function namesScheme(string $scheme): bool
    {
        foreach ($this->named as $ids) {
            if (($ids[$scheme] ?? '') !== '') {
                return true;
            }
        }

        return false;
    }

    /** Whether a source or the folder names this id for the title. */
    public function namesId(string $scheme, string $id): bool
    {
        foreach ($this->named as $ids) {
            if (($ids[$scheme] ?? '') === $id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the top candidate is a bare record of the truth: its details were read and link it
     * to no other id, it has the truth's name, and it or the truth has no year.
     */
    public function topIsBareRecordOfTruth(): bool
    {
        $top = $this->candidates[0] ?? null;
        if ($top === null || !$top['detailed'] || $top['ids'] === [] || $this->truthTitle === '') {
            return false;
        }
        foreach ($top['ids'] as $id) {
            if ($id !== $top['id']) {
                return false;
            }
        }

        return ($top['year'] === null || $this->truthYear === null)
            && TitleSimilarity::similarity($top['title'], $this->truthTitle) >= CalibrationCause::SAME_NAME;
    }

    /** Whether the matcher ran for this title, so its candidates and signals are graded. */
    public function matcherRan(): bool
    {
        return $this->sourceAnswer === '';
    }

    private static function graded(self $result): self
    {
        return new self(
            $result->runId,
            $result->mediaTitleId,
            $result->style,
            $result->kind,
            $result->libraryPath,
            $result->decade,
            $result->language,
            $result->folderName,
            $result->queryName,
            $result->queryYear,
            $result->truthState,
            $result->truthId,
            $result->movedTo,
            $result->named,
            $result->truthTitle,
            $result->truthYear,
            $result->sourceAnswer,
            $result->sourceAnswerId,
            $result->answered,
            $result->withoutYear,
            $result->candidateCount,
            $result->topId,
            $result->topScore,
            $result->margin,
            $result->truthRank,
            $result->signalTops,
            $result->candidates,
            $result->outcomeAt(SettingsRegistry::METADATA_PROVIDER_MATCH_ACCEPT_SCORE, SettingsRegistry::METADATA_PROVIDER_MATCH_MARGIN),
            $result->queryForm,
        );
    }

    /**
     * The candidate each signal alone ranks first: the one with the highest value, {@see TIED}
     * when several share it, and none when no candidate has a value. A tie is not broken by
     * the provider's order, so a signal is credited only for what it tells apart itself.
     *
     * @param list<MatchCandidate> $candidates
     * @return array<value-of<MatchSignal>, string>
     */
    private static function signalTops(array $candidates): array
    {
        $tops = [];
        foreach (MatchSignal::cases() as $signal) {
            $best = null;
            $leaders = [];
            foreach ($candidates as $candidate) {
                $value = $candidate->signal($signal);
                if ($value === null) {
                    continue;
                }
                if ($best === null || $value > $best + self::TIE_TOLERANCE) {
                    $best = $value;
                    $leaders = [$candidate->providerId];
                } elseif (abs($value - $best) <= self::TIE_TOLERANCE) {
                    $leaders[] = $candidate->providerId;
                }
            }
            if ($leaders !== []) {
                $tops[$signal->value] = count($leaders) === 1 ? $leaders[0] : self::TIED;
            }
        }

        return $tops;
    }

    /** @return array{id: string, title: string, year: ?int, language: string, rank: int, score: float, detailed: bool, signals: array<string, ?float>, ids: array<string, string>} */
    private static function candidateRow(MatchCandidate $candidate): array
    {
        return [
            'id'       => $candidate->providerId,
            'title'    => $candidate->title,
            'year'     => $candidate->year,
            'language' => $candidate->originalLanguageCode,
            'rank'     => $candidate->rank,
            'score'    => round($candidate->score, 4),
            'detailed' => $candidate->detailed,
            'signals'  => array_map(static fn(?float $value): ?float => $value === null ? null : round($value, 4), $candidate->signals),
            'ids'      => $candidate->externalIds,
        ];
    }

    /**
     * @param array<mixed> $row
     * @return array{id: string, title: string, year: ?int, language: string, rank: int, score: float, detailed: bool, signals: array<string, ?float>, ids: array<string, string>}
     */
    private static function candidateFromArray(array $row): array
    {
        $signals = [];
        $stored = is_array($row['signals'] ?? null) ? $row['signals'] : [];
        foreach (MatchSignal::cases() as $signal) {
            $signals[$signal->value] = RowCast::nullableFloat($stored[$signal->value] ?? null);
        }
        $ids = [];
        foreach (is_array($row['ids'] ?? null) ? $row['ids'] : [] as $scheme => $id) {
            if (is_string($scheme) && is_string($id) && $id !== '') {
                $ids[$scheme] = $id;
            }
        }

        return [
            'id'       => RowCast::string($row['id'] ?? null),
            'title'    => RowCast::string($row['title'] ?? null),
            'year'     => RowCast::nullableInt($row['year'] ?? null),
            'language' => RowCast::string($row['language'] ?? null),
            'rank'     => RowCast::int($row['rank'] ?? null),
            'score'    => RowCast::float($row['score'] ?? null),
            'detailed' => Cast::toBool($row['detailed'] ?? null),
            'signals'  => $signals,
            'ids'      => $ids,
        ];
    }
}
