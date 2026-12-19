<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Batch\Contracts\ComparesSeasonFilesInterface;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Models\BatchMode;
use PHPUnit\Framework\TestCase;

/**
 * Every task whose own batch mode is a season compares the files of each season with each other,
 * so it declares {@see ComparesSeasonFilesInterface}, and the run gives it batches of one season
 * whatever batch mode a command line asks for.
 *
 * Without the declaration, a run of Find Mixed Release Groups in batches of every file compared each
 * file with the whole library and listed every release group of the library in each file's report,
 * about 116 KB a file, and a run in batches of one file compared each file with none.
 */
final class SeasonComparingTaskInventoryTest extends TestCase
{
    private const string USER_TASK_DIR = __DIR__ . '/../../../src/Tasks/User';

    public function testEveryTaskThatWorksASeasonAtATimeDeclaresItComparesTheSeason(): void
    {
        $seasonTasks = [];
        $declaring = [];
        foreach ($this->taskClasses() as $class) {
            $reflection = new \ReflectionClass($class);
            if (!$reflection->implementsInterface(ProcessorInterface::class)) {
                continue;
            }
            if ($this->worksASeasonAtATime($reflection)) {
                $seasonTasks[] = $reflection->getShortName();
            }
            if ($reflection->implementsInterface(ComparesSeasonFilesInterface::class)) {
                $declaring[] = $reflection->getShortName();
            }
        }

        self::assertSame($seasonTasks, $declaring, 'A task works a season at a time exactly when it compares the files of the season.');
        // The scan must find the tasks it guards, or it passes while checking nothing.
        self::assertContains('FindMixedReleaseGroups', $declaring);
        self::assertContains('FindAbnormalEpisodeBitrate', $declaring);
    }

    /**
     * Whether the task's own batch mode is a season, read from the source of the method that gives
     * it, because some tasks work their mode out from the run's options, which a test has none of.
     *
     * @param \ReflectionClass<object> $reflection
     */
    private function worksASeasonAtATime(\ReflectionClass $reflection): bool
    {
        $method = $reflection->getMethod('getDefaultBatchMode');
        $file = $method->getFileName();
        $start = $method->getStartLine();
        $end = $method->getEndLine();
        self::assertIsString($file);
        self::assertIsInt($start);
        self::assertIsInt($end);
        $lines = array_slice((array) file($file), $start - 1, $end - $start + 1);

        return str_contains(implode('', $lines), 'BatchMode::' . strtoupper(BatchMode::SEASON));
    }

    /** @return list<class-string> */
    private function taskClasses(): array
    {
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::USER_TASK_DIR, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (!str_contains($source, '#[Task(') || preg_match('/^namespace (\S+);/m', $source, $namespace) !== 1) {
                continue;
            }
            $class = $namespace[1] . '\\' . $file->getBasename('.php');
            if (class_exists($class) && !(new \ReflectionClass($class))->isAbstract()) {
                $classes[] = $class;
            }
        }
        sort($classes);
        self::assertNotEmpty($classes);

        return $classes;
    }
}
