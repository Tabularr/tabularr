<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Tasks\Batch\Processors\ProcessedFilesWindow;
use PHPUnit\Framework\TestCase;

/**
 * A Skip Processed run reads the processed memory of a chunk of its own listed files at a time,
 * in the list's order, and never the task's whole memory.
 */
final class ProcessedFilesWindowTest extends TestCase
{
    /** The list is read a chunk at a time as the run reaches each chunk, and each file is asked about once. */
    public function testTheRunsListIsReadAChunkAtATimeInItsOrder(): void
    {
        $reads = [];
        $window = $this->window($reads, ['/l/b' => [2, true], '/l/e' => [5, true]], chunk: 2);
        $window->follow(['/l/a', '/l/b', '/l/c', '/l/d', '/l/e']);

        $answers = array_map($window->processedIdAt(...), ['/l/a', '/l/b', '/l/c', '/l/d', '/l/e']);

        self::assertSame([null, 2, null, null, 5], $answers);
        self::assertSame([['/l/a', '/l/b'], ['/l/c', '/l/d'], ['/l/e']], $reads);
    }

    /**
     * A file the run reaches out of the list's order, such as one that moved while the run ran, is
     * read alone, and the chunk in hand is kept, so the files after it cost no second read.
     */
    public function testAFileOutOfTheListsOrderIsReadAloneAndTheChunkStays(): void
    {
        $reads = [];
        $window = $this->window($reads, ['/l/b' => [2, true], '/moved/x' => [9, true]], chunk: 3);
        $window->follow(['/l/a', '/l/b', '/l/c']);

        self::assertNull($window->processedIdAt('/l/a'));
        self::assertSame(9, $window->processedIdAt('/moved/x'));
        self::assertSame(2, $window->processedIdAt('/l/b'));
        self::assertNull($window->processedIdAt('/l/c'));

        self::assertSame([['/l/a', '/l/b', '/l/c'], ['/moved/x']], $reads);
    }

    /**
     * The id-keyed backstop answers a file of the chunk in hand from the chunk, and asks about any
     * other library file once, so a file renamed since the task processed it is still skipped.
     */
    public function testTheBackstopAnswersFromTheChunkAndAsksAboutOtherFilesOnce(): void
    {
        $reads = [];
        $probes = [];
        $window = $this->window($reads, ['/l/a' => [1, false]], chunk: 5, processed: [7], probes: $probes);
        $window->follow(['/l/a']);
        $window->processedIdAt('/l/a');

        self::assertFalse($window->isProcessed(1));
        self::assertTrue($window->isProcessed(7));
        self::assertTrue($window->isProcessed(7));
        self::assertFalse($window->isProcessed(8));

        self::assertSame([7, 8], $probes);
    }

    /** A chunk whose read fails gives nothing, which answers that nothing in it was processed, so its files are worked on. */
    public function testAChunkWhoseReadFailsIsWorkedOn(): void
    {
        $window = new ProcessedFilesWindow(static fn(array $paths): array => [], static fn(int $id): bool => false, 2);
        $window->follow(['/l/a', '/l/b']);

        self::assertNull($window->processedIdAt('/l/a'));
        self::assertNull($window->processedIdAt('/l/b'));
    }

    /**
     * @param list<list<string>> $reads each chunk read, in order
     * @param array<string, array{0: int, 1: bool}> $live each path's library ID and whether it was processed
     * @param list<int> $processed the library IDs the single-file probe answers yes for
     * @param list<int> $probes each library ID probed, in order
     */
    private function window(array &$reads, array $live, int $chunk, array $processed = [], array &$probes = []): ProcessedFilesWindow
    {
        return new ProcessedFilesWindow(
            static function (array $paths) use (&$reads, $live): array {
                $reads[] = $paths;

                return array_filter($live, static fn(string $path): bool => in_array($path, $paths, true), ARRAY_FILTER_USE_KEY);
            },
            static function (int $id) use (&$probes, $processed): bool {
                $probes[] = $id;

                return in_array($id, $processed, true);
            },
            $chunk,
        );
    }
}
