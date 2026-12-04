<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Setup;

use App\Web\Setup\SetupWebhookJob;
use App\Web\Setup\SetupWebhookJobKind;
use App\Web\Setup\SetupWebhookJobs;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The record of the webhook jobs Setup runs, read by a page while a job of another process writes
 * it, which takes the record apart and writes it again under the record's lock.
 */
final class SetupWebhookJobsTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    /**
     * A page drawn while a job writes its step reads the run as it stood before or after, never the
     * emptied file between, because the read waits for the writer's lock.
     */
    public function testAPageDrawnWhileAJobWritesTheRecordStillReadsTheRun(): void
    {
        $runtime = $this->createTemporaryDirectory('setup-webhook-jobs-read');
        $jobs = new SetupWebhookJobs($runtime);
        self::assertNotNull(self::assertSucceeded($jobs->begin(SetupWebhookJobKind::Save, [
            new SetupWebhookJob('sonarr', 'Sonarr', SetupWebhookJob::RUNNING, '', time(), 0, 'http://192.168.1.10:7676'),
        ])));
        $record = $runtime . '/' . SetupWebhookJobKind::Save->fileName();
        $ready = $runtime . '/writer-ready';

        // A second process takes the lock, empties the file as a writer does before it writes the
        // run again, and holds it so for a moment.
        $writer = proc_open([PHP_BINARY, '-r', <<<'PHP'
            [, $record, $ready] = $argv;
            $handle = fopen($record, 'c+');
            flock($handle, LOCK_EX);
            $text = stream_get_contents($handle);
            ftruncate($handle, 0);
            file_put_contents($ready, '1');
            usleep(1_500_000);
            rewind($handle);
            fwrite($handle, $text);
            fflush($handle);
            flock($handle, LOCK_UN);
            fclose($handle);
            PHP, $record, $ready], [], $pipes);
        self::assertIsResource($writer);
        try {
            $deadline = microtime(true) + 20;
            while (!is_file($ready) && microtime(true) < $deadline) {
                usleep(20_000);
            }
            self::assertFileExists($ready, 'the writer took the lock');

            $run = $jobs->last(SetupWebhookJobKind::Save);
        } finally {
            proc_close($writer);
        }

        self::assertNotNull($run, 'the page waits for the writer and reads the run');
        self::assertSame('sonarr', $run->jobs[0]->connectionId);
    }

    /** A job may start up to a minute late and still end before the page stops waiting for it. */
    public function testAJobThatStartsMoreThanTheStartAllowanceLateHasStartedTooLate(): void
    {
        $job = new SetupWebhookJob('sonarr', 'Sonarr', SetupWebhookJob::RUNNING, '', 1000);

        self::assertFalse(SetupWebhookJobs::startedTooLate($job, 1000 + SetupWebhookJobs::START_SECONDS));
        self::assertTrue(SetupWebhookJobs::startedTooLate($job, 1001 + SetupWebhookJobs::START_SECONDS));
        self::assertSame(SetupWebhookJobs::STALE_SECONDS, \App\Web\Setup\SetupTriggers::APP_STEP_SECONDS + SetupWebhookJobs::START_SECONDS, 'a job that starts in time ends before it reads as stopped');
    }
}
