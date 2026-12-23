<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

/**
 * Says on the row of a changed file that its new version lost its Dolby Vision record, which neither
 * FFmpeg nor Tabularr could write into it, so every task that copies a MOV says so without naming it itself.
 */
final class LostDolbyVisionReport
{
    public const string SENTENCE = 'The copy lost its Dolby Vision record and plays without Dolby Vision, because the record could not be written into this MOV.';

    private function __construct() {}

    /**
     * The outcome with the sentence after its summary. An output that waits in Staged Files has it after
     * the reason it waits, which its row there shows, and as a detail in the task monitor, because the
     * summary is a short label in Staged Files. An outcome that changed no file is left as it is.
     */
    public static function annotate(ProcessOutcome $outcome): ProcessOutcome
    {
        $report = $outcome->report ?? FileReport::summary('');
        if ($outcome->isStaged()) {
            return $outcome
                ->withReport($report->withDetail(FileReportDetail::text(self::SENTENCE)))
                ->needingALook(self::after($outcome->reviewReason ?? ''));
        }

        return $outcome->changed ? $outcome->withReport($report->withSummary(self::after($report->summary))) : $outcome;
    }

    private static function after(string $text): string
    {
        $text = rtrim($text);

        return match (true) {
            $text === ''                                    => self::SENTENCE,
            preg_match('/[.!?]$/u', $text) === 1            => $text . ' ' . self::SENTENCE,
            default                                         => $text . '. ' . self::SENTENCE,
        };
    }
}
