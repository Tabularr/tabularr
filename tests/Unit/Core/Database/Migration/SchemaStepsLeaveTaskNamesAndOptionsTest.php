<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use PHPUnit\Framework\TestCase;

/**
 * A schema step never renames a name Tabularr made from a task's name, and never rewrites a saved
 * set of task options by its names, because both are read when they are loaded: a generated name
 * is drawn with the task's label now ({@see \App\Tasks\Naming\GeneratedNameSync}), and saved
 * options are read through what each option declares it was before
 * ({@see \App\Tasks\Execution\SavedTaskOptions}). A step that did either would run again on a
 * database of every released version, and a rename it missed would stay.
 *
 * Steps up to 348 are kept as they are, because a database of a released version still runs them,
 * and step 348 is the one that marks the generated names. A step after it that names a task's
 * stored name or options fails here. The same holds for every stored writer of options: each
 * insert that saves a set of options saves the version it is in.
 *
 * CODING_STANDARDS "Task names" and "Task options" hold the rule.
 */
final class SchemaStepsLeaveTaskNamesAndOptionsTest extends TestCase
{
    /** The last main schema step allowed to write task names or saved options. */
    private const int LAST_MAIN_STEP = 348;

    /** The last runtime schema step allowed to write saved options. */
    private const int LAST_RUNTIME_STEP = 120;

    /**
     * The steps after the marking step that write a key of a run's options which no task option
     * declares, so no rename reads it, each with the keys and why. Such a step may name
     * `options_json` and no other column of {@see COLUMNS}.
     *
     * @var array<string, string>
     */
    private const array WRITE_ONLY_UNDECLARED_KEYS = [
        'V350OwedWork.php'            => "It marks each waiting scan whose folders it moves into scan_owed_folders with owed_folders, and reads scan_gates, which only the scan's own launch sets.",
        'R121OwedWorkFromRuntime.php' => "It moves the counts of the runtime table scan_joins into scan_requests of each waiting scan, a record of who asked for the scan.",
        'V367RunInputs.php'           => "It moves the watched_files a folder watcher's launch wrote among a run's options to job_inputs, a list of files no task option declares.",
    ];

    /**
     * The steps after the marking step that read a task's stored name or options and write neither, each
     * with why. Such a step may name the columns of {@see COLUMNS}, but no `UPDATE` in it sets one.
     *
     * @var array<string, string>
     */
    private const array READ_ONLY = [
        'V352TrackAndStarterCopiesFollowTheirTemplate.php' => "It reads each Edit Tracks preset's name and options to recognize an unchanged copy of a track template, and writes template_json alone.",
    ];

    /** The columns that hold a task's stored name or a saved set of its options. */
    private const array COLUMNS = ['options_json', 'settings_json', 'preset_name', 'schedule_name', 'name_kind', 'name_prefix', 'name_suffix', 'options_version'];

    /**
     * The table each column holds task options in only, where its name is also a column of other
     * tables. `settings_json` holds a run's options in `job_settings`, and the settings of a library,
     * a library path, a connection, or a notification target elsewhere, so a step names it as a
     * task's options only when it names that table too.
     */
    private const array SHARED_COLUMN_TABLES = ['settings_json' => 'job_settings'];

    public function testNoStepAfterTheMarkingStepWritesATaskNameOrSavedOptions(): void
    {
        $root = dirname(__DIR__, 5) . '/src/Core/Database/Migration/';
        $offenders = [];
        foreach ([['Steps/V', self::LAST_MAIN_STEP], ['RuntimeSteps/R', self::LAST_RUNTIME_STEP]] as [$prefix, $last]) {
            $files = glob($root . $prefix . '*.php');
            self::assertNotFalse($files);
            self::assertNotSame([], $files, $prefix);
            foreach ($files as $file) {
                if (preg_match('/[VR](\d+)[A-Z]\w*\.php$/', $file, $number) !== 1 || (int) $number[1] <= $last) {
                    continue;
                }
                $source = (string) file_get_contents($file);
                if (isset(self::READ_ONLY[basename($file)])) {
                    foreach (self::COLUMNS as $column) {
                        if (preg_match('/\bUPDATE\b[^;]*?\bSET\b[^;]*\b' . $column . '\s*=/is', $source) === 1) {
                            $offenders[] = basename($file) . ' writes ' . $column;
                        }
                    }
                    continue;
                }
                foreach (self::COLUMNS as $column) {
                    if ($column === 'options_json' && isset(self::WRITE_ONLY_UNDECLARED_KEYS[basename($file)])) {
                        continue;
                    }
                    $table = self::SHARED_COLUMN_TABLES[$column] ?? null;
                    if ($table !== null && preg_match('/\b' . $table . '\b/i', $source) !== 1) {
                        continue;
                    }
                    if (preg_match('/\b' . $column . '\b/i', $source) === 1) {
                        $offenders[] = basename($file) . ' names ' . $column;
                    }
                }
                if (preg_match('/\bUPDATE\s+["`]?triggers["`]?\s+SET\b[^;]*\bname\b/is', $source) === 1) {
                    $offenders[] = basename($file) . ' writes a trigger name';
                }
            }
        }

        self::assertSame([], $offenders, 'A task rename or an option rename needs no schema step: declare an earlier name, value, or default on the option, and a generated name follows its task when Tabularr starts. See CODING_STANDARDS "Task options" and "Task names".');
    }

    /** The test reads the steps, so a step file the pattern cannot number would pass unread. */
    public function testEveryStepFileIsNumbered(): void
    {
        $root = dirname(__DIR__, 5) . '/src/Core/Database/Migration/';
        foreach (['Steps/V', 'RuntimeSteps/R'] as $prefix) {
            foreach (glob($root . $prefix . '*.php') ?: [] as $file) {
                self::assertMatchesRegularExpression('/[VR]\d+[A-Z]\w*\.php$/', $file);
            }
        }
    }

    public function testEveryInsertOfSavedOptionsSavesTheirVersion(): void
    {
        $root = dirname(__DIR__, 5) . '/src';
        $missing = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            if (!str_ends_with($path, '.php') || str_contains($path, '/Database/Migration/') || str_contains($path, '/Database/Schema/')) {
                continue;
            }
            $source = (string) file_get_contents($path);
            if (preg_match_all('/INSERT\s+(?:OR\s+\w+\s+)?INTO\s+["`]?(task_presets|schedules|triggers|jobs|job_preset_snapshots)["`]?\s*\(([^)]*)\)/i', $source, $inserts, PREG_SET_ORDER) === 0) {
                continue;
            }
            foreach ($inserts as [, $table, $columns]) {
                $saves = preg_match('/\boptions_json\b/i', $columns) === 1 || $table === 'triggers';
                if ($saves && preg_match('/\boptions_version\b/i', $columns) !== 1) {
                    $missing[] = substr($path, strlen($root) + 1) . ' inserts into ' . $table . ' without options_version';
                }
            }
        }

        self::assertSame([], $missing, 'A saved set of options records the version it is in, TaskOptionHistory::VERSION, so a default changed later reads it as older.');
    }
}
