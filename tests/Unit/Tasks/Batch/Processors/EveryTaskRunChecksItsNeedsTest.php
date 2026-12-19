<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use PHPUnit\Framework\TestCase;

/**
 * Every place that builds the batch processor of a task's run gives it the check of the tools and
 * models the run's files need, so a run whose every file needs something missing stops at its start
 * with one sentence that names it, whether a worker runs it from the queue or `bin/run.php` runs it
 * from the command line. A place that builds one without the check would let each file fail or
 * skip on its own, under a reason that may not name what is missing.
 */
final class EveryTaskRunChecksItsNeedsTest extends TestCase
{
    public function testEveryRunOfATaskIsBuiltWithTheCheckOfItsNeeds(): void
    {
        $root = \dirname(__DIR__, 5) . '/src';
        $calls = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (!str_contains($source, 'BatchProcessorFactory') || str_ends_with($file->getPathname(), 'BatchProcessorFactory.php')) {
                continue;
            }
            // The factory is a constructor property whose name ends in BatchProcessorFactory or
            // processorFactory, and create() takes the processor first.
            if (preg_match_all('/->(?:batchProcessorFactory|processorFactory)\s*->create\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)/i', $source, $matches) === 0) {
                continue;
            }
            foreach ($matches[0] as $call) {
                $calls[] = substr($file->getPathname(), \strlen($root) + 1) . ': ' . preg_replace('/\s+/', ' ', $call);
            }
        }

        self::assertNotSame([], $calls, 'No call that builds a batch processor was found, so the test reads nothing.');
        $without = array_values(array_filter($calls, static fn(string $call): bool => !str_contains($call, 'startNeeds:')));
        self::assertSame([], $without, 'Pass startNeeds: TaskNeeds::forRun() to each, so the run checks what its files need before its first file.');
    }
}
