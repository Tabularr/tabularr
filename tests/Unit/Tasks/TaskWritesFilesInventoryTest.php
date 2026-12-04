<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\User\Audio\ExtractAudio;
use App\Tasks\User\Convert\ExtractVideo;
use App\Tasks\User\Manage\CopyFiles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use PHPUnit\Framework\TestCase;

/**
 * Every task declares whether it writes the user's files, and the two declarations that
 * imply it agree with it.
 *
 * `writesFiles` is what "Library Access: Read only" gates, so a task that omits it would
 * either be refused when it should run or run when it should be refused, depending on the
 * default it fell through to. There is no default on the attribute, so the omission is an
 * ArgumentCountError at boot. This test reads the source text first, so the report names the
 * class rather than the line PHP happened to be on.
 *
 * See docs/LIBRARY_ACCESS.md "The declaration".
 */
final class TaskWritesFilesInventoryTest extends TestCase
{
    private const string USER_TASK_DIR = __DIR__ . '/../../../src/Tasks/User';

    /**
     * The tasks that write beside the user's media while declaring
     * `mutatesFiles: false`. That flag is the per-file concurrency classification, and each
     * of these produces a new file rather than editing the original, so it is correctly
     * false there and correctly true here. They are listed because they are the reason the
     * two flags cannot be one.
     *
     * @var list<string>
     */
    private const array PRODUCES_NEW_FILES = [CopyFiles::class, ExtractAudio::class, ExtractSubtitles::class, ExtractVideo::class];

    public function testEveryUserTaskDeclaresWhetherItWritesFiles(): void
    {
        $missing = [];
        foreach ($this->taskSources() as $class => $source) {
            if (preg_match('/#\[Task\(.*?\bwritesFiles\s*:\s*(true|false)\s*,/s', $source) !== 1) {
                $missing[] = $class;
            }
        }

        self::assertSame(
            [],
            $missing,
            'These tasks do not declare writesFiles. It says whether the task can create, '
            . 'change, move or delete a file outside the app\'s own directories, which is '
            . 'what read-only library access refuses: ' . implode(', ', $missing),
        );
    }

    public function testAMutatingTaskAlsoWritesFiles(): void
    {
        $contradictions = [];
        foreach ($this->declarations() as $class => [$writesFiles, $mutatesFiles, $resultProfile]) {
            if ($mutatesFiles && !$writesFiles) {
                $contradictions[] = $class;
            }
        }

        self::assertSame(
            [],
            $contradictions,
            'A task that edits or renames the original file in place writes files by '
            . 'definition: ' . implode(', ', $contradictions),
        );
    }

    public function testAMutationProfileTaskAlsoWritesFiles(): void
    {
        $contradictions = [];
        foreach ($this->declarations() as $class => [$writesFiles, $mutatesFiles, $resultProfile]) {
            if ($resultProfile === 'Mutation' && !$writesFiles) {
                $contradictions[] = $class;
            }
        }

        self::assertSame(
            [],
            $contradictions,
            'A task whose results are worded as a mutation has to be able to write: '
            . implode(', ', $contradictions),
        );
    }

    /**
     * The three produce-new tasks are the reason `mutatesFiles` cannot carry this meaning,
     * so their pairing is pinned rather than left to the two implication tests above, which
     * a false `writesFiles` would satisfy.
     */
    public function testTheProduceNewTasksWriteFilesWhileStayingFileSafe(): void
    {
        $declarations = $this->declarations();

        foreach (self::PRODUCES_NEW_FILES as $class) {
            self::assertArrayHasKey($class, $declarations, $class . ' is no longer a user task.');
            [$writesFiles, $mutatesFiles] = $declarations[$class];
            self::assertTrue($writesFiles, $class . ' writes a file beside the user\'s media.');
            self::assertFalse($mutatesFiles, $class . ' produces a new file rather than editing the original.');
        }
    }

    /**
     * The declared values per class, read from the loaded attribute rather than the source,
     * so this covers what the engine actually sees.
     *
     * @return array<string, array{0: bool, 1: bool, 2: string}>
     */
    private function declarations(): array
    {
        $scanner = new TaskClassScanner();
        $declarations = [];
        foreach ($scanner->scan(self::USER_TASK_DIR, 'App\\Tasks\\User') as $class) {
            $attribute = $scanner->getAttribute($class);
            if ($attribute === null) {
                continue;
            }
            $declarations[$class] = [
                $attribute->writesFiles,
                $attribute->mutatesFiles,
                $attribute->resultProfile->name,
            ];
        }

        self::assertNotEmpty($declarations, 'the task scan must find the user tasks');

        return $declarations;
    }


    /** @return array<string, string> class basename to file contents */
    private function taskSources(): array
    {
        $sources = [];
        foreach ((array) glob(self::USER_TASK_DIR . '/*/*.php') as $file) {
            $path = (string) $file;
            $contents = (string) file_get_contents($path);
            if (!str_contains($contents, '#[Task(')) {
                continue;
            }
            $sources[basename($path, '.php')] = $contents;
        }

        self::assertNotEmpty($sources, 'the task directory must hold task classes');

        return $sources;
    }
}
