<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskRunSummary;
use PHPUnit\Framework\Assert;

/**
 * Whether a system task's line under its name repeats what its results bar says.
 *
 * The bar shows the run's {@see SystemTaskCount}, as "1 of 12 titles changed", so the line keeps
 * only what is not a count. A line repeats the bar when it holds a word of the bar's line, as
 * "posters" or "saved" in "2 of 6 posters saved", apart from the few words that say nothing on
 * their own, such as "of" and "no", and the words of "No changes needed", which every run that
 * changed nothing shows, or when it holds one of the bar's numbers counting a word of the bar, as
 * "12 checked" beside "1 of 12 files checked". A number that counts another thing, as "1 file was
 * purged" beside "1 row saved", is no repeat, and neither is a task's own name, as "Optimize
 * Databases" beside "2 databases compacted", because the line names the task rather than the count.
 */
final class SystemTaskLines
{
    /** A first word that points back at something said before, which a line read alone has not said. */
    /** @var list<string>|null The task labels {@see taskLabels()} read, longest first. */
    private static ?array $taskLabels = null;

    private const string OPENS_ON_A_POINTER = '/^\\s*(?:They|Them|Their|It|Its|These|Those|This|That)\\b/u';

    /**
     * Sentences a line keeps although they share a word with the bar, each with the reason.
     */
    private const array KEPT = [
        // The Episode Matching card shows the same sentence, and its words follow that card's law.
        '/is still applying the new order, so Tabularr reads the series again/' => 'Set Episode Order',
        // The bar counts only the videos read, so the line counts those it could not read, by reason.
        '/Tabularr could not read the audio of [\\d,]+ videos?/' => 'Read Audio for Subtitle Checks',
        // A library scan's line counts the files it could not index or read, which no word but
        // "files" names where the line comes before the count, as on the Events page.
        '/[\\d,]+ (?:indexed )?files? (?:was|were|has|have)\\b|where the files are|(?:the|their) files? (?:was|were)\\b/' => 'Library Scan',
    ];

    /** The words of a bar line that say nothing on their own, which a line may use freely. */
    private const array FREE_WORDS = ['no', 'of', 'a', 'the', 'and', 'with', 'in', 'on', 'to', 'for', 'from', 'by', 'at', 'as', 'again', 'would'];

    /**
     * What the line of `$outcome` repeats of its bar, as ["32", "posters", "saved"], or [] when it
     * repeats nothing or counts nothing.
     *
     * @return list<string>
     */
    public static function repeated(SystemTaskOutcome $outcome): array
    {
        return $outcome->count === null ? [] : self::repeatedIn($outcome->message, $outcome->count);
    }

    /**
     * What `$line` repeats of the bar line of `$count`.
     *
     * @return list<string>
     */
    public static function repeatedIn(string $line, SystemTaskCount $count): array
    {
        $clauses = SystemTaskCount::clauses($count->part, $count->storedWhole(), $count->failed, $count->wording(), $count->added);
        $bar = implode(' ', $clauses);
        // "No changes needed" is how every run that changed nothing reads, so a line may still name
        // a thing such as the recent changes of a connection.
        $counted = array_diff($clauses, [SystemTaskCount::NO_CHANGES]);
        // "failed" says only that something did not work, which a line about a connection may say too.
        $counted = array_map(static fn(string $clause): string => (string) preg_replace('/\bfailed\b/u', '', $clause), $counted);
        $words = array_values(array_diff(array_unique(self::words(implode(' ', $counted))), self::FREE_WORDS));
        $line = self::withoutNames((string) preg_replace(array_keys(self::KEPT), ' ', str_ireplace(self::taskLabels(), ' ', $line)));
        $lineWords = self::words($line);
        $repeated = array_values(array_intersect($words, $lineWords));
        $barNumbers = self::numbers($bar);
        // A number counts the bar's thing when its word is a word of the bar, or what the bar's
        // whole was, as "checked", or the bar's noun in either number.
        $countWords = [...$words, ...self::words($count->checked . ' ' . $count->noun . ' ' . $count->nouns)];
        foreach (self::countedNumbers($line) as [$number, $counts]) {
            if (in_array($number, $barNumbers, true) && array_intersect(self::words($counts), $countWords) !== []) {
                $repeated[] = $number;
            }
        }

        return array_values(array_unique($repeated));
    }

    /**
     * The numbers of `$line` beside the words they count, as ["12", "checked"] in "12 checked" and
     * ["32", "posters"] in "32 of 32 posters", which skips the "of" and the whole.
     *
     * @return list<array{string, string}>
     */
    private static function countedNumbers(string $line): array
    {
        $number = '(?<![\d.:\-‑\/])\d{1,3}(?:,\d{3})*(?![\d.:\-‑\/]\d)(?!\d)';
        preg_match_all('/(' . $number . ')(?:\s+of\s+\d[\d,]*)?\s+(\p{L}[\p{L}\']*(?:\s+\p{L}[\p{L}\']*)?)/u', $line, $matches, PREG_SET_ORDER);

        return array_map(static fn(array $match): array => [$match[1], mb_strtolower($match[2])], $matches);
    }

    /**
     * `$line` without the names of buttons, choices, and pages it tells a person to use, as "Read
     * Again from Plex" or "Record in Trash", which are names of several words in title case after
     * a sentence's first word, because a name says where to look and counts nothing.
     */
    private static function withoutNames(string $line): string
    {
        $connector = '(?:in|of|from|to|on|as|and|the|a|for|with|by|at)';
        $word = '\p{Lu}[\p{L}\']*';

        // A name the line marks is a name whatever its words, so it goes first.
        $line = (string) preg_replace('/' . NameMark::OPEN . '[^' . NameMark::CLOSE . ']*' . NameMark::CLOSE . '/u', ' ', $line);

        return (string) preg_replace('/(?<=[\p{Ll},;:]\s)' . $word . '(?:\s+(?:' . $connector . '\s+)*' . $word . ')+/u', ' ', $line);
    }

    /**
     * The labels of every system task, longest first, which a line may name without repeating its
     * bar.
     *
     * @return list<string>
     */
    private static function taskLabels(): array
    {
        if (self::$taskLabels === null) {
            // The registry names each system task right after its class.
            $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Tasks/Execution/TaskRegistry.php');
            preg_match_all('/\\\\App\\\\Tasks\\\\System\\\\\\w+::class,\\s*\'([^\']+)\'/', $source, $matches);
            $labels = array_values(array_unique($matches[1]));
            usort($labels, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
            self::$taskLabels = $labels;
        }

        return self::$taskLabels;
    }

    /**
     * Fails when the line of `$outcome` repeats what its results bar says. Every system task's own
     * tests call it on the outcomes they build, which is what
     * {@see \Tests\Unit\Tasks\System\SystemTaskCountsUnderTheBarTest} asks of them.
     *
     * It takes the run's outcome, a {@see TaskRunSummary} that carries a system task's words, as a
     * library scan's, or the `Result` a task's `execute()` returned, whose value it checks when the
     * run succeeded. A failed run and a run without a count have no bar line to repeat.
     *
     * @param SystemTaskOutcome|TaskRunSummary|Result<mixed>|null $outcome
     */
    /**
     * @param TaskOutcome|Result<mixed>|null $outcome
     */
    public static function assertLeavesTheCountToTheBar(TaskOutcome|Result|null $outcome): void
    {
        if ($outcome instanceof Result) {
            $value = $outcome->isSuccess() ? $outcome->getValue() : null;
            $outcome = $value instanceof TaskOutcome ? $value : null;
        }
        if ($outcome instanceof TaskRunSummary) {
            $outcome = self::outcomeOfSummary($outcome);
        }
        if (!$outcome instanceof SystemTaskOutcome) {
            // Nothing a system task counts, so there is no bar for the line to repeat.
            Assert::assertThat($outcome, Assert::logicalNot(Assert::isInstanceOf(SystemTaskOutcome::class)));

            return;
        }
        $repeated = self::repeated($outcome);
        Assert::assertSame([], $repeated, sprintf(
            'The line "%s" repeats %s of its results bar, "%s".',
            $outcome->message,
            implode(', ', $repeated),
            $outcome->count?->sentence() ?? '',
        ));
        // The Events page and a notification read the line first, with nothing before it, so it
        // never opens on a word that points back at something, as "They took 2 GB" did.
        Assert::assertDoesNotMatchRegularExpression(self::OPENS_ON_A_POINTER, $outcome->message, sprintf(
            'The line "%s" opens on a word that points back at something, which the Events page and a notification do not show.',
            $outcome->message,
        ));
    }

    /**
     * The line and the count of a summary that carries a system task's words, as the Task
     * Dashboard splits them, or null for a summary that counts in no system words.
     */
    private static function outcomeOfSummary(TaskRunSummary $summary): ?SystemTaskOutcome
    {
        $words = $summary->words;
        if ($words->profile !== TaskResultProfile::System || $words->row === '') {
            return null;
        }
        $count = new SystemTaskCount($summary->changed, $summary->total, $words->row, $words->rows, $words->changed, $summary->failed, $words->processed, $summary->matched);
        $closing = trim($summary->closingSentence ?? '');
        $sentence = $count->sentence();
        $line = str_ends_with($closing, $sentence) ? trim(substr($closing, 0, -strlen($sentence))) : $closing;

        return new SystemTaskOutcome($line, count: $count);
    }

    /** @return list<string> the lowercase words of `$text` */
    private static function words(string $text): array
    {
        preg_match_all('/\p{L}[\p{L}\']*/u', mb_strtolower($text), $matches);

        return $matches[0];
    }

    /**
     * The numbers of `$text` that stand on their own, as "1,250" in "1,250 posters", and not the
     * parts of a time, an address, a date, or a version.
     *
     * @return list<string>
     */
    private static function numbers(string $text): array
    {
        preg_match_all('/(?<![\d.:\-‑\/])\d{1,3}(?:,\d{3})*(?![\d.:\-‑\/]\d)(?!\d)/u', $text, $matches);

        return $matches[0];
    }
}
