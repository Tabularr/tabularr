<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\MigrationStatus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\ChildPhp;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/StepWatch.php
 *
 * A step that passes half of the update's memory_limit writes a warning while the update goes on,
 * and a step that runs out of the memory_limit is named, with the reason in words, in the log and
 * in the update's record, from the shutdown of a child process whose memory_limit is 32 MB. The
 * record is written with 8 MB of new memory, as the update's process needs to resolve its event
 * flusher and land the error on the Events page after PHP ran out. The gate runs it under the
 * Linux package's PHP too, as {@see ChildPhp} says, because PHP 8.6 frees what a shutdown function
 * reaches earlier than 8.5 does.
 */
#[Group(ChildPhp::GROUP)]
final class StepWatchInAChildProcessTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAStepPastHalfTheLimitWritesAWarningAndTheUpdateGoesOn(): void
    {
        [$exit, $lines] = $this->child('half', $this->createTemporaryDirectory('step-watch') . '/state.json');

        self::assertSame(0, $exit);
        $warnings = array_values(array_filter($lines, static fn(array $line): bool => $line['level'] === 'Warning'));
        self::assertCount(1, $warnings, 'One warning for the one step past half the limit.');
        self::assertMatchesRegularExpression(
            '/^The update step Giving each file its own line of versions \(schema v355\) used \d+ MB of memory, more than half of the 32 MB that PHP lets the update use\./',
            (string) $warnings[0]['message'],
        );
        $infos = array_values(array_filter($lines, static fn(array $line): bool => $line['level'] === 'Info'));
        self::assertMatchesRegularExpression('/^Schema step to v355 \(Giving each file its own line of versions\) took [\d.]+ s, and its peak heap was \d+ MB, of the 32 MB memory_limit\.$/', (string) ($infos[0]['message'] ?? ''));
    }

    /**
     * The warning names only the step that passed half of the limit, so a step after it that held
     * next to nothing logs a figure of its own without a warning, although PHP still holds the
     * pages the first step's rows stood on, because the first step kept a few of its rows. The
     * child runs under 64 MB here, because the process itself holds more than half of 32 MB before
     * any step runs.
     */
    public function testOnlyTheStepThatHeldMoreThanHalfIsWarnedAbout(): void
    {
        [$exit, $lines] = $this->child('half-then-small', $this->createTemporaryDirectory('step-watch') . '/state.json', '64M');

        self::assertSame(0, $exit);
        $warnings = array_values(array_filter($lines, static fn(array $line): bool => $line['level'] === 'Warning'));
        self::assertCount(1, $warnings, json_encode($lines) ?: '');
        self::assertStringContainsString('(schema v355)', (string) $warnings[0]['message']);
        $infos = array_values(array_filter($lines, static fn(array $line): bool => $line['level'] === 'Info'));
        self::assertMatchesRegularExpression('/^Schema step to v356 \\(A step that holds next to nothing\\) took [\\d.]+ s, and its peak heap was (\\d+) MB/', (string) ($infos[1]['message'] ?? ''));
        preg_match('/peak heap was (\\d+) MB/', (string) ($infos[1]['message'] ?? ''), $small);
        self::assertLessThan(28, (int) ($small[1] ?? 99), (string) ($infos[1]['message'] ?? ''));
    }

    public function testAStepThatRunsOutOfMemoryIsNamedInTheLogAndTheRecord(): void
    {
        $statePath = $this->createTemporaryDirectory('step-watch') . '/state.json';

        [$exit, $lines] = $this->child('out', $statePath);

        self::assertNotSame(0, $exit, 'PHP stops the process.');
        $errors = array_values(array_filter($lines, static fn(array $line): bool => $line['level'] === 'Error'));
        self::assertSame(
            ['Migration step to v355 (Giving each file its own line of versions) failed: The update ran out of the 32 MB of memory that PHP lets it use, so PHP stopped it and the step changed nothing.'],
            array_column($errors, 'message'),
        );
        $snapshot = (new MigrationState($statePath))->read();
        self::assertSame(MigrationStatus::Failed, $snapshot->status);
        self::assertSame('Giving each file its own line of versions', $snapshot->stepLabel);
        self::assertSame('The update ran out of the 32 MB of memory that PHP lets it use, so PHP stopped it and the step changed nothing.', $snapshot->error);
    }

    /** A step that asks for far more than the limit at once is named as one that ran out. */
    public function testAStepThatAsksForFarMoreThanTheLimitIsRecorded(): void
    {
        $statePath = $this->createTemporaryDirectory('step-watch') . '/state.json';

        [$exit] = $this->child('far', $statePath);

        self::assertNotSame(0, $exit);
        $snapshot = (new MigrationState($statePath))->read();
        self::assertSame(MigrationStatus::Failed, $snapshot->status);
        self::assertSame('The update ran out of the 32 MB of memory that PHP lets it use, so PHP stopped it and the step changed nothing.', $snapshot->error);
    }

    /**
     * A step that PHP stops for another reason than memory is recorded with that reason, also
     * under no memory_limit, where the room after running out has no limit to raise.
     */
    public function testAStepThatPhpStopsForAnotherReasonIsRecordedUnderNoLimit(): void
    {
        $statePath = $this->createTemporaryDirectory('step-watch') . '/state.json';

        [$exit, $lines] = $this->child('time', $statePath, '-1');

        self::assertNotSame(0, $exit);
        $snapshot = (new MigrationState($statePath))->read();
        self::assertSame(MigrationStatus::Failed, $snapshot->status, json_encode($lines) ?: '');
        self::assertSame('The update ran longer than PHP lets it run, so PHP stopped it and the step changed nothing.', $snapshot->error);
    }

    /** @return array{int, list<array{level: string, message: string}>} */
    private function child(string $mode, string $statePath, string $memoryLimit = '32M'): array
    {
        [$command, $environment] = ChildPhp::command(dirname(__DIR__, 4) . '/Support/Migration/run_step_watch.php', [$mode, $statePath], ['memory_limit' => $memoryLimit]);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $lines = [];
        foreach (preg_split('/\R/', trim($out)) ?: [] as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded) && is_string($decoded['level'] ?? null)) {
                $lines[] = ['level' => $decoded['level'], 'message' => is_string($decoded['message'] ?? null) ? $decoded['message'] : ''];
            }
        }

        return [$exit, $lines];
    }
}
