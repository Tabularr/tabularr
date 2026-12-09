<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A callout in the Set Episode Order dialog and on the Episode Matching pages holds one fact, and
 * at most a short instruction after it, as CODING_STANDARDS "Prose — text the user reads" says, so
 * a callout of more than two sentences fails here.
 *
 * The test reads each partial's tokens. It counts the sentences of the literal text a callout
 * shows: the strings of the first argument of `Callout::html()`, and the HTML a view writes between
 * `Callout::open()` and `Callout::close()`. A value the view prints, such as a server's name, holds
 * no sentence end of its own, so leaving it out of the count keeps the count true. A sentence ends
 * at a period, a question mark, or an exclamation mark followed by a space, a tag, or the end, so
 * the dot of `.plexmatch` and of a version number ends none.
 */
final class EpisodeOrderCalloutsHoldOneFactTest extends TestCase
{
    /** The most sentences a callout holds: its fact and one short instruction. */
    private const int MOST_SENTENCES = 2;

    /** @return iterable<string, array{string}> */
    public static function partials(): iterable
    {
        $views = dirname(__DIR__, 4) . '/src/Web/Views/partials';
        $files = [...glob($views . '/set-episode-order/*.php') ?: [], ...glob($views . '/review-matches-*.php') ?: []];
        sort($files);
        foreach ($files as $file) {
            yield substr($file, strlen($views) + 1) => [$file];
        }
    }

    #[DataProvider('partials')]
    public function testEveryCalloutHoldsAtMostTwoSentences(string $file): void
    {
        $long = [];
        foreach (self::callouts((string) file_get_contents($file)) as [$line, $text]) {
            $count = preg_match_all('/[.?!](?=\s|<|$)/u', $text);
            if ($count > self::MOST_SENTENCES) {
                $long[] = 'line ' . $line . ', ' . $count . ' sentences: ' . trim($text);
            }
        }

        self::assertSame([], $long, 'A callout holds one fact, and what to do or why goes to a button, a tooltip, or a help topic.');
    }

    public function testTheCountCatchesACalloutOfThreeSentences(): void
    {
        $source = "<?= Callout::html('Plex shows these files wrong. Set another order. It moves the marks.', CalloutTone::Warning) ?>\n"
            . "<?= Callout::open(CalloutTone::Info) ?>Plex lists no order. <?= \$name ?> reads none. Fetch them.<?= Callout::close() ?>\n"
            . "<?= Callout::html('A .plexmatch file holds hints v1.2 for ' . \$name . '.', CalloutTone::Info) ?>";

        $counts = array_map(static fn(array $callout): int => (int) preg_match_all('/[.?!](?=\s|<|$)/u', $callout[1]), self::callouts($source));

        self::assertSame([3, 3, 1], $counts);
    }

    /**
     * The literal text of each callout in `$source`, with the line it starts on.
     *
     * @return list<array{int, string}>
     */
    private static function callouts(string $source): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($source), static fn(\PhpToken $token): bool => !$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])));
        $callouts = [];
        $count = count($tokens);
        for ($i = 0; $i < $count - 3; $i++) {
            if (!$tokens[$i]->is(T_STRING) || $tokens[$i]->text !== 'Callout' || !$tokens[$i + 1]->is(T_DOUBLE_COLON)) {
                continue;
            }
            $method = $tokens[$i + 2]->text;
            if ($method === 'html' && $tokens[$i + 3]->text === '(') {
                $callouts[] = [$tokens[$i]->line, self::firstArgument($tokens, $i + 4)];
            } elseif ($method === 'open') {
                $callouts[] = [$tokens[$i]->line, self::body($tokens, $i + 3)];
            }
        }

        return $callouts;
    }

    /**
     * The literal strings of the argument that starts at `$start`, up to its comma or the closing
     * parenthesis at the same depth.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function firstArgument(array $tokens, int $start): string
    {
        $depth = 0;
        $text = '';
        for ($j = $start, $count = count($tokens); $j < $count; $j++) {
            $token = $tokens[$j];
            if (in_array($token->text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($token->text, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($token->text === ',' && $depth === 0) {
                break;
            } elseif ($token->is(T_CONSTANT_ENCAPSED_STRING) && $depth === 0) {
                $text .= stripcslashes(substr($token->text, 1, -1));
            }
        }

        return strip_tags($text);
    }

    /**
     * The HTML a view writes between the `Callout::open()` whose arguments start at `$start` and
     * the `Callout::close()` after it.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function body(array $tokens, int $start): string
    {
        $text = '';
        for ($j = $start, $count = count($tokens); $j < $count - 2; $j++) {
            if ($tokens[$j]->text === 'Callout' && $tokens[$j + 2]->text === 'close') {
                break;
            }
            if ($tokens[$j]->is(T_INLINE_HTML)) {
                $text .= $tokens[$j]->text;
            }
        }

        return strip_tags($text);
    }
}
