<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Connections\Registry\ConnectionTypes;
use App\Core\Database\Migration\Steps\V254TaskCatalogNames;
use App\Core\Database\Migration\Steps\V271LockTaskNames;
use App\Core\Database\Migration\Steps\V302ShortenLongPaths;
use App\Core\Database\Migration\Steps\V310EpisodeOrderGroupRules;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Every task's name starts with a verb of the table in CODING_STANDARDS "Task names", where a
 * verb has one meaning. A new verb joins the table with its meaning, and a verb no task uses
 * leaves it.
 */
final class TaskNameVerbsTest extends TestCase
{
    private const string STANDARDS = __DIR__ . '/../../../../docs/CODING_STANDARDS.md';

    /** Names that are not verb phrases, each with the reason it stays one. */
    private const array NOT_VERB_PHRASES = [
        'Scan & Update'      => 'It names the scan family the app is built around, and keeps its name (2026-11-25).',
        'Deep Scan & Update' => 'The deeper twin of Scan & Update, named with it.',
        'Library Scan'       => 'The scan every other scan builds on, which the docs and the scan contract name.',
        'Matcher Calibration' => 'It runs from the developer page, and keeps its name (2026-11-25).',
    ];

    public static function setUpBeforeClass(): void
    {
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);
    }

    public function testEveryNameStartsWithAVerbOfTheTable(): void
    {
        $verbs = self::verbs();
        $offenders = [];
        foreach (self::labels() as $label) {
            if (isset(self::NOT_VERB_PHRASES[$label])) {
                continue;
            }
            if (self::verbOf($label, $verbs) === null) {
                $offenders[] = $label;
            }
        }

        self::assertSame([], $offenders, 'Start the name with a verb of CODING_STANDARDS "Task names", or add the verb with its one meaning.');
    }

    public function testEveryVerbOfTheTableNamesATask(): void
    {
        $verbs = self::verbs();
        $used = [];
        foreach (self::labels() as $label) {
            $verb = self::verbOf($label, $verbs);
            if ($verb !== null) {
                $used[$verb] = true;
            }
        }

        self::assertSame([], array_values(array_diff($verbs, array_keys($used))), 'Take the verb no task uses out of the table.');
    }

    public function testNoTwoNamesDifferOnlyInCaseOrSpacing(): void
    {
        $seen = [];
        foreach (self::labels() as $label) {
            $seen[TaskDefinition::handleOf($label)][] = $label;
        }

        self::assertSame([], array_values(array_filter($seen, static fn(array $labels): bool => count($labels) > 1)));
    }

    /** The allowances name tasks that exist, so one left after a rename fails here. */
    public function testEveryAllowanceNamesATask(): void
    {
        $labels = self::labels();

        self::assertSame([], array_values(array_diff(array_keys(self::NOT_VERB_PHRASES), $labels)));
    }

    /** The tasks of the schema step's table that were renamed again, by key, with their name now. */
    private const array RENAMED_AGAIN = [
        '09d9afa7' => 'Export Table View as CSV',
        '5ae46524' => 'Convert ASS Subtitles to SRT Tracks',
        '4f522198' => 'Convert VTT Subtitles to SRT Tracks',
    ];

    /**
     * The former names that name another task now, with that task's key. The schema steps read a
     * stored row by its task's key and never by a name alone, so a row of either task keeps its own.
     * Add Locking Tags adds the release profile too, which the task that had the name never did.
     */
    private const array NAMES_USED_AGAIN = ['Add Locking Tags' => '9c14f09e'];

    /**
     * Every rename of the catalog is in the schema step's table, which renames what the app
     * stored under the former name, so a former name names no task and a new name is the
     * task's label. Shorten Filenames became Shorten Long Filenames on its own branch and is
     * in the table too. The two lock tasks were renamed again by schema steps 271 and 310, Set Episode Order by step 310, and
     * Shorten Long Filenames became Shorten Long Paths for Windows in schema step 302, whose tables
     * hold their names now, and a task renamed again without a step, such as Export Table as CSV,
     * which became Export Table View as CSV, is in `RENAMED_AGAIN` with the name it has now.
     */
    public function testEveryRenameIsInTheTableOfRenames(): void
    {
        $registry = new TaskRegistry();
        $labels = self::labels();
        foreach ([...array_map(null, array_keys(V254TaskCatalogNames::LABELS), V254TaskCatalogNames::LABELS), ...array_map(null, array_keys(V271LockTaskNames::LABELS), V271LockTaskNames::LABELS), ...array_map(null, array_keys(V302ShortenLongPaths::LABELS), V302ShortenLongPaths::LABELS), ...array_map(null, array_keys(V310EpisodeOrderGroupRules::TASK_LABELS), V310EpisodeOrderGroupRules::TASK_LABELS)] as [$key, [$former, $name]]) {
            self::assertSame(self::RENAMED_AGAIN[$key] ?? V310EpisodeOrderGroupRules::TASK_LABELS[$key][1] ?? V302ShortenLongPaths::LABELS[$key][1] ?? $name, $registry->get($key)?->getLabel(), $key);
            if (isset(self::NAMES_USED_AGAIN[$former])) {
                self::assertNotSame($key, self::NAMES_USED_AGAIN[$former]);
                self::assertSame($former, $registry->get(self::NAMES_USED_AGAIN[$former])?->getLabel());
                continue;
            }
            self::assertNotContains($former, $labels, 'A former name names a task again.');
        }

        self::assertSame(['Shorten Filenames', 'Shorten Long Filenames'], V254TaskCatalogNames::LABELS['180674e4']);
    }

    public function testTheLongestVerbWins(): void
    {
        $verbs = self::verbs();

        self::assertSame('Clean Up', self::verbOf('Clean Up After Media Manager Upgrades', $verbs));
        self::assertSame('Clean', self::verbOf('Clean Subtitle Files', $verbs));
        self::assertSame('Check for', self::verbOf('Check for Updates', $verbs));
        self::assertNull(self::verbOf('Cleanup Things', $verbs));
    }

    /** @return list<string> The verbs of the table, the longest first. */
    private static function verbs(): array
    {
        $text = (string) file_get_contents(self::STANDARDS);
        preg_match('/^### Task names\n(.*?)^Enforced: `TaskNameVerbsTest`/ms', $text, $section);
        $table = $section[1] ?? '';
        self::assertNotSame('', $table, 'CODING_STANDARDS has no "Task names" section.');
        preg_match_all('/^\| ([A-Z][A-Za-z -]*?) \| [^|\n]+ \|$/m', $table, $rows);
        $verbs = array_values(array_filter($rows[1], static fn(string $verb): bool => $verb !== 'Verb'));
        self::assertGreaterThan(40, count($verbs), 'The table was not read.');
        self::assertSame(array_values(array_unique($verbs)), $verbs, 'A verb is listed twice.');
        usort($verbs, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        return $verbs;
    }

    /** @param list<string> $verbs */
    private static function verbOf(string $label, array $verbs): ?string
    {
        foreach ($verbs as $verb) {
            if ($label === $verb || str_starts_with($label, $verb . ' ')) {
                return $verb;
            }
        }

        return null;
    }

    /** @return list<string> The labels of the built-in tasks. */
    private static function labels(): array
    {
        $labels = array_values(array_map(static fn(TaskDefinition $definition): string => $definition->getLabel(), (new TaskRegistry())->all()));
        self::assertGreaterThan(100, count($labels));

        return $labels;
    }
}
