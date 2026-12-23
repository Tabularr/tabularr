<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

/**
 * Says on the row of a changed file that its new version lost its Dolby Vision record, which
 * FFmpeg's MOV writer cannot write, so every task that copies a MOV says so without naming it itself.
 */
final class LostDolbyVisionReport
{
    public const string SENTENCE = 'The copy lost its Dolby Vision record and plays without Dolby Vision, because FFmpeg cannot write the record into this MOV.';

    private function __construct() {}

    /**
     * The outcome with the sentence after its summary, and after the reason its output waits in
     * Staged Files, where a row shows that reason. An outcome that changed no file is left as it is.
     */
    public static function annotate(ProcessOutcome $outcome): ProcessOutcome
    {
        if (!$outcome->changed && !$outcome->isStaged()) {
            return $outcome;
        }
        $report = $outcome->report ?? FileReport::summary('');

        return $outcome
            ->withReport($report->withSummary(self::after($report->summary)))
            ->needingALook(self::after($outcome->reviewReason ?? ''));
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
