<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Config\SettingsRegistry;
use App\Core\Models\ResultSubtype;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionQueue;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Exercises the pool bound, live locks, FIFO draining and worker release over real files. */
final class EmbeddedTextExtractionQueueTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTwoWorkersDrainTwoHundredAndFiftyRequests(): void
    {
        $queue = new EmbeddedTextExtractionQueue(new EmbeddedTextStore($this->createTemporaryDirectory('extraction-queue')));
        $slots = [];
        for ($fileId = 1; $fileId <= 250; $fileId++) {
            $result = $queue->enqueue(new EmbeddedTextKey($fileId, 100, 1));
            self::assertTrue($result->isSuccess());
            if ($result->getValue() !== null) {
                $slots[] = $result->getValue();
            }
        }
        self::assertSame([0, 1], $slots);
        $first = $queue->claim(0);
        $second = $queue->claim(1);
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNull($queue->claim(0));
        $processed = [];
        while (($entry = $queue->next(0, $first)) !== null) {
            $processed[] = $entry;
        }
        self::assertCount(250, array_unique($processed));
        self::assertFalse(is_resource($first));
        self::assertNull($queue->next(1, $second));
        self::assertSame(0, $queue->enqueue(new EmbeddedTextKey(251, 100, 1))->getValue());
    }

    public function testFailedSpawnReleasesItsReservationAndPreservesOtherRequests(): void
    {
        $queue = new EmbeddedTextExtractionQueue(new EmbeddedTextStore($this->createTemporaryDirectory('extraction-queue')));
        $failed = new EmbeddedTextKey(1, 100, 1);
        $other = new EmbeddedTextKey(2, 100, 1);
        self::assertSame(0, $queue->enqueue($failed)->getValue());
        self::assertSame(1, $queue->enqueue($other)->getValue());
        $queue->cancelStart($failed, 0);
        self::assertFalse($queue->isQueued($failed));
        self::assertTrue($queue->isQueued($other));
        self::assertSame(0, $queue->enqueue(new EmbeddedTextKey(3, 100, 1))->getValue());
    }

    public function testAbandonedReservationsDoNotClaimLivePendingWork(): void
    {
        $directory = $this->createTemporaryDirectory('extraction-queue');
        $queue = new EmbeddedTextExtractionQueue(new EmbeddedTextStore($directory));
        $key = new EmbeddedTextKey(1, 100, 1);
        self::assertSame(0, $queue->enqueue($key)->getValue());
        touch($directory . '/.worker-0.reserved', time() - 120);
        clearstatcache();
        self::assertFalse($queue->isQueued($key));
        self::assertSame(0, $queue->enqueue($key)->getValue());
    }

    public function testDrainUsesOldestTimestampThenLexicalKeyOrder(): void
    {
        $directory = $this->createTemporaryDirectory('extraction-order');
        $queue = new EmbeddedTextExtractionQueue(new EmbeddedTextStore($directory));
        foreach ([2, 10, 3] as $id) {
            $queue->enqueue(new EmbeddedTextKey($id, 100, 1))->getValue();
            touch($directory . '/.queued-' . $id . '-100-1', $id === 3 ? 100 : 200);
        }
        file_put_contents($directory . '/.queued-invalid', '');
        touch($directory . '/.queued-invalid', 50);
        clearstatcache();
        $handle = $queue->claim(0);
        if ($handle === null) {
            self::fail('The fixture worker cannot claim its slot.');
        }
        try {
            $drained = [];
            while (($entry = $queue->next(0, $handle)) !== null) {
                $drained[] = $entry;
            }
            self::assertSame(['3-100-1', '10-100-1', '2-100-1'], $drained);
        } finally {
            if (is_resource($handle)) {
                $queue->release(0, $handle);
            }
        }
    }

    public function testDuplicateAdmissionLeavesOneRequestToDrain(): void
    {
        $queue = new EmbeddedTextExtractionQueue(new EmbeddedTextStore($this->createTemporaryDirectory('extraction-duplicate')));
        $key = new EmbeddedTextKey(1, 100, 1);
        $queue->enqueue($key)->getValue();
        $queue->enqueue($key)->getValue();
        $handle = $queue->claim(0);
        if ($handle === null) {
            self::fail('The fixture worker cannot claim its slot.');
        }
        try {
            self::assertSame([$key->directoryName(), null], [$queue->next(0, $handle), $queue->next(0, $handle)]);
        } finally {
            if (is_resource($handle)) {
                $queue->release(0, $handle);
            }
        }
    }

    /**
     * An extraction Read New Subtitles asked for waits while a library scan runs, and one a person
     * waits on is drained first and also during a scan. A person's request for a video the run
     * queued makes it a person's, and the run's request never makes a person's wait.
     */
    public function testABackgroundRequestWaitsWhileForegroundRequestsGoFirst(): void
    {
        $directory = $this->createTemporaryDirectory('extraction-background');
        $queue = new EmbeddedTextExtractionQueue(new EmbeddedTextStore($directory));
        $runs = new EmbeddedTextKey(1, 100, 1);
        $person = new EmbeddedTextKey(2, 100, 1);
        $promoted = new EmbeddedTextKey(3, 100, 1);
        $kept = new EmbeddedTextKey(4, 100, 1);
        $queue->enqueue($runs, true)->getValue();
        $queue->enqueue($promoted, true)->getValue();
        $queue->enqueue($promoted)->getValue();
        $queue->enqueue($kept)->getValue();
        $queue->enqueue($kept, true)->getValue();
        $queue->enqueue($person)->getValue();
        self::assertTrue($queue->isQueued($runs), 'A reserved worker will drain the background request.');
        $handle = $queue->claim(0);
        if ($handle === null) {
            self::fail('The fixture worker cannot claim its slot.');
        }
        try {
            $duringTheScan = [];
            while (($entry = $queue->next(0, $handle, false)) !== null) {
                $duringTheScan[] = $entry;
            }
            sort($duringTheScan);
            self::assertSame([$person->directoryName(), $promoted->directoryName(), $kept->directoryName()], $duringTheScan, 'Only the requests a person waits on are drained during a scan, each once.');
            self::assertFalse(is_resource($handle), 'The worker ends when only background requests are left during a scan.');
            self::assertFileExists($directory . '/.background-' . $runs->directoryName(), 'The background request stays for after the scan.');
        } finally {
            if (is_resource($handle)) {
                $queue->release(0, $handle);
            }
        }

        $after = $queue->claim(0);
        if ($after === null) {
            self::fail('The fixture worker cannot claim its slot after the scan.');
        }
        try {
            self::assertSame([$runs->directoryName(), null], [$queue->next(0, $after, true), $queue->next(0, $after, true)]);
        } finally {
            if (is_resource($after)) {
                $queue->release(0, $after);
            }
        }
    }

    /** A person's request is drained before the run's requests queued earlier. */
    public function testAForegroundRequestIsDrainedBeforeOlderBackgroundOnes(): void
    {
        $directory = $this->createTemporaryDirectory('extraction-priority');
        $queue = new EmbeddedTextExtractionQueue(new EmbeddedTextStore($directory));
        foreach ([1, 2, 3] as $id) {
            $queue->enqueue(new EmbeddedTextKey($id, 100, 1), true)->getValue();
            foreach (glob($directory . '/.*-' . $id . '-100-1') ?: [] as $request) {
                touch($request, 100 + $id);
            }
        }
        $queue->enqueue(new EmbeddedTextKey(9, 100, 1))->getValue();
        touch($directory . '/.queued-9-100-1', 500);
        clearstatcache();
        $handle = $queue->claim(0);
        if ($handle === null) {
            self::fail('The fixture worker cannot claim its slot.');
        }
        try {
            $drained = [];
            while (($entry = $queue->next(0, $handle, true)) !== null) {
                $drained[] = $entry;
            }
            self::assertSame(['9-100-1', '1-100-1', '2-100-1', '3-100-1'], $drained);
        } finally {
            if (is_resource($handle)) {
                $queue->release(0, $handle);
            }
        }
    }

    public function testAnExpiredReservationStillHasALiveWorkerUntilRelease(): void
    {
        $directory = $this->createTemporaryDirectory('extraction-live');
        $queue = new EmbeddedTextExtractionQueue(new EmbeddedTextStore($directory));
        $key = new EmbeddedTextKey(1, 100, 1);
        $queue->enqueue($key)->getValue();
        touch($directory . '/.worker-0.reserved', time() - SettingsRegistry::EMBEDDED_TEXT_START_GRACE_SECONDS - 1);
        clearstatcache();
        $handle = $queue->claim(0);
        if ($handle === null) {
            self::fail('The fixture worker cannot claim its slot.');
        }
        try {
            self::assertTrue($queue->isQueued($key));
        } finally {
            $queue->release(0, $handle);
        }
        self::assertFalse($queue->isQueued($key));
    }

    public function testAnUnusableRootReturnsAFilesystemFailure(): void
    {
        $path = $this->createTemporaryFile('extraction-blocked', 'blocked');
        $queue = new EmbeddedTextExtractionQueue(new EmbeddedTextStore($path));

        self::assertTrue($queue->enqueue(new EmbeddedTextKey(1, 100, 1))->isSubtype(ResultSubtype::FileSystemFailure));
    }

    public function testAnUnavailableAdmissionMutexReleasesTheWorker(): void
    {
        $directory = $this->createTemporaryDirectory('extraction-mutex');
        $queue = new EmbeddedTextExtractionQueue(new EmbeddedTextStore($directory));
        $key = new EmbeddedTextKey(1, 100, 1);
        $queue->enqueue($key)->getValue();
        $handle = $queue->claim(0);
        if ($handle === null) {
            self::fail('The fixture worker cannot claim its slot.');
        }
        unlink($directory . '/.queue-lock');
        mkdir($directory . '/.queue-lock');

        $next = $queue->next(0, $handle);

        self::assertSame([null, false, false], [$next, is_resource($handle), is_file($directory . '/.worker-0.reserved')]);
    }
}
