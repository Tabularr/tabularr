<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Language;

/**
 * The languages one text could be in, built by `TextLanguageDetector`.
 *
 * A mass is the share of the text a language accounts for. `sources` names the script that
 * contributed most of each mass, because Serbian is proposed by both Latin and Cyrillic.
 */
final class LanguageCandidates
{
    /** @var array<string, float> */
    public array $masses = [];

    /** @var array<string, WritingSystem> */
    public array $sources = [];

    /** @var array<string, WordScore> The word tally of each shared script, by script name. */
    public array $wordScores = [];

    /** @var array<string, WordScore> The word tally of every script judged, by script name. */
    public array $tallies = [];

    /** @var array<string, float> */
    private array $largestContribution = [];

    public function add(string $language, float $mass, WritingSystem $script): void
    {
        $this->masses[$language] = ($this->masses[$language] ?? 0.0) + $mass;
        if ($mass > ($this->largestContribution[$language] ?? 0.0)) {
            $this->largestContribution[$language] = $mass;
            $this->sources[$language] = $script;
        }
    }
}
