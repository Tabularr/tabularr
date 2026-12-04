<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A confirmation's detail line adds to its message and never repeats it.
 *
 * `app/htmx-confirm` shows `hx-confirm` as the dialog's message and `data-confirm-detail`
 * as a muted line under it. A detail that restates the message makes the dialog say the
 * consequence twice, which CODING_STANDARDS "Prose — text the user reads" rules out.
 * Two texts repeat each other when they share a run of four words, case aside.
 *
 * The walk is textual. A `<?php ?>` span contributes its string literals, so both branches
 * of a ternary are read, and an echoed variable contributes nothing.
 */
final class ConfirmDetailAddsToTheMessageTest extends TestCase
{
    private const string VIEWS_DIR = __DIR__ . '/../../../../src/Web/Views';
    private const int SHARED_RUN = 4;
    private const int MIN_PAIRS = 5;

    public function testNoConfirmDetailRepeatsItsMessage(): void
    {
        $repeats = [];
        foreach ($this->viewSources() as $file => $source) {
            foreach ($this->pairs($source) as [$message, $detail]) {
                $shared = $this->sharedRun($message, $detail);
                if ($shared !== null) {
                    $repeats[] = $file . ': "' . $shared . '"';
                }
            }
        }

        self::assertSame([], $repeats, 'A data-confirm-detail repeats its hx-confirm.');
    }

    /** Every detail is paired with the message before it, so none is skipped unread. */
    public function testEveryConfirmDetailFollowsItsMessage(): void
    {
        $details = 0;
        $pairs = 0;
        foreach ($this->viewSources() as $source) {
            $details += preg_match_all('/\\bdata-confirm-detail\\s*=/', $source);
            $pairs += count($this->pairs($source));
        }

        self::assertGreaterThanOrEqual(self::MIN_PAIRS, $pairs, 'The walk lost the confirm pairs.');
        self::assertSame($details, $pairs, 'A data-confirm-detail sits before its hx-confirm, or on an element without one.');
    }

    public function testTheWalkCatchesARepeatedConsequence(): void
    {
        $source = '<button hx-confirm="This replaces the active database with the backup <?= $esc($name) ?>."'
            . ' data-confirm-ok="Restore"'
            . ' data-confirm-detail="This replaces the active database with this backup.">Restore</button>'
            . '<button hx-confirm="<?= $a ? \'The app stops.\' : \'It copies the whole database.\' ?>"'
            . ' data-confirm-detail="It copies the whole database here.">Go</button>'
            . '<button hx-confirm="Delete this schedule." data-confirm-detail="Its runs stay in the history.">Delete</button>';

        $shared = [];
        foreach ($this->pairs($source) as [$message, $detail]) {
            $shared[] = $this->sharedRun($message, $detail);
        }

        self::assertSame(['this replaces the active', 'it copies the whole', null], $shared);
    }

    /**
     * Each `data-confirm-detail` with the `hx-confirm` that opens the same element.
     *
     * @return list<array{string, string}>
     */
    private function pairs(string $source): array
    {
        $attribute = '/\\b(hx-confirm|data-confirm-detail)\\s*=\\s*"([^"]*)"|<\\/?[a-z][a-z0-9-]*\\b/i';
        if (preg_match_all($attribute, $source, $matches, PREG_SET_ORDER) === 0) {
            return [];
        }

        $pairs = [];
        $message = null;
        foreach ($matches as $match) {
            $name = strtolower($match[1] ?? '');
            $value = $match[2] ?? '';
            if ($name === '') {
                // A tag opens or closes, so the message no longer belongs to what follows.
                $message = null;
            } elseif ($name === 'hx-confirm') {
                $message = $value;
            } elseif ($message !== null) {
                $pairs[] = [$message, $value];
                $message = null;
            }
        }

        return $pairs;
    }

    /** The first run of words the two texts share, lowercased, or null when they share none. */
    private function sharedRun(string $message, string $detail): ?string
    {
        $messageRuns = $this->runs($this->readable($message));
        foreach (array_keys($this->runs($this->readable($detail))) as $run) {
            if (isset($messageRuns[$run])) {
                return $run;
            }
        }

        return null;
    }

    /** @return array<string, true> */
    private function runs(string $text): array
    {
        $words = preg_split('/[^\\p{L}\\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false) {
            return [];
        }

        $runs = [];
        for ($i = 0; $i + self::SHARED_RUN <= count($words); $i++) {
            $runs[implode(' ', array_slice($words, $i, self::SHARED_RUN))] = true;
        }

        return $runs;
    }

    /** The prose of an attribute value, with each PHP span replaced by its string literals. */
    private function readable(string $raw): string
    {
        return preg_replace_callback('/<\\?(?:php|=)?(.*?)(?:\\?>|$)/s', static function (array $span): string {
            $literals = "/'((?:\\\\.|[^'])*)'|\"((?:\\\\.|[^\"])*)\"/s";
            if (preg_match_all($literals, $span[1], $matches, PREG_SET_ORDER) === 0) {
                return ' ';
            }
            $parts = [];
            foreach ($matches as $match) {
                $parts[] = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
            }

            return ' ' . implode(' ', $parts) . ' ';
        }, $raw) ?? $raw;
    }

    /** @return array<string, string> relative path => source */
    private function viewSources(): array
    {
        $out = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::VIEWS_DIR));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            $out[substr($path, (int) strpos($path, 'src/Web/Views/'))] = (string) file_get_contents($path);
        }
        ksort($out);

        return $out;
    }
}
