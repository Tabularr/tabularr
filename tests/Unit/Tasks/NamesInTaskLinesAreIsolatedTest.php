<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\ReadsFolders;

/**
 * A task's line, the message an `emit()` call writes, is what a task card shows as its Log line
 * and what Run Info shows once the run ends, so a name or a path that the message joins goes
 * through `LogText::name()` or `LogText::path()`. A right-to-left name followed by a number, such
 * as the library "סדרות 4K", then reads as it is written and not "4 סדרותK".
 *
 * A name is an expression whose last word is name, title, folder, file, filename, library, label,
 * path, or dir, which the message joins with words. An expression that only looks like one, such
 * as a count of files, is allowed by an entry of {@see self::EXCEPTIONS}, which says why.
 */
#[ReadsFolders('src')]
final class NamesInTaskLinesAreIsolatedTest extends TestCase
{
    private const string SOURCE = __DIR__ . '/../../../src';

    /** A name-like expression that is not an app constant. */
    private const string NAME = '/(?<![A-Z_]::)(?:\$|->|\[\')\w*?(?:name|title|folder|file|filename|library|label|path|dir)s?(?:\'\])?(?:\(\))?$/i';

    /**
     * An expression a message joins that is not a name a person gave, keyed by its file under src
     * and the expression.
     *
     * @var array<string, string>
     */
    private const array EXCEPTIONS = [
        'Tasks/System/ConnectionDataClearSystemTask.php $titles' => 'A count of titles.',
        'Tasks/System/RebuildMusicCreditsSystemTask.php $titles' => 'A count of titles.',
        'Tasks/System/RebuildTitleMetadataSystemTask.php $titles' => 'A count of titles.',
        'Tasks/System/DatabaseOptimizeSystemTask.php $cache[\'label\']' => 'The name Tabularr gives a cache it optimizes.',
        'Tasks/System/DatabaseOptimizeSystemTask.php $vacuum[\'label\']' => 'The name Tabularr gives a database it vacuums.',
        'Tasks/System/FileCleanupSystemTask.php $step[\'label\']' => 'The name Tabularr gives a cleanup step.',
        'Tasks/System/PruneHistoryAndLogsSystemTask.php $step[\'label\']' => 'The name Tabularr gives a pruning step.',
        'Tasks/System/InstallExternalToolsSystemTask.php $package->label()' => 'The name of a tool Tabularr installs.',
        'Tasks/System/MediaServerSyncSystemTask.php $label' => 'The name of a kind of media server, such as Plex.',
        'Tasks/System/UpdateLibraryStatisticsSystemTask.php $label' => 'Words that already hold the library\'s name through LogText::name().',
    ];

    public function testEveryNameATaskLineJoinsIsIsolated(): void
    {
        $findings = [];
        $used = [];
        foreach (self::sources() as $relative => $source) {
            foreach (self::namesIn($source) as [$line, $expression]) {
                $key = $relative . ' ' . $expression;
                if (isset(self::EXCEPTIONS[$key])) {
                    $used[$key] = true;
                    continue;
                }
                $findings[] = $relative . ':' . $line . ' ' . $expression;
            }
        }

        self::assertSame([], $findings, 'Write a name a task line joins with LogText::name() and a path with LogText::path(). An expression that is neither goes into EXCEPTIONS with why.');
        self::assertSame([], array_keys(array_diff_key(self::EXCEPTIONS, $used)), 'These exceptions allow an expression no task line joins any more, so remove them.');
    }

    public function testTheGuardFindsANameALineJoinsAndPassesAnIsolatedOne(): void
    {
        $source = "<?php\n"
            . "\$reporter->emit('running', 5, 'Reading ' . \$library->name . ' now.');\n"
            . "\$reporter->emit('running', 5, sprintf('Deleting the details %s kept.', \$connection->name), \$path);\n"
            . "\$reporter->emit('running', 5, 'Checking ' . basename(\$path) . '…', \$currentFile);\n"
            . "\$reporter->emit('running', 5, 'Checking ' . LogText::path(\$path) . ' in ' . LogText::name(\$folderName) . '.');\n"
            . "\$reporter->emit('running', 5, \$this->lastProgressLine, \$filePath);\n";

        self::assertSame(
            [[2, '$library->name'], [3, '$connection->name'], [4, '$path']],
            self::namesIn($source),
        );
    }

    /**
     * The name-like expressions the message of each `emit()` call joins, outside `LogText::name()`
     * and `LogText::path()`. The message is the call's third argument, and the arguments after it
     * are data, such as the file a run is on.
     *
     * @return list<array{int, string}>
     */
    private static function namesIn(string $source): array
    {
        $tokens = token_get_all($source);
        $count = count($tokens);
        $found = [];
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_OBJECT_OPERATOR) {
                continue;
            }
            $method = $tokens[$i + 1] ?? null;
            if (!is_array($method) || $method[1] !== 'emit' || ($tokens[$i + 2] ?? null) !== '(') {
                continue;
            }
            $argument = 0;
            $depth = 0;
            // Whether each open call of the message is LogText::name() or LogText::path(), or inside one.
            $isolated = [false];
            $expression = '';
            $line = $method[2];
            for ($j = $i + 2; $j < $count; $j++) {
                $part = $tokens[$j];
                $text = is_array($part) ? $part[1] : $part;
                $kind = is_array($part) ? $part[0] : null;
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
                if ($argument !== 2) {
                    continue;
                }
                if ($kind === T_WHITESPACE) {
                    continue;
                }
                if (in_array($kind, [T_VARIABLE, T_STRING, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    if ($expression === '') {
                        $line = $part[2];
                    }
                    $expression .= $text;
                    continue;
                }
                if ($text === '[' && $expression !== '') {
                    // An array key is part of the expression, as in $row['name'].
                    $key = '[';
                    $j++;
                    while ($j < $count && (is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j]) !== ']') {
                        $key .= is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
                        $j++;
                    }
                    $depth--;
                    $expression .= $key . ']';
                    continue;
                }
                if ($text === '(') {
                    if ((is_array($tokens[$j + 1] ?? null) ? null : $tokens[$j + 1] ?? null) === ')') {
                        // A call with no arguments, such as ->getLabel(), ends the expression it names.
                        $expression .= '()';
                        $depth--;
                        $j++;
                        continue;
                    }
                    $isolated[] = preg_match('/LogText::(?:name|path)$/', $expression) === 1 || $isolated[count($isolated) - 1];
                    $expression = '';
                    continue;
                }
                self::record($found, $expression, $line, $isolated[count($isolated) - 1]);
                $expression = '';
                if ($text === ')' && count($isolated) > 1) {
                    array_pop($isolated);
                }
            }
        }

        return $found;
    }

    /** @param list<array{int, string}> $found */
    private static function record(array &$found, string $expression, int $line, bool $isolated): void
    {
        if (!$isolated && preg_match(self::NAME, $expression) === 1) {
            $found[] = [$line, $expression];
        }
    }

    /** @return array<string, string> Each PHP file's source, keyed by its path under src. */
    private static function sources(): array
    {
        $sources = [];
        $root = str_replace('\\', '/', (string) realpath(self::SOURCE));
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            if (str_ends_with($path, '.php')) {
                $source = (string) file_get_contents($path);
                if (str_contains($source, '->emit(')) {
                    $sources[substr($path, strlen($root) + 1)] = $source;
                }
            }
        }
        ksort($sources);

        return $sources;
    }
}
