<?php

declare(strict_types=1);

/**
 * Renumbers the schema steps a branch adds when its trunk already holds their numbers.
 *
 * Two branches written at the same time each take the next number of `SchemaMigrator` (V) or of
 * `RuntimeSchemaMigrator` (R), and the chain of steps allows no gap and no number twice, so the one
 * that lands second must move its steps to the numbers after the trunk's. This class does that
 * without a working tree, for a landing on its turn and for `php tools/gate.php renumber`.
 *
 * It writes a commit on the branch's tip that renumbers the branch's new steps, in their order, to
 * the next free numbers, and it builds the tree of that commit merged with the trunk, where it
 * writes each migrator's list of steps and `SCHEMA_VERSION` itself. It rewrites a number only in
 * the lines the branch added, and only in the places it knows, which the "Renumbering a schema
 * step" section of docs/MERGE_GATES.md lists. A number the branch wrote in a place it does not
 * know refuses the renumbering, with the file and line, so nothing it is unsure of lands.
 */
final class GateRenumber
{
    /**
     * Each kind of step: where its migrator and its step files are, and the folder that starts the
     * names of its released steps in `tools/released-schemas.json`.
     */
    public const array KINDS = [
        'V' => ['migrator' => 'src/Core/Database/Migration/SchemaMigrator.php', 'steps' => 'src/Core/Database/Migration/Steps/', 'released' => 'Steps/'],
        'R' => ['migrator' => 'src/Core/Database/Migration/RuntimeSchemaMigrator.php', 'steps' => 'src/Core/Database/Migration/RuntimeSteps/', 'released' => 'RuntimeSteps/'],
    ];

    private const string RELEASED = 'tools/released-schemas.json';

    /** Files whose text is no prose or code a step number is written in, such as drawings and lock files. */
    private const string NOT_TEXT = '#(\.svg|\.lock|package-lock\.json|\.png|\.ico|\.jpg|\.webp|\.woff2?)$|^brand/#';

    /**
     * Where a bare number is likely to be a step's, so an unknown one there refuses the renumbering.
     */
    public const string SCHEMA_PLACES = '#^(src/Core/Database/|tests/[^/]+/Core/Database/)#';

    /**
     * The versions of both kinds where the trunk already holds a number the branch's steps take.
     *
     * @return array<string, array{base: int, trunk: int, tip: int}> by kind, empty when nothing clashes
     */
    public static function clashes(string $repository, string $head, string $tip): array
    {
        $base = GateGit::run($repository, ['merge-base', $head, $tip]);
        if ($base['exit'] !== 0) {
            return [];
        }
        $base = trim($base['out']);
        $clashes = [];
        foreach (array_keys(self::KINDS) as $kind) {
            $at = [self::version($repository, $base, $kind), self::version($repository, $head, $kind), self::version($repository, $tip, $kind)];
            if ($at[0] !== null && $at[1] !== null && $at[2] !== null && $at[2] > $at[0] && $at[1] > $at[0]) {
                $clashes[$kind] = ['base' => $at[0], 'trunk' => $at[1], 'tip' => $at[2]];
            }
        }

        return $clashes;
    }

    /**
     * What a check says when the trunk already holds a number the branch's steps take.
     *
     * @return list<string>
     */
    public static function warnings(string $repository, string $target, string $head, string $tip): array
    {
        $lines = [];
        foreach (self::clashes($repository, $head, $tip) as $kind => $versions) {
            $lines[] = 'gate: ' . $target . ' already holds ' . $kind . ($versions['base'] + 1) . ', which the branch takes too. Its landing renumbers the branch\'s '
                . $kind . ' steps to ' . $kind . ($versions['trunk'] + 1) . ' and on at its turn, and `php tools/gate.php renumber` merges ' . $target . ' and gives the branch those numbers now.';
        }

        return $lines;
    }

    /**
     * Renumbers the branch's steps and merges them with the trunk, or answers null when the trunk
     * holds none of their numbers.
     *
     * Where both sides add lines at the same place of a file {@see GateSchemaJoin::FILES} names,
     * the merge holds the trunk's lines and then the branch's, and `joined` names each such file.
     * A merge that conflicts in any other way is refused, unless `$leavesConflicts` asks for the
     * conflicts, as `php tools/gate.php renumber` does: `tree` is then null, `conflicts` names each
     * file left with why, and `written` holds the text of each file the gate wrote for the merge.
     *
     * @return array{commit: string, tree: string|null, renamed: array<string,string>, joined: list<string>, conflicts: array<string,string>, written: array<string,string>}|null
     *         `commit` is the renumbering on the tip, `tree` that commit merged with the head, and
     *         `renamed` each step's old class name with its new one
     * @throws GateRefusal when the branch cannot be renumbered safely, with the reason
     */
    public static function merge(string $repository, string $head, string $tip, string $branch, string $target, bool $leavesConflicts = false): ?array
    {
        $clashes = self::clashes($repository, $head, $tip);
        if ($clashes === []) {
            return null;
        }
        $base = GateGit::out($repository, ['merge-base', $head, $tip]);
        $renamed = [];
        $shifts = [];
        foreach ($clashes as $kind => $versions) {
            $steps = self::newSteps($repository, $base, $tip, $kind, $versions);
            $shift = $versions['trunk'] - $versions['base'];
            foreach ($steps as $number => $class) {
                $renamed[$class] = $kind . ($number + $shift) . substr($class, strlen($kind . $number));
            }
            $shifts[$kind] = $versions + ['shift' => $shift, 'classes' => array_values($steps)];
        }
        self::refuseReleased($repository, $head, $renamed);
        $commit = self::renumbered($repository, $base, $head, $tip, $branch, $target, $renamed, $shifts);
        $merged = self::mergedTree($repository, $base, $head, $commit, $renamed, $shifts);
        if ($merged['conflicts'] !== [] && !$leavesConflicts) {
            $files = [];
            foreach ($merged['conflicts'] as $path => $why) {
                $files[] = $path . ($why === '' ? '' : ', because ' . $why);
            }
            throw self::refusal(
                'it conflicts with ' . $target . ' ' . substr($head, 0, 9) . " in\n  " . implode("\n  ", $files)
                . "\nwhich renumbering its steps does not settle. `php tools/gate.php renumber` in the branch's worktree renumbers the steps, merges "
                . $target . ', and leaves only these files to settle. Then submit the branch again.',
            );
        }

        return [
            'commit' => $commit,
            'tree' => $merged['conflicts'] === [] ? $merged['tree'] : null,
            'renamed' => $renamed,
            'joined' => $merged['joined'],
            'conflicts' => $merged['conflicts'],
            'written' => $merged['written'],
        ];
    }

    /**
     * One line for each renumbered step and each joined file, as a merge message's trailer and a
     * summary name them.
     *
     * @param array<string,string> $renamed
     * @param list<string> $joined
     * @return list<string>
     */
    public static function lines(array $renamed, array $joined = []): array
    {
        $lines = [];
        foreach ($renamed as $old => $new) {
            $lines[] = 'Renumbered: ' . $old . ' to ' . $new;
        }
        foreach ($joined as $path) {
            $lines[] = 'Joined: ' . $path;
        }

        return $lines;
    }

    /** The `SCHEMA_VERSION` of a kind's migrator in a commit, or null when the commit has none. */
    private static function version(string $repository, string $commit, string $kind): ?int
    {
        $shown = GateGit::run($repository, ['show', $commit . ':' . self::KINDS[$kind]['migrator']]);

        return $shown['exit'] === 0 && preg_match('/\bSCHEMA_VERSION\s*=\s*(\d+)\s*;/', $shown['out'], $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * The class of each step file the branch adds, by its number, which must be one for each number
     * from the merge base's version up to the tip's.
     *
     * @param array{base: int, trunk: int, tip: int} $versions
     * @return array<int,string>
     */
    private static function newSteps(string $repository, string $base, string $tip, string $kind, array $versions): array
    {
        $folder = self::KINDS[$kind]['steps'];
        $steps = [];
        foreach (GateGit::changes($repository, $base, $tip) as $path => $status) {
            if ($status !== 'A' || !str_starts_with($path, $folder) || preg_match('/^(' . $kind . '(\d+)[A-Z]\w*)\.php$/', substr($path, strlen($folder)), $match) !== 1) {
                continue;
            }
            $number = (int) $match[2];
            if (isset($steps[$number])) {
                throw self::refusal('the branch adds two ' . $kind . ' steps numbered ' . $number . ', ' . $steps[$number] . ' and ' . $match[1] . '.');
            }
            $steps[$number] = $match[1];
        }
        ksort($steps);
        $wanted = range($versions['base'] + 1, $versions['tip']);
        if (array_keys($steps) !== $wanted) {
            throw self::refusal(
                'the branch raises ' . $kind . ' from ' . $versions['base'] . ' to ' . $versions['tip'] . ', but the step files it adds in ' . $folder
                . ' are numbered ' . ($steps === [] ? 'none' : implode(', ', array_keys($steps))) . ', and not one for each of ' . implode(', ', $wanted) . '.',
            );
        }

        return $steps;
    }

    /**
     * Refuses a step whose name a release holds, because a released step keeps its number.
     *
     * @param array<string,string> $renamed
     */
    private static function refuseReleased(string $repository, string $head, array $renamed): void
    {
        $shown = GateGit::run($repository, ['show', $head . ':' . self::RELEASED]);
        if ($shown['exit'] !== 0) {
            return;
        }
        foreach ($renamed as $old => $_) {
            $kind = $old[0];
            if (str_contains($shown['out'], '"' . self::KINDS[$kind]['released'] . $old . '"')) {
                throw self::refusal($old . ' is in ' . self::RELEASED . ', and a released step keeps its number.');
            }
        }
    }

    /**
     * Writes the commit on the tip that gives the branch's steps their new numbers.
     *
     * @param array<string,string> $renamed
     * @param array<string, array{base: int, trunk: int, tip: int, shift: int, classes: list<string>}> $shifts
     */
    private static function renumbered(string $repository, string $base, string $head, string $tip, string $branch, string $target, array $renamed, array $shifts): string
    {
        $binary = [];
        foreach (explode("\0", GateGit::out($repository, ['diff', '--numstat', '--no-renames', '-z', $base, $tip])) as $entry) {
            if (str_starts_with($entry, "-\t-\t")) {
                $binary[substr($entry, 4)] = true;
            }
        }
        $modes = [];
        foreach (explode("\0", GateGit::run($repository, ['ls-tree', '-r', '-z', $tip])['out']) as $line) {
            $tab = strpos($line, "\t");
            if ($tab !== false) {
                $modes[substr($line, $tab + 1)] = substr($line, 0, 6);
            }
        }
        $existing = self::existingSteps($repository, [$base, $head]);
        $entries = [];
        $unknown = [];
        foreach (GateGit::changes($repository, $base, $tip) as $path => $status) {
            if ($status === 'D' || isset($binary[$path]) || preg_match(self::NOT_TEXT, $path) === 1) {
                continue;
            }
            $text = self::blob($repository, $tip . ':' . $path);
            $added = $status === 'A' ? null : self::addedLines($repository, $base, $tip, $path);
            $file = new GateRenumberedFile($path, $renamed, $shifts, $existing);
            $rewritten = $file->rewrite($text, $added);
            foreach ($file->unknown as $place) {
                $unknown[] = $place;
            }
            $newPath = strtr($path, $renamed);
            if ($rewritten === $text && $newPath === $path) {
                continue;
            }
            $blob = GateGit::out($repository, ['hash-object', '-w', '--stdin'], [], $rewritten);
            if ($newPath !== $path) {
                $entries[] = "0 0000000000000000000000000000000000000000\t" . $path;
            }
            $entries[] = ($modes[$path] ?? '100644') . ' ' . $blob . "\t" . $newPath;
        }
        if ($unknown !== []) {
            throw self::refusal(
                "the branch writes a number of its steps in a place the gate does not know how to renumber:\n  " . implode("\n  ", array_slice($unknown, 0, 20))
                . "\nWrite the number in a place docs/MERGE_GATES.md \"Renumbering a schema step\" lists, or merge " . $target . ' and renumber the steps by hand.',
            );
        }
        $tree = self::treeWith($repository, $tip, $entries);
        $body = [];
        foreach ($renamed as $old => $new) {
            $body[] = $old . ' is now ' . $new . '.';
        }
        $message = 'Internal: Renumber the schema steps of ' . $branch . ' that ' . $target . " already holds\n\n"
            . $target . ' took ' . implode(' and ', array_map(static fn(string $kind, array $at): string => $kind . ($at['base'] + 1) . ($at['trunk'] > $at['base'] + 1 ? ' to ' . $kind . $at['trunk'] : ''), array_keys($shifts), $shifts))
            . " while the branch waited, so the gate gave its steps the next free numbers.\n\n" . implode("\n", $body) . "\n";

        return GateGit::out($repository, ['commit-tree', $tree, '-p', $tip, '-F', '-'], [], $message);
    }

    /**
     * The class names of the steps some commits hold.
     *
     * @param list<string> $commits
     * @return array<string,true>
     */
    private static function existingSteps(string $repository, array $commits): array
    {
        $names = [];
        foreach ($commits as $commit) {
            foreach (self::KINDS as $kind) {
                foreach (explode("
", GateGit::run($repository, ['ls-tree', '--name-only', $commit, $kind['steps']])['out']) as $path) {
                    if (preg_match('/^([VR]\d+[A-Z]\w*)\.php$/', basename(trim($path)), $match) === 1) {
                        $names[$match[1]] = true;
                    }
                }
            }
        }

        return $names;
    }

    /**
     * The numbers of the lines a modified file gained between two commits.
     *
     * @return array<int,true>
     */
    private static function addedLines(string $repository, string $base, string $tip, string $path): array
    {
        $diff = GateGit::out($repository, ['diff', '-U0', '--no-renames', '--no-color', '--no-ext-diff', $base, $tip, '--', $path]);
        $added = [];
        preg_match_all('/^@@ -\d+(?:,\d+)? \+(\d+)(?:,(\d+))? @@/m', $diff, $hunks, PREG_SET_ORDER);
        foreach ($hunks as $hunk) {
            $count = isset($hunk[2]) && $hunk[2] !== '' ? (int) $hunk[2] : 1;
            for ($line = (int) $hunk[1]; $line < (int) $hunk[1] + $count; $line++) {
                $added[$line] = true;
            }
        }

        return $added;
    }

    /**
     * The tree of the renumbered commit merged with the head. The migrators are written here rather
     * than merged, because the trunk's steps and the branch's end the same list, and a schema file
     * that conflicts is joined where both sides only add lines at the same place.
     *
     * @param array<string,string> $renamed
     * @param array<string, array{base: int, trunk: int, tip: int, shift: int, classes: list<string>}> $shifts
     * @return array{tree: string, joined: list<string>, conflicts: array<string,string>, written: array<string,string>}
     *         `conflicts` names each file that still conflicts with why, and the tree then holds its
     *         conflict markers; `written` holds the text of each file the gate wrote
     */
    private static function mergedTree(string $repository, string $base, string $head, string $commit, array $renamed, array $shifts): array
    {
        $merged = GateGit::run($repository, ['--attr-source=' . $head, 'merge-tree', '--write-tree', '--name-only', '--no-messages', $head, $commit]);
        $lines = preg_split('/\R/', trim($merged['out'])) ?: [];
        if (($merged['exit'] !== 0 && $merged['exit'] !== 1) || preg_match('/^[0-9a-f]{40,64}$/', $lines[0] ?? '') !== 1) {
            throw new GateRefusal('git merge-tree failed: ' . trim($merged['err'] . ' ' . $merged['out']));
        }
        $migrators = array_map(static fn(string $kind): string => self::KINDS[$kind]['migrator'], array_keys($shifts));
        $entries = [];
        $texts = [];
        foreach ($shifts as $kind => $at) {
            $path = self::KINDS[$kind]['migrator'];
            $texts[$path] = self::migrator($repository, $base, $head, $commit, $path, array_map(static fn(string $class): string => $renamed[$class], $at['classes']), $at['trunk'] + count($at['classes']));
        }
        $conflicts = [];
        $joined = [];
        foreach ($merged['exit'] === 1 ? array_values(array_diff(array_unique(array_filter(array_slice($lines, 1))), $migrators)) : [] as $path) {
            if (!in_array($path, GateSchemaJoin::FILES, true)) {
                $names = array_map(static fn(string $file): string => str_ends_with($file, '.php') ? basename($file, '.php') : $file, GateSchemaJoin::FILES);
                $conflicts[$path] = 'the gate joins additions only in ' . implode(', ', array_slice($names, 0, -1)) . ', and ' . end($names);
                continue;
            }
            try {
                $texts[$path] = GateSchemaJoin::join($repository, $base, $head, $commit, $path);
                $joined[] = $path;
            } catch (GateRefusal $refusal) {
                $conflicts[$path] = $refusal->getMessage();
            }
        }
        foreach ($texts as $path => $text) {
            $entries[] = '100644 ' . GateGit::out($repository, ['hash-object', '-w', '--stdin'], [], $text) . "\t" . $path;
        }

        return ['tree' => self::treeWith($repository, $lines[0], $entries), 'joined' => $joined, 'conflicts' => $conflicts, 'written' => $texts];
    }

    /**
     * A migrator as the merge holds it: the trunk's, with every other edit of the branch merged in,
     * the branch's lines that name its steps after the trunk's last such line, and the version of
     * its last step.
     *
     * @param list<string> $classes the branch's steps by their new names, in order
     */
    private static function migrator(string $repository, string $base, string $head, string $commit, string $path, array $classes, int $version): string
    {
        $names = '/(?<![A-Za-z0-9_])(' . implode('|', array_map(static fn(string $class): string => preg_quote($class, '/'), $classes)) . ')(?![A-Za-z0-9_])/';
        $theirs = self::blob($repository, $commit . ':' . $path);
        $baseText = self::blob($repository, $base . ':' . $path);
        $own = [];
        $rest = [];
        foreach (preg_split('/(?<=\n)/', $theirs) ?: [] as $line) {
            if (preg_match($names, $line) === 1) {
                $own[] = $line;
            } else {
                $rest[] = $line;
            }
        }
        preg_match('/\bSCHEMA_VERSION\s*=\s*(\d+)\s*;/', $baseText, $was);
        $rest = (string) preg_replace('/\bSCHEMA_VERSION(\s*=\s*)\d+(\s*;)/', 'SCHEMA_VERSION${1}' . ($was[1] ?? '0') . '${2}', implode('', $rest), 1);
        $blob = GateGit::out($repository, ['hash-object', '-w', '--stdin'], [], $rest);
        $merged = GateGit::run($repository, ['merge-file', '-p', '--object-id', $head . ':' . $path, $base . ':' . $path, $blob]);
        if ($merged['exit'] !== 0) {
            throw self::refusal('its other edits of ' . $path . ' conflict with ' . substr($head, 0, 9) . "'s, so the gate cannot write the list of steps.");
        }
        $result = preg_split('/(?<=\n)/', $merged['out']) ?: [];
        foreach ($own as $line) {
            $shape = (string) preg_replace_callback($names, static fn(): string => '@STEP@', preg_quote(rtrim($line, "\r\n"), '/'));
            $shape = '/^' . str_replace('@STEP@', '[VR]\d+[A-Z]\w*', $shape) . '$/';
            $anchor = null;
            foreach ($result as $index => $candidate) {
                if (preg_match($shape, rtrim($candidate, "\r\n")) === 1) {
                    $anchor = $index;
                }
            }
            if ($anchor === null) {
                throw self::refusal('the gate found no line like ' . trim($line) . ' in ' . $path . ' to put it after.');
            }
            array_splice($result, $anchor + 1, 0, [$line]);
        }
        $text = implode('', $result);
        $count = 0;
        $text = (string) preg_replace('/\bSCHEMA_VERSION(\s*=\s*)\d+(\s*;)/', 'SCHEMA_VERSION${1}' . $version . '${2}', $text, 1, $count);
        if ($count !== 1) {
            throw self::refusal($path . ' holds no SCHEMA_VERSION the gate can set.');
        }

        return $text;
    }

    /**
     * A tree that is another with some entries replaced, added, or removed, built in an index of its
     * own so no checkout takes part.
     *
     * @param list<string> $entries lines for `git update-index --index-info`
     */
    private static function treeWith(string $repository, string $tree, array $entries): string
    {
        if ($entries === []) {
            return GateGit::out($repository, ['rev-parse', $tree . '^{tree}']);
        }
        $index = tempnam(sys_get_temp_dir(), 'gate-index-');
        if ($index === false) {
            throw new GateRefusal('could not create a temporary file.');
        }
        @unlink($index);
        try {
            $environment = ['GIT_INDEX_FILE' => $index];
            GateGit::out($repository, ['read-tree', $tree], $environment);
            GateGit::out($repository, ['update-index', '--index-info'], $environment, implode("\n", $entries) . "\n");

            return GateGit::out($repository, ['write-tree'], $environment);
        } finally {
            @unlink($index);
        }
    }

    /** A file of a commit as it is, without the trimming {@see GateGit::out()} does. */
    private static function blob(string $repository, string $spec): string
    {
        $shown = GateGit::run($repository, ['cat-file', 'blob', $spec]);
        if ($shown['exit'] !== 0) {
            throw new GateRefusal('git could not read ' . $spec . ': ' . trim($shown['err']));
        }

        return $shown['out'];
    }

    private static function refusal(string $reason): GateRefusal
    {
        return new GateRefusal('its schema steps cannot be renumbered: ' . $reason, GateRefusal::REJECTED);
    }
}

/**
 * One file of the branch, with the numbers of its new steps rewritten in the lines the branch added.
 *
 * The places it knows are the step's class name, which also names its file and its test; a version
 * written with its letter, such as `V292` or `v291 to v292`; a version after the word version, such
 * as `version 94` or `asOfVersion288`; and a bare number on a line that names `targetVersion()`,
 * `SCHEMA_VERSION`, or `user_version`, or that returns it from the step itself. The number before a
 * branch's first step is rewritten too where it means the version the step starts from: in the
 * step's own file and its test, and where a test sets `user_version`. Any other bare number of a new
 * step in a schema file, or on a line about a version or a schema, is a place it does not know.
 */
final class GateRenumberedFile
{
    /** @var list<string> each place it did not rewrite, as `path:line: text` */
    public array $unknown = [];

    /** The kind of step whose class names this file, or null. */
    private readonly ?string $stepKind;

    /**
     * @param array<string,string> $renamed
     * @param array<string, array{base: int, trunk: int, tip: int, shift: int, classes: list<string>}> $shifts
     * @param array<string,true> $existing the class names of the steps the merge base and the trunk hold
     */
    public function __construct(private readonly string $path, private readonly array $renamed, private readonly array $shifts, private readonly array $existing)
    {
        $kind = null;
        foreach (array_keys($renamed) as $old) {
            if (str_contains(basename($path), $old)) {
                $kind = $old[0];
            }
        }
        $this->stepKind = $kind;
    }

    /**
     * @param array<int,true>|null $added the numbers of the lines the branch added, or null for all of them
     */
    public function rewrite(string $text, ?array $added): string
    {
        $lines = preg_split('/(?<=\n)/', $text) ?: [];
        $pattern = '/(?<class>(?<![A-Za-z0-9_])(?:' . implode('|', array_map(static fn(string $old): string => preg_quote($old, '/'), array_keys($this->renamed))) . '))'
            . '|(?<token>(?:(?<![A-Za-z0-9_])[vr]|(?<![A-Z0-9_])[VR])(?<tokenNumber>\d+)(?![0-9]))(?<tail>\w*)'
            . '|(?<word>[Vv]ersion\s*)(?<wordNumber>\d+)(?![0-9])'
            . '|(?<bare>(?<![\w.])\d+(?![\w.]))/';
        foreach ($lines as $index => $line) {
            if ($added !== null && !isset($added[$index + 1])) {
                continue;
            }
            $lines[$index] = (string) preg_replace_callback($pattern, fn(array $match): string => $this->replace($match, $line, $index + 1), $line);
        }

        return implode('', $lines);
    }

    /** @param array<array-key,string> $match */
    private function replace(array $match, string $line, int $number): string
    {
        if (($match['class'] ?? '') !== '') {
            return $this->renamed[$match['class']];
        }
        if (($match['token'] ?? '') !== '') {
            $letter = $match['token'][0];
            $kind = strtoupper($letter);
            // A step that is there already, such as V291MatchesCountIndexes in the test of V292, keeps its name.
            $shifted = isset($this->existing[$match['token'] . $match['tail']]) ? null : $this->shifted($kind, (int) $match['tokenNumber'], $this->stepKind === $kind);

            return ($shifted === null ? $match['token'] : $letter . $shifted) . $match['tail'];
        }
        if (($match['word'] ?? '') !== '') {
            $value = (int) $match['wordNumber'];
            $kind = $this->stepKind ?? $this->kindOf($value);
            $shifted = $kind === null ? null : $this->shifted($kind, $value, $this->stepKind === $kind);

            return $match['word'] . ($shifted ?? $match['wordNumber']);
        }
        $value = (int) $match['bare'];
        $known = preg_match('/targetVersion\(|SCHEMA_VERSION|user_version/', $line) === 1
            || ($this->stepKind !== null && str_starts_with($this->path, GateRenumber::KINDS[$this->stepKind]['steps']) && preg_match('/^\s*return\s+\d+\s*;/', $line) === 1);
        $kind = $this->kindOf($value);
        if ($kind !== null) {
            if ($known) {
                return (string) $this->shifted($kind, $value, false);
            }
            if ($this->isSchemaPlace() || preg_match('/version|schema/i', $line) === 1) {
                $this->unknown[] = $this->path . ':' . $number . ': ' . trim($line);
            }

            return $match['bare'];
        }
        // The version before the first step, where the line says that it is one.
        $before = str_contains($line, 'runtime.user_version') || str_contains($line, 'RuntimeSchemaMigrator') ? 'R' : ($this->stepKind ?? 'V');
        if (isset($this->shifts[$before]) && $value === $this->shifts[$before]['base'] && $known && ($this->stepKind === $before || str_contains($line, 'user_version'))) {
            return (string) ($value + $this->shifts[$before]['shift']);
        }

        return $match['bare'];
    }

    /** The kind whose new steps hold the number, or null. */
    private function kindOf(int $value): ?string
    {
        foreach ($this->shifts as $kind => $at) {
            if ($value > $at['base'] && $value <= $at['tip']) {
                return $kind;
            }
        }

        return null;
    }

    /** The number a version of a kind becomes, or null when it is no new step's and not the one before. */
    private function shifted(string $kind, int $value, bool $before): ?int
    {
        $at = $this->shifts[$kind] ?? null;
        if ($at === null || $value < $at['base'] || $value > $at['tip'] || ($value === $at['base'] && !$before)) {
            return null;
        }

        return $value + $at['shift'];
    }

    private function isSchemaPlace(): bool
    {
        return $this->stepKind !== null || preg_match(GateRenumber::SCHEMA_PLACES, $this->path) === 1;
    }
}

/**
 * Joins what the trunk and a branch both add at the same place of a schema file.
 *
 * Two branches that each add a table usually add its statements, its id floor, and its paragraph
 * right after the newest one, so their merge conflicts in the files {@see self::FILES} names, though
 * neither changed a line the other wrote. The join puts the trunk's whole addition first and then the
 * branch's, each as its own diff against the merge base gives it, rather than as git's conflict cuts
 * them, because git shares the lines both additions start or end with, such as a closing `}` or the
 * `/**` of a docblock, and joining its two halves would lose one of them. Every other edit of either
 * side is merged as git merges it. A join refuses a place where either side changes or deletes a
 * line of the merge base, and a place where both add the same lines, and a joined PHP file must pass
 * `php -l` before the merge is tested.
 */
final class GateSchemaJoin
{
    /** The files whose additions at one place a landing joins. Any other file that conflicts is refused. */
    public const array FILES = [
        'src/Core/Database/Schema/CurrentSchema.php',
        'src/Core/Database/Schema/RuntimeSchema.php',
        'src/Core/Database/IdSequenceFloor.php',
        'docs/DATABASE.md',
    ];

    /**
     * The file with the edits of both sides, the trunk's additions first where both add at one place.
     *
     * @throws GateRefusal with the reason when the file cannot be joined
     */
    public static function join(string $repository, string $base, string $head, string $commit, string $path): string
    {
        $from = self::blob($repository, $base, $path);
        $ours = self::edits($repository, $from, self::blob($repository, $head, $path));
        $theirs = self::edits($repository, $from, self::blob($repository, $commit, $path));
        $edits = [];
        $taken = [];
        foreach ($ours as $edit) {
            foreach ($theirs as $index => $other) {
                if (!self::meet($edit, $other)) {
                    continue;
                }
                if ($edit['count'] !== 0 || $other['count'] !== 0) {
                    throw new GateRefusal('at line ' . max(1, min($edit['start'], $other['start'])) . ' of the merge base one side changes or deletes a line the other adds beside');
                }
                if ($edit['lines'] === $other['lines']) {
                    throw new GateRefusal('both sides add the same lines after line ' . $edit['start'] . ' of the merge base');
                }
                $edit['lines'] = [...$edit['lines'], ...$other['lines']];
                $taken[$index] = true;
            }
            $edits[] = $edit;
        }
        foreach ($theirs as $index => $other) {
            if (!isset($taken[$index])) {
                $edits[] = $other;
            }
        }
        // From the end, so an edit leaves the lines of every edit before it where they were.
        usort($edits, static fn(array $one, array $two): int => ($two['start'] + ($two['count'] === 0 ? 0.5 : 0)) <=> ($one['start'] + ($one['count'] === 0 ? 0.5 : 0)));
        $lines = preg_split('/(?<=\n)/', self::text($repository, $from), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($edits as $edit) {
            array_splice($lines, $edit['count'] === 0 ? $edit['start'] : $edit['start'] - 1, $edit['count'], $edit['lines']);
        }
        $text = implode('', $lines);
        if (str_ends_with($path, '.php')) {
            self::lint($path, $text);
        }

        return $text;
    }

    /**
     * Whether two edits of the merge base touch: two additions at one place, an addition beside or
     * inside a change, or two changes that overlap or follow each other.
     *
     * @param array{start: int, count: int, lines: list<string>} $one
     * @param array{start: int, count: int, lines: list<string>} $two
     */
    private static function meet(array $one, array $two): bool
    {
        if ($one['count'] === 0 && $two['count'] === 0) {
            return $one['start'] === $two['start'];
        }
        if ($one['count'] === 0 || $two['count'] === 0) {
            [$added, $changed] = $one['count'] === 0 ? [$one, $two] : [$two, $one];

            return $added['start'] >= $changed['start'] - 1 && $added['start'] <= $changed['start'] + $changed['count'] - 1;
        }

        return $two['start'] <= $one['start'] + $one['count'] && $one['start'] <= $two['start'] + $two['count'];
    }

    /**
     * The edits from one blob to another, as `git diff -U0` gives them: a change of `count` lines from
     * line `start` of the first, or with `count` 0 lines added after line `start`.
     *
     * @return list<array{start: int, count: int, lines: list<string>}>
     */
    private static function edits(string $repository, string $from, string $to): array
    {
        $diff = GateGit::run($repository, ['diff', '-U0', '--no-color', '--no-ext-diff', '--indent-heuristic', '--diff-algorithm=myers', $from, $to]);
        if ($diff['exit'] !== 0) {
            throw new GateRefusal('git could not compare ' . substr($from, 0, 9) . ' with ' . substr($to, 0, 9) . ': ' . trim($diff['err']));
        }
        $edits = [];
        $last = null;
        foreach (explode("\n", $diff['out']) as $line) {
            if (preg_match('/^@@ -(\d+)(?:,(\d+))? \+\d+(?:,\d+)? @@/', $line, $match) === 1) {
                $edits[] = ['start' => (int) $match[1], 'count' => isset($match[2]) && $match[2] !== '' ? (int) $match[2] : 1, 'lines' => []];
                $last = null;
            } elseif ($edits !== [] && str_starts_with($line, '+') && !str_starts_with($line, '+++ ')) {
                $edits[array_key_last($edits)]['lines'][] = substr($line, 1) . "\n";
                $last = '+';
            } elseif ($edits !== [] && str_starts_with($line, '-') && !str_starts_with($line, '--- ')) {
                $last = '-';
            } elseif ($last === '+' && str_starts_with($line, '\\')) {
                $index = array_key_last($edits);
                $lines = $edits[$index]['lines'];
                $lines[array_key_last($lines)] = rtrim((string) end($lines), "\n");
                $edits[$index]['lines'] = $lines;
            }
        }

        return $edits;
    }

    private static function blob(string $repository, string $commit, string $path): string
    {
        $found = GateGit::run($repository, ['rev-parse', '--verify', '-q', $commit . ':' . $path]);
        if ($found['exit'] !== 0) {
            throw new GateRefusal(substr($commit, 0, 9) . ' has no ' . $path . ' to join');
        }

        return trim($found['out']);
    }

    private static function text(string $repository, string $blob): string
    {
        $shown = GateGit::run($repository, ['cat-file', 'blob', $blob]);
        if ($shown['exit'] !== 0) {
            throw new GateRefusal('git could not read ' . $blob . ': ' . trim($shown['err']));
        }

        return $shown['out'];
    }

    /** Refuses a joined PHP file that PHP cannot parse, before a test runs on it. */
    private static function lint(string $path, string $text): void
    {
        $file = tempnam(sys_get_temp_dir(), 'gate-join-');
        if ($file === false) {
            throw new GateRefusal('could not create a temporary file.');
        }
        try {
            file_put_contents($file, $text);
            $out = tmpfile();
            if ($out === false) {
                throw new GateRefusal('could not create a temporary file.');
            }
            $process = proc_open([PHP_BINARY, '-n', '-l', $file], [['pipe', 'r'], $out, $out], $pipes);
            if (is_resource($process)) {
                fclose($pipes[0]);
            }
            $exit = is_resource($process) ? proc_close($process) : -1;
            rewind($out);
            $said = trim(str_replace($file, $path, (string) stream_get_contents($out)));
            fclose($out);
        } finally {
            @unlink($file);
        }
        if ($exit !== 0) {
            throw new GateRefusal('the joined file is not valid PHP: ' . $said);
        }
    }
}
