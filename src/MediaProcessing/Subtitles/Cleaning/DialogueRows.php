<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

use App\MediaProcessing\Subtitles\SubtitleLine;

/**
 * Finds the rows of dialogue in a cue the ad patterns condemn, so the cleaner removes only the
 * cue's ad rows when a subber wrote a credit into a cue that already held a line of dialogue.
 *
 * A row stays only when no ad pattern matches it on its own, when it reads as a sentence, which
 * starts with a capital letter, ends with a mark that ends a sentence, and has at least three
 * words, most of them after the first written in lowercase, and when no other ad cue of the
 * file holds the same row. A subber's notice, such as a request not to sell the subtitle, is
 * written into many ad cues, and a name or a team is written in capitals, so neither stays. A
 * line of dialogue is said once and in sentence case. A request for a donation, such as "If you
 * enjoy it, consider supporting me on Ko-fi.", reads as a sentence but belongs to the subber, so it
 * goes with the ad line beside it. It is judged only in a cue an ad pattern condemned, so a line
 * of dialogue that names Ko-fi or PayPal in a cue of its own stays. A cue with markup is removed whole,
 * because a row kept from it could open a tag that the removed row closes, and a script without
 * capital letters never passes, so such a cue is removed whole as before.
 */
final class DialogueRows
{
    private const int MIN_WORDS = 3;

    /** A site that takes donations, which a subber names when asking for one. */
    private const string DONATION_SITE = '/\b(ko-?fi|patreon|paypal|buy\s?me\s?a\s?coffee)\b/iu';

    /** A word that asks for support, which a donation request holds beside the site. */
    private const string ASKS_FOR_SUPPORT = '/\b(support\w*|donat\w*|tips?|coffee)\b/iu';

    /**
     * Counts, for each row of the ad cues that no pattern matched, how many ad cues hold it.
     *
     * @param list<SubtitleLine> $adLines
     * @return array<string, int>
     */
    public static function repeats(array $adLines): array
    {
        $counts = [];
        foreach ($adLines as $line) {
            $seen = [];
            foreach (self::plainRows($line) as $row) {
                $seen[self::key($row)] = true;
            }
            foreach (array_keys($seen) as $key) {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * The rows of dialogue the ad cue keeps, joined as the cue's text, or null when it keeps
     * none and is removed whole.
     *
     * @param array<string, int> $repeats From {@see self::repeats()} over the file's ad cues.
     */
    public static function keptText(SubtitleLine $line, array $repeats): ?string
    {
        $matches = $line->getCleanerData()->getRowMatches();
        if (!in_array(true, $matches, true) || preg_match('/[<>{}]/', $line->getText()) === 1) {
            return null;
        }
        $kept = [];
        foreach (self::plainRows($line) as $row) {
            if (($repeats[self::key($row)] ?? 0) < 2 && self::readsAsDialogue($row) && !self::asksForDonation($row)) {
                $kept[] = $row;
            }
        }

        return $kept === [] ? null : implode("\n", $kept);
    }

    /**
     * The rows of a cue that no ad pattern matched on its own, or none for a cue whose rows were
     * not scored one by one.
     *
     * @return list<string>
     */
    private static function plainRows(SubtitleLine $line): array
    {
        $matches = $line->getCleanerData()->getRowMatches();
        if ($matches === []) {
            return [];
        }
        $rows = explode("\n", $line->getText());
        $plain = [];
        foreach ($rows as $index => $row) {
            if (($matches[$index] ?? true) === false && trim($row) !== '') {
                $plain[] = $row;
            }
        }

        return $plain;
    }

    private static function readsAsDialogue(string $row): bool
    {
        // A dash that names a speaker and the music notes around a song are not words.
        $body = trim((string) preg_replace('/^[\s\-♪♫#]+|[\s♪♫#]+$/u', '', $row));
        $endsASentence = preg_match('/[.?!…]["\'”’)]*$/u', $body) === 1 || str_ends_with(trim($row), '♪');
        if (preg_match('/^\p{Lu}/u', $body) !== 1 || !$endsASentence) {
            return false;
        }
        $words = array_values(array_filter(
            preg_split('/\s+/u', $body) ?: [],
            static fn(string $word): bool => preg_match('/^\P{L}*\p{L}/u', $word) === 1,
        ));
        if (count($words) < self::MIN_WORDS) {
            return false;
        }
        $lower = 0;
        foreach (array_slice($words, 1) as $word) {
            if (preg_match('/^\P{L}*\p{Ll}/u', $word) === 1) {
                $lower++;
            }
        }

        return $lower * 2 > count($words) - 1;
    }

    /** Whether the row asks for a donation on a site that takes them, as a subber's request does. */
    private static function asksForDonation(string $row): bool
    {
        return preg_match(self::DONATION_SITE, $row) === 1 && preg_match(self::ASKS_FOR_SUPPORT, $row) === 1;
    }

    /** The row as two cues would both hold it, whatever its case and spacing. */
    private static function key(string $row): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $row)));
    }
}
