<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Language;

/**
 * Reads which language a subtitle's text is written in, with a confidence and a runner-up.
 *
 * The script decides first. A script only one language writes, such as Greek, Thai or
 * Hangul, names that language. Where a script is shared, the common words of each language
 * in `LanguageVocabulary` are counted, and a word several languages share counts for each
 * of them in proportion. The two leaders of one script are then compared on the words only
 * one of them lists, which is what separates close neighbors such as Danish and Norwegian.
 *
 * The confidence is the weakest of four factors: how much text there is, how much of it the
 * leader's words cover, how much of it reads as a second language, and how far the leader is
 * ahead of the runner-up.
 */
final class TextLanguageDetector
{
    /** A script holding less of the text than this does not propose candidates. */
    private const float MIN_SCRIPT_SHARE = 0.05;

    /** Kana from this share of the Han and kana letters make Han text Japanese. */
    private const float JAPANESE_KANA_SHARE = 0.1;

    /** Weighted letters below which a single-language script cannot be judged, and from which it is fully judged. */
    private const int MIN_LETTERS = 30;
    private const int FULL_LETTERS = 300;

    /** Common-word hits below which a shared script cannot be judged, and from which it is fully judged. */
    private const int MIN_WORD_HITS = 5;
    private const int FULL_WORD_HITS = 30;

    /** The part of the share a list must cover, below which the text may be in a language not listed. */
    private const float MIN_COVERAGE = 0.75;

    /**
     * Different listed words of the leader, below which the text may be a language not listed, and from which it is not.
     *
     * A language outside the lists can still repeat a few short words that one list holds,
     * such as `mi` and `vi`, so coverage alone reads it as that language.
     */
    private const int MIN_DISTINCT_WORDS = 8;
    private const int FULL_DISTINCT_WORDS = 25;

    /** The runner-up's ratio to the leader from which the lead counts in full. A ratio of 1 is a tie. */
    private const float CLEAR_RATIO = 0.4;

    /** Hits on words only the leader lists, below which two neighbors cannot be told apart, and from which they fully can. */
    private const int MIN_DISTINCT_HITS = 3;
    private const int FULL_DISTINCT_HITS = 16;

    /** The share of text in a second language from which the text starts to read as mixed, and where it is an even mix. */
    private const float MIXED_SHARE = 0.1;
    private const float EVEN_SHARE = 0.5;

    /** Lines needing a winner before the line-by-line mix is counted. */
    private const int MIN_WON_LINES = 10;

    /** A line's leader must be ahead by this much to win the line. */
    private const float LINE_WIN_MARGIN = 1.0;

    /**
     * The share of words with a letter the leader does not write up to which they are borrowed words
     * and names, and from which the text is in another language.
     */
    private const float BORROWED_SHARE = 0.02;
    private const float FOREIGN_SHARE = 0.08;

    /** The share of words in a script's second language from which the text may be in it, and from which it is. */
    private const float MIN_NEIGHBOR_COVERAGE = 0.08;
    private const float FULL_NEIGHBOR_COVERAGE = 0.25;

    private const string WORD = "/[\\p{L}\\p{M}]+(?:'[\\p{L}\\p{M}]+)*/u";

    /** @var array<string, list<string>> Normalized word to the languages that list it. */
    private readonly array $wordLanguages;

    /** @var array<string, true> The languages a list names. */
    private readonly array $listedLanguages;

    /** @var array<string, true> The languages a script names on its own. */
    private readonly array $scriptLanguages;

    /** @var array<string, array<string, string>> Script to each language written in it to a pattern of the letters it does not write. */
    private readonly array $foreignLetters;

    /** @var array<string, array<string, float>> Script to each language listed in it to the share of a text its list must cover. */
    private readonly array $mustCover;

    /** @var array<string, list<string>> A script that names a language to the other languages listed in it. */
    private readonly array $scriptNeighbors;

    private readonly string $scriptPattern;

    public function __construct(
        private readonly SubtitleTextStripper $stripper,
        LanguageVocabulary $vocabulary,
    ) {
        $listedLanguages = [];
        $wordLanguages = [];
        $foreignLetters = [];
        $scriptNeighbors = [];
        $mustCover = [];
        foreach ($vocabulary->lists() as $list) {
            $language = $list['language'];
            $script = $list['script'];
            $listedLanguages[$language] = true;
            $mustCover[$script->value][$language] = $list['share'];
            $foreign = LanguageLetters::foreignTo($list['key']);
            if ($foreign !== null) {
                $foreignLetters[$script->value][$language] = $foreign;
            }
            if ($script->language() !== null && $script->language() !== $language) {
                $scriptNeighbors[$script->value][] = $language;
            }
            foreach ($list['words'] as $word) {
                $normalized = $this->normalize($word);
                $languages = $wordLanguages[$normalized] ?? [];
                if (!in_array($language, $languages, true)) {
                    $languages[] = $language;
                }
                $wordLanguages[$normalized] = $languages;
            }
        }
        $this->listedLanguages = $listedLanguages;
        $this->wordLanguages = $this->sharedLists($wordLanguages);

        $scriptLanguages = [];
        foreach (WritingSystem::cases() as $script) {
            $language = $script->language();
            if ($language === null) {
                continue;
            }
            $scriptLanguages[$language] = true;
            $foreign = LanguageLetters::foreignTo($language);
            if ($foreign !== null) {
                $foreignLetters[$script->value][$language] = $foreign;
            }
        }
        $this->scriptLanguages = $scriptLanguages;
        $this->foreignLetters = $foreignLetters;
        $this->mustCover = $mustCover;
        $this->scriptNeighbors = $scriptNeighbors;

        $groups = array_map(
            static fn(WritingSystem $script): string => '(?<' . $script->value . '>[' . $script->characterClass() . ']+)',
            WritingSystem::cases(),
        );
        $this->scriptPattern = '/' . implode('|', $groups) . '/u';
    }

    /**
     * The same map with one copy of each list of languages, because most words belong to one language
     * and thousands of equal lists would hold most of the detector's memory.
     *
     * @param array<string, list<string>> $wordLanguages
     * @return array<string, list<string>>
     */
    private function sharedLists(array $wordLanguages): array
    {
        $copies = [];
        foreach ($wordLanguages as $word => $languages) {
            $wordLanguages[$word] = $copies[implode(' ', $languages)] ??= $languages;
        }

        return $wordLanguages;
    }

    /**
     * Whether the detector can answer for an ISO2 tag, directly or through a code that agrees with it.
     *
     * A tag it cannot answer for, such as Zulu, never matches a detection, so a caller
     * comparing the two would report every such subtitle as mislabeled.
     */
    public function canRead(string $iso2): bool
    {
        foreach (LanguageDetection::agreeingLanguages($iso2) as $language) {
            if (isset($this->listedLanguages[$language]) || isset($this->scriptLanguages[$language])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The uppercase two-letter codes the detector can answer, which the manual and the documents list.
     * Bosnian has no word list, because its words are those of Croatian and Serbian.
     *
     * @return list<string>
     */
    public function languages(): array
    {
        $codes = array_keys($this->listedLanguages + $this->scriptLanguages + ['BS' => true]);
        sort($codes);

        return $codes;
    }

    /** The language of subtitle text, one line of dialogue per line. */
    public function detect(string $text): LanguageDetection
    {
        [$letters, $linesByScript] = $this->tallyScripts($this->stripper->strip($text));
        $total = array_sum($letters);
        if ($total === 0) {
            return LanguageDetection::undetermined();
        }

        $candidates = $this->candidates($letters, $linesByScript, $total);
        if ($candidates->masses === []) {
            return new LanguageDetection(null, 0.0, null, 0.0, LanguageEvidence::Unrecognized);
        }
        $ranked = array_keys($candidates->masses);
        $best = $ranked[0];
        $runnerUp = $ranked[1] ?? null;
        $ratio = $runnerUp === null ? 0.0 : $candidates->masses[$runnerUp] / $candidates->masses[$best];

        $source = $candidates->sources[$best];
        $score = $candidates->wordScores[$source->value] ?? null;
        $distinctHits = null;
        if ($score !== null && $runnerUp !== null && $candidates->sources[$runnerUp] === $source) {
            [$leading, $trailing] = $this->distinctHits($best, $runnerUp, $score, $source);
            if ($trailing > $leading) {
                [$best, $runnerUp, $leading, $trailing] = [$runnerUp, $best, $trailing, $leading];
            }
            $ratio = $leading === 0 ? 1.0 : $trailing / $leading;
            $distinctHits = $leading;
        }

        $shares = array_values($letters);
        $factors = $this->factors($best, $source, $letters[$source->value], $candidates->tallies[$source->value], ($shares[1] ?? 0) / $total, $ratio, $distinctHits);

        $language = $best;
        $western = $source === WritingSystem::Latin && in_array($best, ['HR', 'SR'], true)
            ? SerboCroatianForms::croatianOrBosnian($candidates->tallies[$source->value]->wordCounts)
            : null;
        if ($western !== null) {
            [$language, $certainty] = $western;
            if (in_array($runnerUp, ['HR', 'SR'], true)) {
                $runnerUp = $language === 'BS' ? 'HR' : 'BS';
            }
            $factors[LanguageEvidence::Close->value] = $language === 'BS' ? $certainty : min($factors[LanguageEvidence::Close->value], $certainty);
        }
        $confidence = min($factors);
        $evidence = $this->evidence($factors, $confidence);

        return new LanguageDetection($language, round($confidence, 3), $runnerUp, round($ratio, 3), $evidence);
    }

    /**
     * Weighted letters per script, largest first, and each line filed under its main script.
     *
     * @param list<string> $lines
     * @return array{array<string, int>, array<string, list<string>>}
     */
    private function tallyScripts(array $lines): array
    {
        $letters = [];
        $linesByScript = [];
        foreach ($lines as $line) {
            $counts = $this->countLetters($line);
            if ($counts === []) {
                continue;
            }
            foreach ($counts as $script => $count) {
                $letters[$script] = ($letters[$script] ?? 0) + $count;
            }
            arsort($counts);
            $linesByScript[(string) array_key_first($counts)][] = $line;
        }

        $letters = $this->foldHanAndKana($letters);
        arsort($letters);

        return [$letters, $linesByScript];
    }

    /**
     * Every language any script proposes, weighted by that script's share of the text.
     *
     * @param array<string, int> $letters
     * @param array<string, list<string>> $linesByScript
     */
    private function candidates(array $letters, array $linesByScript, int $total): LanguageCandidates
    {
        $candidates = new LanguageCandidates();
        foreach ($letters as $scriptName => $count) {
            $share = $count / $total;
            if ($share < self::MIN_SCRIPT_SHARE) {
                continue;
            }
            $script = WritingSystem::from($scriptName);
            $score = $this->scoreWords($linesByScript[$scriptName] ?? []);
            $candidates->tallies[$scriptName] = $score;
            $language = $script->language();
            if ($language !== null) {
                $this->addScriptLanguages($candidates, $language, $share, $script, $score);
                continue;
            }
            $candidates->wordScores[$scriptName] = $score;
            $sum = array_sum($score->scores);
            foreach ($score->scores as $candidate => $points) {
                $candidates->add($candidate, $share * $points / $sum, $script);
            }
        }
        arsort($candidates->masses);

        return $candidates;
    }

    /**
     * The language a script names, beside each other language listed in that script by how much of the
     * text its words cover. Hebrew letters name Hebrew, and Yiddish is told from it by its words.
     */
    private function addScriptLanguages(LanguageCandidates $candidates, string $language, float $share, WritingSystem $script, WordScore $score): void
    {
        $own = 1.0;
        foreach ($this->scriptNeighbors[$script->value] ?? [] as $neighbor) {
            $coverage = $score->words === 0 ? 0.0 : ($score->hits[$neighbor] ?? 0) / $score->words;
            $reads = $this->ramp($coverage, self::MIN_NEIGHBOR_COVERAGE, self::FULL_NEIGHBOR_COVERAGE);
            if ($reads > 0.0) {
                $candidates->add($neighbor, $share * $reads, $script);
                $own = min($own, 1.0 - $reads);
            }
        }
        if ($own > 0.0) {
            $candidates->add($language, $share * $own, $script);
        }
    }

    /** The share of the words of a script that hold a letter the language does not write. */
    private function foreignShare(WordScore $score, WritingSystem $script, string $language): float
    {
        $pattern = $this->foreignLetters[$script->value][$language] ?? null;
        if ($pattern === null || $score->words === 0) {
            return 0.0;
        }
        $foreign = 0;
        foreach ($score->wordCounts as $word => $count) {
            $foreign += preg_match($pattern, (string) $word) === 1 ? $count : 0;
        }

        return $foreign / $score->words;
    }

    /**
     * Hits on words that only the leader lists, or that hold a letter only the leader writes, and the
     * same of the runner-up.
     *
     * @return array{int, int}
     */
    private function distinctHits(string $leader, string $runnerUp, WordScore $score, WritingSystem $script): array
    {
        $notLeader = $this->foreignLetters[$script->value][$leader] ?? null;
        $notRunnerUp = $this->foreignLetters[$script->value][$runnerUp] ?? null;
        $spelling = NeighborSpellings::separates($leader, $runnerUp);
        $leading = 0;
        $trailing = 0;
        foreach ($score->wordCounts as $word => $count) {
            $languages = $this->wordLanguages[$word] ?? [];
            $inLeader = in_array($leader, $languages, true);
            $inRunnerUp = in_array($runnerUp, $languages, true);
            if (!$inLeader && !$inRunnerUp && $notLeader !== null && $notRunnerUp !== null) {
                $inLeader = preg_match($notLeader, (string) $word) !== 1;
                $inRunnerUp = preg_match($notRunnerUp, (string) $word) !== 1;
            }
            if ($spelling && $inLeader === $inRunnerUp) {
                $inLeader = NeighborSpellings::isWrittenIn((string) $word, $leader);
                $inRunnerUp = NeighborSpellings::isWrittenIn((string) $word, $runnerUp);
            }
            if ($inLeader && !$inRunnerUp) {
                $leading += $count;
            } elseif ($inRunnerUp && !$inLeader) {
                $trailing += $count;
            }
        }

        return [$leading, $trailing];
    }

    /**
     * Each factor of the confidence, keyed by the evidence value it limits.
     *
     * The order breaks ties, so a text that is both short and close reads as too short.
     *
     * @param WordScore $score the words of the leader's script
     * @param ?int $distinctHits Hits on words only the leader lists, when the runner-up shares its script.
     * @return non-empty-array<string, float>
     */
    private function factors(
        string $best,
        WritingSystem $script,
        int $scriptLetters,
        WordScore $score,
        float $secondScriptShare,
        float $ratio,
        ?int $distinctHits,
    ): array {
        $secondShare = $secondScriptShare;
        $hits = $score->hits[$best] ?? 0;
        $mustCover = $this->mustCover[$script->value][$best] ?? null;
        $recognized = 1.0;
        if ($mustCover !== null) {
            $coverage = $score->words === 0 ? 0.0 : $hits / $score->words;
            $recognized = min($recognized, $this->ramp($coverage, self::MIN_COVERAGE * $mustCover, $mustCover));
        }
        if ($script->language() !== null) {
            $tooShort = $this->ramp($scriptLetters, self::MIN_LETTERS, self::FULL_LETTERS);
        } else {
            $tooShort = $this->ramp($hits, self::MIN_WORD_HITS, self::FULL_WORD_HITS);
            $distinctWords = 0;
            foreach ($score->wordCounts as $word => $count) {
                $distinctWords += in_array($best, $this->wordLanguages[$word] ?? [], true) ? 1 : 0;
            }
            $recognized = min($recognized, $this->ramp($distinctWords, self::MIN_DISTINCT_WORDS, self::FULL_DISTINCT_WORDS));
            $secondShare = max($secondShare, $score->secondLineShare($best, self::MIN_WON_LINES));
        }

        $mixed = $this->ramp(self::EVEN_SHARE - $secondShare, 0.0, self::EVEN_SHARE - self::MIXED_SHARE);
        if ($mixed >= LanguageDetection::RELIABLE_CONFIDENCE) {
            $recognized = min($recognized, $this->ramp(self::FOREIGN_SHARE - $this->foreignShare($score, $script, $best), 0.0, self::FOREIGN_SHARE - self::BORROWED_SHARE));
        }

        $factors = [LanguageEvidence::TooShort->value => $tooShort, LanguageEvidence::Unrecognized->value => $recognized];
        $factors[LanguageEvidence::Mixed->value] = $mixed;
        $factors[LanguageEvidence::Close->value] = $this->ramp(1.0 - $ratio, 0.0, 1.0 - self::CLEAR_RATIO);
        if ($distinctHits !== null) {
            $factors[LanguageEvidence::Close->value] = min(
                $factors[LanguageEvidence::Close->value],
                $this->ramp($distinctHits, self::MIN_DISTINCT_HITS, self::FULL_DISTINCT_HITS),
            );
        }

        return $factors;
    }

    /**
     * What limits the confidence. A text in two languages whose lines both win is mixed, even where
     * the two score alike, because a person who reads the reason sees two languages in it.
     *
     * @param non-empty-array<string, float> $factors
     */
    private function evidence(array $factors, float $confidence): LanguageEvidence
    {
        if ($confidence >= LanguageDetection::RELIABLE_CONFIDENCE) {
            return LanguageEvidence::Sufficient;
        }
        $evidence = LanguageEvidence::from((string) array_search($confidence, $factors, true));

        return $evidence === LanguageEvidence::Close && $factors[LanguageEvidence::Mixed->value] < LanguageDetection::RELIABLE_CONFIDENCE
            ? LanguageEvidence::Mixed
            : $evidence;
    }

    /** A value's position between a floor, which scores 0, and a ceiling, which scores 1. */
    private function ramp(float $value, float $floor, float $ceiling): float
    {
        if ($value <= $floor) {
            return 0.0;
        }
        if ($value >= $ceiling) {
            return 1.0;
        }

        return ($value - $floor) / ($ceiling - $floor);
    }

    /**
     * Weighted letters of each script in one line.
     *
     * @return array<string, int>
     */
    private function countLetters(string $line): array
    {
        if (preg_match('/[^\x00-\x7F]/', $line) !== 1) {
            $count = preg_match_all('/[A-Za-z]/', $line);

            return $count > 0 ? [WritingSystem::Latin->value => $count] : [];
        }

        $counts = [];
        preg_match_all($this->scriptPattern, $line, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($matches as $match) {
            foreach (WritingSystem::cases() as $script) {
                $run = $match[$script->value] ?? null;
                if ($run === null) {
                    continue;
                }
                $counts[$script->value] = ($counts[$script->value] ?? 0) + mb_strlen($run) * $script->letterWeight();
                break;
            }
        }

        return $counts;
    }

    /**
     * Moves Han letters to Japanese when kana sit beside them, and stray kana to Chinese otherwise.
     *
     * @param array<string, int> $letters
     * @return array<string, int>
     */
    private function foldHanAndKana(array $letters): array
    {
        $han = $letters[WritingSystem::Han->value] ?? 0;
        $kana = $letters[WritingSystem::Kana->value] ?? 0;
        if ($han === 0 || $kana === 0) {
            return $letters;
        }
        unset($letters[WritingSystem::Han->value], $letters[WritingSystem::Kana->value]);
        $target = $kana / ($han + $kana) >= self::JAPANESE_KANA_SHARE ? WritingSystem::Kana : WritingSystem::Han;
        $letters[$target->value] = $han + $kana;

        return $letters;
    }

    /**
     * Scores the lines of one shared script against every word list.
     *
     * @param list<string> $lines
     */
    private function scoreWords(array $lines): WordScore
    {
        $score = new WordScore();
        foreach ($lines as $line) {
            $lineScores = [];
            foreach ($this->words($line) as $word) {
                $score->words++;
                $score->wordCounts[$word] = ($score->wordCounts[$word] ?? 0) + 1;
                $languages = $this->wordLanguages[$word] ?? [];
                if ($languages === []) {
                    continue;
                }
                $weight = 1 / count($languages);
                foreach ($languages as $language) {
                    $score->scores[$language] = ($score->scores[$language] ?? 0.0) + $weight;
                    $score->hits[$language] = ($score->hits[$language] ?? 0) + 1;
                    $lineScores[$language] = ($lineScores[$language] ?? 0.0) + $weight;
                }
            }
            $score->addLine($lineScores, self::LINE_WIN_MARGIN);
        }

        return $score;
    }

    /**
     * The normalized words of one line.
     *
     * A word with an apostrophe that no list names splits into its elided prefix and the
     * rest, so `l'homme` counts as `l'` and `homme`.
     *
     * @return list<string>
     */
    private function words(string $line): array
    {
        preg_match_all(self::WORD, $this->normalize($line), $matches);
        $words = [];
        foreach ($matches[0] as $word) {
            $apostrophe = strpos($word, "'");
            if ($apostrophe === false || isset($this->wordLanguages[$word])) {
                $words[] = $word;
                continue;
            }
            $words[] = substr($word, 0, $apostrophe + 1);
            $words[] = substr($word, $apostrophe + 1);
        }

        return $words;
    }

    /**
     * Folds the spellings one language writes several ways into one.
     *
     * Composed form, lower case, one apostrophe, the cedilla forms of `ș` and `ț` that
     * Romanian rips use, and the Arabic letter variants and vowel marks subtitles use loosely.
     */
    private function normalize(string $text): string
    {
        if (preg_match('/[^\x00-\x7F]/', $text) !== 1) {
            return strtolower($text);
        }
        $text = \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
        $text = mb_strtolower($text);
        $text = strtr($text, [
            '’' => "'", 'ʼ' => "'", 'ʻ' => "'", '‘' => "'", 'ș' => 'ş', 'ț' => 'ţ', "i\u{0307}" => 'i',
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ی' => 'ي', 'ة' => 'ه', 'ک' => 'ك', 'ۀ' => 'ه',
        ]);

        return preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text) ?? $text;
    }
}
