<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

use App\Config\SettingsRegistry;
use App\MetadataProvider\Matching\MatchQueryForm;
use App\MetadataProvider\Matching\MatchSignal;

/**
 * Folds a run's results into the numbers its results page shows, per name style.
 *
 * - `outcomes`: each outcome at the registry's thresholds, for all titles and per kind, and by
 *   library path, original language and decade.
 * - `curve`: each outcome at every accept score and margin of the registry's grid, per kind.
 * - `floors`: each outcome at the registry's accept score and margin under each title floor of
 *   the registry's list, per kind, so the floor's cost in right accepts can be read.
 * - `forms`: the results whose candidates a retried form of the name found, per form and outcome.
 * - `signals`: how often each signal alone, and the full score, ranks the true id first alone,
 *   ties another candidate, ranks another first or has no value, over titles with a clear truth
 *   the matcher searched for.
 * - `causes`: the wrong accepts and the reviews whose truth is missing, by cause, with a few
 *   folder names of each.
 * - `truth_states`: the answer key's states.
 */
final class CalibrationSummary
{
    /** Folder names kept per cause as examples. */
    private const int EXAMPLES = 8;

    /** The outcomes whose causes are read. */
    private const array CAUSED = [CalibrationOutcome::AcceptedWrong, CalibrationOutcome::ReviewMissing];

    /** The group every result counts in, beside its kind. */
    public const string ALL = 'all';

    /** @var array<string, int> */
    private array $titles = [];

    /** @var array<string, int> */
    private array $withoutYear = [];

    /** @var array<string, array<string, array<string, int>>> style, group, outcome */
    private array $outcomes = [];

    /** @var array<string, array<string, array<string, array<string, int>>>> style, dimension, value, outcome */
    private array $breakdowns = [];

    /** @var array<string, array<string, int>> style, truth state */
    private array $truthStates = [];

    /** @var array<string, array<string, array<string, array<string, int>>>> style, group, point, outcome */
    private array $curve = [];

    /** @var array<string, array<string, array<string, array<string, int>>>> style, group, floor, outcome */
    private array $floors = [];

    /** @var array<string, array<string, array<string, int>>> style, form, outcome */
    private array $forms = [];

    /** @var array<string, array<string, array<string, array<string, int>>>> style, group, signal, verdict */
    private array $signals = [];

    /** @var array<string, array<string, array<string, int>>> style, outcome, cause */
    private array $causeCounts = [];

    /** @var array<string, array<string, array<string, list<string>>>> style, outcome, cause */
    private array $causeExamples = [];

    public function add(CalibrationResult $result): void
    {
        $style = $result->style->value;
        $groups = [self::ALL, $result->kind->value];
        $outcome = $result->outcome->value;
        $this->titles[$style] = ($this->titles[$style] ?? 0) + 1;
        $this->withoutYear[$style] = ($this->withoutYear[$style] ?? 0) + ($result->withoutYear ? 1 : 0);
        $this->truthStates[$style][$result->truthState->value] = ($this->truthStates[$style][$result->truthState->value] ?? 0) + 1;

        foreach ($groups as $group) {
            $this->outcomes[$style][$group][$outcome] = ($this->outcomes[$style][$group][$outcome] ?? 0) + 1;
        }
        $dimensions = [
            'library_path' => $result->libraryPath,
            'language'     => $result->language === '' ? 'Unknown' : $result->language,
            'decade'       => $result->decade === null ? 'Unknown' : (string) $result->decade,
        ];
        foreach ($dimensions as $dimension => $value) {
            $this->breakdowns[$style][$dimension][$value][$outcome] = ($this->breakdowns[$style][$dimension][$value][$outcome] ?? 0) + 1;
        }

        foreach (SettingsRegistry::METADATA_PROVIDER_CALIBRATION_CURVE_SCORES as $score) {
            foreach (SettingsRegistry::METADATA_PROVIDER_CALIBRATION_CURVE_MARGINS as $margin) {
                $point = self::point($score, $margin);
                $graded = $result->outcomeAt($score, $margin)->value;
                foreach ($groups as $group) {
                    $this->curve[$style][$group][$point][$graded] = ($this->curve[$style][$group][$point][$graded] ?? 0) + 1;
                }
            }
        }

        foreach (SettingsRegistry::METADATA_PROVIDER_CALIBRATION_TITLE_FLOORS as $floor) {
            $graded = $result->outcomeAt(SettingsRegistry::METADATA_PROVIDER_MATCH_ACCEPT_SCORE, SettingsRegistry::METADATA_PROVIDER_MATCH_MARGIN, $floor)->value;
            $key = sprintf('%.2f', $floor);
            foreach ($groups as $group) {
                $this->floors[$style][$group][$key][$graded] = ($this->floors[$style][$group][$key][$graded] ?? 0) + 1;
            }
        }
        if ($result->queryForm !== MatchQueryForm::AsWritten) {
            $this->forms[$style][$result->queryForm->value][$outcome] = ($this->forms[$style][$result->queryForm->value][$outcome] ?? 0) + 1;
        }

        if ($result->matcherRan() && $result->answered && $result->truthState === CalibrationTruthState::Clear) {
            $tops = ['score' => $result->topId];
            foreach (MatchSignal::cases() as $signal) {
                $tops[$signal->value] = $result->signalTops[$signal->value] ?? '';
            }
            foreach ($groups as $group) {
                foreach ($tops as $signal => $top) {
                    $verdict = match (true) {
                        $top === ''                        => 'none',
                        $top === CalibrationResult::TIED   => 'tied',
                        $top === $result->truthId          => 'right',
                        default                            => 'wrong',
                    };
                    $this->signals[$style][$group][$signal][$verdict] = ($this->signals[$style][$group][$signal][$verdict] ?? 0) + 1;
                }
            }
        }

        if (in_array($result->outcome, self::CAUSED, true)) {
            $cause = CalibrationCause::of($result)->value;
            $this->causeCounts[$style][$outcome][$cause] = ($this->causeCounts[$style][$outcome][$cause] ?? 0) + 1;
            $examples = $this->causeExamples[$style][$outcome][$cause] ?? [];
            if (count($examples) < self::EXAMPLES) {
                $examples[] = $result->folderName;
            }
            $this->causeExamples[$style][$outcome][$cause] = $examples;
        }
    }

    /**
     * The summary, with the thresholds and weights it was graded at.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $styles = [];
        foreach (NameStyle::cases() as $case) {
            $style = $case->value;
            if (!isset($this->titles[$style])) {
                continue;
            }
            $styles[$style] = [
                'label'          => $case->label(),
                'titles'         => $this->titles[$style],
                'without_year'   => $this->withoutYear[$style] ?? 0,
                'outcomes'       => $this->outcomes[$style] ?? [],
                'breakdowns'     => $this->breakdowns[$style] ?? [],
                'truth_states'   => $this->truthStates[$style] ?? [],
                'curve'          => $this->curve[$style] ?? [],
                'floors'         => $this->floors[$style] ?? [],
                'forms'          => $this->forms[$style] ?? [],
                'signals'        => $this->signals[$style] ?? [],
                'cause_counts'   => $this->causeCounts[$style] ?? [],
                'cause_examples' => $this->causeExamples[$style] ?? [],
            ];
        }

        return [
            'thresholds' => [
                'accept' => SettingsRegistry::METADATA_PROVIDER_MATCH_ACCEPT_SCORE,
                'margin' => SettingsRegistry::METADATA_PROVIDER_MATCH_MARGIN,
                'title_floor' => SettingsRegistry::METADATA_PROVIDER_MATCH_TITLE_FLOOR,
            ],
            'weights' => SettingsRegistry::METADATA_PROVIDER_MATCH_WEIGHTS,
            'styles'  => $styles,
        ];
    }

    /** The key of one point of the curve. */
    public static function point(float $score, float $margin): string
    {
        return sprintf('%.2f|%.2f', $score, $margin);
    }
}
