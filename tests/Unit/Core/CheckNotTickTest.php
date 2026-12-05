<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;

/**
 * A checkbox is checked, unchecked, or cleared, never ticked, in the text a person reads and in the
 * code and comments alike, because most of Tabularr's users are American and say check.
 *
 * A clock's or a loop's tick stays a tick, so the bare noun is allowed. The test refuses the words
 * that a checkbox uses far more than a clock does, such as ticked, unticked, and untick, whole or as
 * a piece of a name, and the verb in the four shapes a clock never takes: tick with a thing after
 * it, such as "tick the box", tick with a name after it, such as `Tick "Keep" first`, tick after a
 * person, such as "the folders you tick", and Tick opening a sentence. The words "each tick the
 * runner" and "the next tick" pass, because a determiner before the word makes it the clock's noun,
 * and the clock ticks that still read like a checkbox's, such as "every duty is ticked once per
 * pass", are listed by file in CLOCK_TICKS.
 *
 * CHANGELOG.md is left out, as AmericanSpellingTest leaves it out, so an entry can name the word it
 * replaced.
 */
#[ReadsFolders('site/content', 'site/templates', 'site/src', 'site/data', 'desktop/src')]
final class CheckNotTickTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /**
     * The places the rule must find files in, with the least number of tracked text files each must
     * yield, so a moved folder or a failed listing cannot empty the scan. Every other tracked text file
     * is read as well.
     */
    private const array AREAS = [
        'src/' => 500,
        'bin/' => 5,
        'web/' => 100,
        'docs/' => 60,
        'tests/' => 500,
        'tools/' => 3,
        'deploy/' => 10,
        'site/content/' => 5,
        'site/templates/' => 3,
        'site/src/' => 20,
        'site/data/' => 1,
        'presets/' => 50,
        'feedback/' => 10,
        'desktop/src/' => 10,
        'api/' => 1,
        '.github/' => 3,
        'README.md' => 1,
    ];

    /**
     * Vendored files carried byte for byte, license texts that are not ours to word, the common
     * password list, and this file, which spells the words out to refuse them.
     */
    private const array EXEMPT_FILES = [
        'LICENSE',
        'NOTICE',
        'THIRD-PARTY-NOTICES.txt',
        'src/Web/Security/CommonPasswords/Top304Thousand-probable-v2.txt',
        'tools/font-awesome-free-6.5.1-aliases.json',
        'web/assets/js/jassub.js',
        'web/assets/js/jassub-worker-bundle.js',
        'web/assets/js/jassub-worker.js',
        'web/assets/js/jassub-worker-modern.js',
        'web/assets/htmx/htmx.min.js',
        'tests/Unit/Core/CheckNotTickTest.php',
    ];

    /** Vendored player builds and font licenses, as AmericanSpellingTest leaves them out. */
    private const array EXEMPT_DIRS = [
        'brand/logo/fonts/',
        'web/assets/fontawesome/',
        'web/assets/shaka/',
        'web/assets/js/libbitsub/',
    ];

    /**
     * The pieces of a word or a name that a checkbox uses far more than a clock does, lowercased.
     *
     * @var list<string>
     */
    private const array CHECKBOX_PIECES = ['ticked', 'unticked', 'untick', 'unticks', 'unticking', 'tickable', 'tickbox', 'tickboxes', 'tickmark'];

    /** The verb tick with a thing after it, which only a checkbox takes. */
    private const string VERB = '/(?:(?<![A-Za-z-])(?<before>[A-Za-z-]+)(?<gap>\s+))?(?<![A-Za-z])(?<word>tick|ticks|ticking)\s+(?:the|a|an|it|its|each|every|one|all|both|them|this|that|these|those|any|your|their|off)(?![A-Za-z])/i';

    /** The verb tick with a name after it, such as `Tick "Remove from Sonarr" first` or "tick *Episodes*", which a clock never says. */
    private const string VERB_NAME = '/(?:(?<![A-Za-z-])(?<before>[A-Za-z-]+)(?<gap>\s+))?(?<![A-Za-z$_])(?<word>[Tt]ick|[Tt]icks|[Tt]icking)[ \t]+(?:"|\*|&quot;|(?=[A-Z][a-z]))/';

    /** The verb tick after a person who does it, such as "the folders you tick" or "the user ticks", which a clock never says. */
    private const string VERB_PERSON = '/(?<![A-Za-z])(?<word>(?:you|they|we|user|users|person|people|who)\s+(?:tick|ticks))(?![A-Za-z])/i';

    /**
     * The verb Tick opening a sentence or a quoted text, such as "Tick at least one library path." or
     * `'Tick to keep it'`, which a clock never says.
     */
    private const string VERB_OPENING = '/(?:^|[.!?:>"\'`(]\s*|\*\s+|\/\/\s*|#\s*)(?<word>Tick|Ticking)\s+(?=[a-z])/m';

    /** The checkbox's mark named as two words, such as "tick box", "tick-box", or "tick marks". */
    private const string COMPOUND = '/(?<![A-Za-z])(?<word>tick[- ](?:box|boxes|mark|marks))(?![A-Za-z])/i';

    /** The checkbox's mark named as a tick that something shows, such as "the circle fills with a tick". */
    private const string MARK = '/(?<![A-Za-z])(?<word>(?:fills?|filled|filling|marks?|marked|shows?|showed|shown|showing|draws?|drew|drawn|drawing|gets?|puts?|places?|placed)\s+(?:with\s+)?an?\s+tick)(?![A-Za-z-])/i';

    /** The words that make the next tick a noun, such as "each tick" or "the next tick". */
    private const array DETERMINERS = ['a', 'an', 'the', 'each', 'every', 'next', 'one', 'per', 'this', 'that', 'its', 'last', 'first', 'same', 'later', 'second', 'one-second'];

    /**
     * The ticks of a clock, a loop, or a progress count that read like a checkbox's to the rule,
     * by file, such as the background runner that ticks each duty, so they stay a tick. The Settings
     * search keywords keep "tick boxes" as well, because a search word is never shown and lets a
     * person who says tick find the checkbox setting.
     *
     * @var array<string, list<string>>
     */
    private const array CLOCK_TICKS = [
        'src/Web/Config/SettingsSearchKeywords.php' => ['tick boxes'],
        'src/Core/Background/BackgroundRunner.php' => ['Ticked', 'ticking the', 'Ticks one'],
        'src/Scheduling/ScheduleRepository.php' => ['tick that'],
        'src/Tasks/Batch/Contracts/BatchProgressListener.php' => ['tick it'],
        'src/Tasks/Execution/Models/SystemTaskOutcome.php' => ['tick that'],
        'src/Tasks/System/PruneHistoryAndLogsSystemTask.php' => ['tick that'],
        'docs/FILESYSTEM_WATCHING.md' => ['ticks every'],
        'docs/SCHEDULING.md' => ['ticks each'],
        'tests/Integration/Core/Http/HttpClientByteCapTest.php' => ['ticks the'],
        'tests/Unit/Core/Background/BackgroundRunnerServerTest.php' => ['ticked'],
        'tests/Unit/Core/Background/BackgroundRunnerTest.php' => ['testEveryDutyIsTickedOncePerPass (ticked)', 'ticked', 'ticking every'],
        'tests/Unit/Core/Utils/DateFormatterTest.php' => ['ticked'],
        'tests/Unit/Core/Diagnostics/WorkerActivityTest.php' => ['tick that'],
        'src/Core/Progress/WorkProgressListener.php' => ['ticked'],
        'src/Library/Scanner/FileSearch.php' => ['Ticking'],
        'src/Library/ValueObjects/ScanPlan.php' => ['ticked'],
        'tests/Unit/Library/Scanner/FileSearchScopeTest.php' => ['tick a'],
        'tests/Unit/Library/Scanner/ScanProgressReporterTest.php' => ['ticked'],
        'tests/Unit/Library/Watch/WatchDutyTest.php' => ['Ticking', 'ticked'],
        'tests/Unit/Scheduling/SchedulingDutyTest.php' => ['makeTickableRunner (tickable)', 'ticked'],
        'tests/Unit/Tasks/Execution/Models/TaskRunSummaryTest.php' => ['ticks a'],
        'tests/Unit/Tasks/System/PruneHistoryAndLogsSystemTaskTest.php' => ['tick that'],
    ];

    /** @var list<string>|null The tracked text files, listed once for the class. */
    private static ?array $trackedTextFiles = null;

    public function testACheckboxIsCheckedNeverTicked(): void
    {
        $offenders = [];
        $clockTicksSeen = [];

        $files = self::scannedFiles();
        foreach (self::AREAS as $area => $floor) {
            $found = count(array_filter($files, static fn(string $file): bool => $file === $area || str_starts_with($file, $area)));
            self::assertGreaterThanOrEqual($floor, $found, "Only {$found} files were found in {$area}, so the scan has collapsed.");
        }

        foreach ($files as $relative) {
            $source = file_get_contents(self::REPO_ROOT . '/' . $relative);
            if ($source === false || stripos($source, 'tick') === false) {
                continue;
            }
            foreach (self::hits($source) as $hit) {
                if (in_array($hit, self::CLOCK_TICKS[$relative] ?? [], true)) {
                    $clockTicksSeen[] = $relative . ': ' . $hit;
                    continue;
                }
                $offenders[] = $relative . ': ' . $hit;
            }
        }

        self::assertSame(
            [],
            $offenders,
            "Say check, checked, uncheck, unchecked, or clear for a checkbox, never tick. A clock's tick stays a tick.\n  "
            . implode("\n  ", array_slice($offenders, 0, 60)),
        );

        $listed = [];
        foreach (self::CLOCK_TICKS as $file => $phrases) {
            foreach ($phrases as $phrase) {
                $listed[] = $file . ': ' . $phrase;
            }
        }
        self::assertSame([], array_values(array_diff($listed, $clockTicksSeen)), 'A clock tick listed in CLOCK_TICKS is no longer in its file, so take it off the list.');
    }

    /** The words this test refuses are found in a name, in prose, and as a verb, and a clock's tick is not. */
    public function testTheRuleFindsACheckboxsTickAndLeavesAClocksTick(): void
    {
        self::assertSame(
            ['setTicked (ticked)', 'untick', 'tick the', 'Ticks its', 'Tick "', 'tick *', 'tick', 'you tick', 'Tick'],
            self::hits("\$this->setTicked(true); // untick it, then tick the box. Ticks its row. Tick \"Keep\" first, tick *Episodes*, or tick Allow.\n"
                . "The folders you tick show here. Tick at least one path.\n"),
        );
        self::assertSame(
            ['tick box', 'tick-box', 'tick marks', 'Tick-Mark', 'Tick', 'fills with a tick', 'shows a tick'],
            self::hits("A tick box, a tick-box, and tick marks. \$label = 'Tick-Mark';\n"
                . "\$hint = 'Tick to keep it'; The step's circle fills with a tick, and the row shows a tick.\n"),
        );
        self::assertSame(
            [],
            self::hits("Each tick the runner fires. On the next tick, it waits a tick. RunTimeTicks stay, and a sticky ticket too.\n"),
        );
    }

    /**
     * Every tracked file that holds text is read, so the website's code, the presets and feedback
     * sites, the desktop shell, and the repository's own READMEs are held to the rule as the app is.
     */
    public function testEveryTrackedTextFileIsRead(): void
    {
        $tracked = self::trackedTextFiles();
        self::assertGreaterThan(5000, count($tracked), 'git ls-files returned only ' . count($tracked) . ' text files.');
        $read = array_flip(self::scannedFiles());
        $missed = [];
        foreach ($tracked as $relative) {
            if (!isset($read[$relative]) && !in_array($relative, self::EXEMPT_FILES, true) && !self::inExemptDir($relative)) {
                $missed[] = $relative;
            }
        }

        self::assertSame([], array_slice($missed, 0, 40), count($missed) . ' tracked text files are not read by the rule.');
    }

    /** @return list<string> */
    private static function hits(string $source): array
    {
        $hits = [];
        if (preg_match_all('/[A-Za-z][A-Za-z0-9_]*/', $source, $names) !== false) {
            foreach ($names[0] as $name) {
                foreach (self::pieces($name) as $piece) {
                    if (in_array(strtolower($piece), self::CHECKBOX_PIECES, true)) {
                        $hits[] = $name === $piece ? $name : $name . ' (' . strtolower($piece) . ')';
                    }
                }
            }
        }
        foreach ([self::VERB, self::VERB_NAME] as $pattern) {
            if (preg_match_all($pattern, $source, $verbs, PREG_SET_ORDER) === false) {
                continue;
            }
            foreach ($verbs as $verb) {
                if (in_array(strtolower($verb['before']), self::DETERMINERS, true)) {
                    continue;
                }
                $hits[] = trim(substr($verb[0], strlen($verb['before']) + strlen($verb['gap'])));
            }
        }
        foreach ([self::COMPOUND, self::VERB_PERSON, self::VERB_OPENING, self::MARK] as $pattern) {
            if (preg_match_all($pattern, $source, $verbs) !== false) {
                foreach ($verbs['word'] as $word) {
                    $hits[] = preg_replace('/\s+/', ' ', $word) ?? $word;
                }
            }
        }

        return array_values(array_unique($hits));
    }

    /**
     * `setTicked` gives set and Ticked, and `TICKED_ROWS` gives TICKED and ROWS.
     *
     * @return list<string>
     */
    private static function pieces(string $name): array
    {
        return preg_match_all('/[A-Z]+(?![a-z])|[A-Z][a-z]+|[a-z]+/', $name, $m) === false ? [] : $m[0];
    }

    /**
     * Every tracked text file but the exempt ones.
     *
     * @return list<string>
     */
    private static function scannedFiles(): array
    {
        return array_values(array_filter(
            self::trackedTextFiles(),
            static fn(string $relative): bool => !in_array($relative, self::EXEMPT_FILES, true) && !self::inExemptDir($relative),
        ));
    }

    /**
     * Every file git tracks that holds text, read by its first 8,000 bytes, and CHANGELOG.md left out,
     * as AmericanSpellingTest leaves it out, so an entry can name the word it replaced.
     *
     * @return list<string>
     */
    private static function trackedTextFiles(): array
    {
        if (self::$trackedTextFiles !== null) {
            return self::$trackedTextFiles;
        }
        $output = [];
        $status = 0;
        exec('git -C ' . escapeshellarg((string) realpath(self::REPO_ROOT)) . ' ls-files 2>&1', $output, $status);
        if ($status !== 0 || $output === []) {
            self::markTestSkipped('git ls-files is not available here: ' . implode(' ', $output));
        }
        $text = [];
        foreach ($output as $relative) {
            $head = @file_get_contents(self::REPO_ROOT . '/' . $relative, false, null, 0, 8000);
            if ($head !== false && !str_contains($head, "\0") && $relative !== 'CHANGELOG.md') {
                $text[] = $relative;
            }
        }

        self::$trackedTextFiles = $text;

        return $text;
    }

    private static function inExemptDir(string $relative): bool
    {
        foreach (self::EXEMPT_DIRS as $prefix) {
            if (str_starts_with($relative, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
