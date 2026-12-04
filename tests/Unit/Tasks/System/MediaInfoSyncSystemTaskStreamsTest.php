<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Logging\LoggerInterface;
use App\Core\Process\CommandRunner;
use App\Tasks\System\MediaInfoSyncSystemTask;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\StderrFlood;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;

/**
 * {@see MediaInfoSyncSystemTask} returns from a sync child that fills stderr before it
 * writes stdout, and still reports both streams.
 *
 * The child is `bin/mediainfo-sync.php`, a PHP script, so the flood reaches it as an
 * `auto_prepend_file`. The reporter records what it is told rather than writing a job row.
 */
#[Group('slow')]
final class MediaInfoSyncSystemTaskStreamsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTheSyncReturnsForAChildThatFillsStderrFirst(): void
    {
        $root = $this->createTemporaryDirectory('mediainfo-sync-streams');
        $stdout = 'MEDIAINFO-SYNC-STDOUT';
        $iniDirectory = StderrFlood::asPhpPrepend($root, StderrFlood::script($root, $stdout));

        $supervisor = new CommandRunner(
            new \App\Core\Utils\SystemMonotonicClock(),
            self::createStub(LoggerInterface::class),
            ToolAvailabilityFactory::configured(),
            TempPathProviderFactory::under($root . '/outer', 'outer'),
            new \Tests\Support\Process\NoCommandDeadline(),
        );

        $report = StderrFlood::supervise($supervisor, $root, strtr(<<<'PHP'
            putenv('TABULARR_DATA_DIR=' . __ROOT__ . '/data');
            putenv('PHP_INI_SCAN_DIR=' . __INI__);
            $reporter = new class extends \App\Tasks\Execution\Support\TaskProgressReporter {
                public array $emits = [];

                public function __construct()
                {
                }

                public function emit(string $status, int $percent, string $message, ?string $currentFile = null, string $logLevel = 'info', array $extra = []): void
                {
                    $raw = $extra['raw_output'] ?? null;
                    $this->emits[] = [
                        'status' => $status,
                        'level' => $logLevel,
                        'message' => substr($message, 0, 40),
                        'raw' => is_string($raw) ? strlen($raw) : null,
                    ];
                }

                public function isCancelRequested(): bool
                {
                    return false;
                }
            };
            $task = new \App\Tasks\System\MediaInfoSyncSystemTask(new \App\Core\Process\CommandRunner(
                new \App\Core\Utils\SystemMonotonicClock(),
                new \Tests\Support\Logging\SpyLogger(),
                \Tests\Support\ToolAvailabilityFactory::configured(),
                \Tests\Support\TempPathProviderFactory::under(__ROOT__ . '/inner', 'inner'),
                    new \Tests\Support\Process\NoCommandDeadline(),
            ));
            $context = new \App\Tasks\Execution\Context\TaskExecutionContext(
                1,
                'a3596770',
                ['timeout_seconds' => 60],
                [__ROOT__ . '/library'],
                null,
            );
            $result = $task->execute($context, $reporter);
            $report = ['success' => $result->isSuccess(), 'emits' => $reporter->emits];
            PHP, [
            '__ROOT__' => var_export($root, true),
            '__INI__' => var_export($iniDirectory, true),
        ]));

        self::assertFileExists(StderrFlood::ranMarker($root), 'the sync stand-in never ran');
        self::assertTrue($report['success'] ?? false, 'the sync succeeds: ' . json_encode($report));

        $emits = is_array($report['emits'] ?? null) ? $report['emits'] : [];
        $final = end($emits);
        self::assertIsArray($final);
        self::assertSame(
            strlen($stdout) + StderrFlood::STDERR_LINES * strlen(StderrFlood::STDERR_LINE),
            $final['raw'] ?? null,
            'the last emit carries every byte of both streams',
        );

        $stdoutEmits = array_filter(
            $emits,
            static fn(mixed $emit): bool => is_array($emit) && $emit['level'] === 'info' && $emit['message'] === $stdout,
        );
        self::assertNotEmpty($stdoutEmits, 'the stdout line is reported as progress');
    }
}
