<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;

/**
 * The line a failed system task shows in the task monitor says in Tabularr's words what failed,
 * through `FailedRunLine::of()`, and the system's own message stays in the run's error, which Run
 * Info shows. A failed line that writes a Result's message or an exception's message, or a line
 * of the task's own in place of `FailedRunLine`, is a finding. A task whose failure message is
 * already a sentence for a reader is allowed by an entry of {@see self::EXCEPTIONS}, which says why.
 */
#[ReadsFolders('src/Tasks/System')]
final class FailedSystemRunLinesTest extends TestCase
{
    private const string SOURCE = __DIR__ . '/../../../../src/Tasks/System';

    /** What a failed line may not write outside `FailedRunLine::of()`. */
    private const string SYSTEM_MESSAGE = '/getMessage\(|ReaderMessage::of\(|failedLine\(|exit code/';

    /**
     * A failed line that writes a message, keyed by its file and line number's text.
     *
     * @var array<string, string>
     */
    private const array EXCEPTIONS = [
        'LibraryListExportSystemTask.php ReaderMessage::of($request)' => 'The sentence that says which option of the run to correct.',
        'DatabaseOptimizeSystemTask.php ReaderMessage::of($damage)' => 'The sentence for a damaged database, which says what to do.',
        'InstallUpdateSystemTask.php ReaderMessage::of($found)' => 'The update check\'s sentence for a reader.',
        'InstallUpdateSystemTask.php ReaderMessage::of($busy)' => 'The sentence that names the task the update waits for.',
        'InstallUpdateSystemTask.php ReaderMessage::of($downloaded)' => 'The download\'s sentence for a reader.',
        'InstallUpdateSystemTask.php ReaderMessage::of($launch)' => 'The installer\'s sentence for a reader.',
        'InstallUpdateSystemTask.php ReaderMessage::of($checked)' => 'The update check\'s sentence for a reader.',
        'MatcherCalibrationSystemTask.php ReaderMessage::of($run)' => 'A development tool\'s line, which a developer reads.',
        'UpdateCheckSystemTask.php ReaderMessage::of($result)' => 'The update check\'s sentence for a reader.',
        'UpdateLibraryStatisticsSystemTask.php \'Library statistics computation failed: \' . $e->getMessage()' => 'Not part of the pass that moved the library tasks, and listed in the private plans for the next one.',
    ];

    public function testEveryFailedSystemRunLineSaysWhatFailedInTabularrsWords(): void
    {
        $findings = [];
        $used = [];
        foreach (glob(self::SOURCE . '/*.php') ?: [] as $file) {
            foreach (self::failedLines((string) file_get_contents($file)) as $message) {
                if (preg_match(self::SYSTEM_MESSAGE, self::withoutFailedRunLine($message)) !== 1) {
                    continue;
                }
                $key = basename($file) . ' ' . $message;
                if (isset(self::EXCEPTIONS[$key])) {
                    $used[$key] = true;
                    continue;
                }
                $findings[] = $key;
            }
        }

        self::assertSame([], $findings, 'A failed system run says what failed with FailedRunLine::of(), and returns the system\'s message as the run\'s error, which Run Info shows.');
        self::assertSame([], array_keys(array_diff_key(self::EXCEPTIONS, $used)), 'These exceptions allow a line no task writes any more, so remove them.');
    }

    public function testTheGuardFindsASystemMessageAndPassesFailedRunLine(): void
    {
        $source = "<?php\n"
            . "\$reporter->emit('failed', 0, 'Library scan failed: ' . \$e->getMessage(), null, 'error');\n"
            . "\$reporter->emit('failed', 100, self::failedLine(\$result), null, 'error');\n"
            . "\$reporter->emit('failed', 100, FailedRunLine::of('The backup', 'no backup file was kept', 'Back Up Database', \$result), null, 'error');\n"
            . "\$reporter->emit('failed', 0, 'MediaInfo sync stopped at the run time limit.', \$file, 'error');\n"
            . "\$reporter->emit('running', 10, ReaderMessage::of(\$step), null, 'info');\n";

        $flagged = array_values(array_filter(
            self::failedLines($source),
            static fn(string $message): bool => preg_match(self::SYSTEM_MESSAGE, self::withoutFailedRunLine($message)) === 1,
        ));

        self::assertSame(["'Library scan failed: ' . \$e->getMessage()", 'self::failedLine($result)'], $flagged);
    }

    /**
     * The message of each `emit('failed', ...)` call, as its source text with whitespace joined.
     *
     * @return list<string>
     */
    private static function failedLines(string $source): array
    {
        $tokens = token_get_all($source);
        $count = count($tokens);
        $lines = [];
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_OBJECT_OPERATOR || !is_array($tokens[$i + 1] ?? null) || $tokens[$i + 1][1] !== 'emit' || ($tokens[$i + 2] ?? null) !== '(') {
                continue;
            }
            $first = $tokens[$i + 3] ?? null;
            if (!is_array($first) || $first[1] !== "'failed'") {
                continue;
            }
            $depth = 0;
            $argument = 0;
            $message = '';
            for ($j = $i + 2; $j < $count; $j++) {
                $text = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
                if ($text === '(' || $text === '[') {
                    $depth++;
                    if ($depth === 1) {
                        continue;
                    }
                } elseif ($text === ')' || $text === ']') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                } elseif ($text === ',' && $depth === 1) {
                    $argument++;
                    continue;
                }
                if ($argument === 2) {
                    $message .= is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE ? ' ' : $text;
                }
            }
            $lines[] = trim((string) preg_replace('/\s+/', ' ', $message));
        }

        return $lines;
    }

    /** The message with each `FailedRunLine::of(...)` call left out. */
    private static function withoutFailedRunLine(string $message): string
    {
        return (string) preg_replace('/FailedRunLine::of\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)/', '', $message);
    }
}
