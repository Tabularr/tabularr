<?php

declare(strict_types=1);

namespace App\MediaInfo\Services;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Library\Scanner\RowUpdatePublisherFactory;

class MediaInfoSyncRunner
{
    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly Config           $config,
        private readonly RunOptions       $runOptions,
        private readonly MediaInfoService $mediainfoService,
        private readonly LoggerInterface  $logger,
        private readonly MediaInfoCheckProgressFactory $checkProgress,
        private readonly RowUpdatePublisherFactory $rowUpdates,
        private readonly MediaInfoReadFollowUp $followUp,
    ) {}

    public function run(?string $directoryPrefix = null): void
    {
        $workerCount = $this->config->getMediaInfoWorkers();
        $startedAt = $this->monotonicClock->now();
        $configuredDirectories = array_values(array_filter(
            $this->runOptions->getDirectories(),
            static fn(mixed $directory): bool => is_string($directory) && trim($directory) !== '',
        ));

        if ($directoryPrefix !== null && trim($directoryPrefix) !== '') {
            $scopes = [$directoryPrefix];
        } elseif ($configuredDirectories !== []) {
            $scopes = $configuredDirectories;
        } else {
            $scopes = [];
        }

        $this->logger->debug(sprintf(
            'Running MediaInfo sync scope: %s (workers=%s)',
            $scopes === [] ? 'ALL' : implode(', ', $scopes),
            CountFormatter::format($workerCount),
        ), LogCategory::forClass(self::class));

        // A sync over a library whose files are all current checks each one and writes
        // nothing, which takes minutes. The line this writes is what shows it moving, in the
        // log and in the task that runs this script.
        // The rows of the files it reads are announced in the name of the task that started it.
        $publisher = $this->rowUpdates->create(trim((string) getenv('TASK_JOB_ID')));
        // The files it read, as a packed list of ids, so each is finished below as a scan's
        // MediaInfo step finishes it. A scan leaves files to this run while Read MediaInfo in
        // Library Scans is off, and a song it reads then takes its album from its tags here.
        /** @var list<int> $read */
        $read = [];
        $stats = $this->mediainfoService->populateForLibrary(
            $scopes,
            progress: $this->checkProgress->create(),
            onFilePopulated: static function (int $mediaFileId, string $stage) use ($publisher, &$read): void {
                if ($stage === 'after') {
                    $publisher->publishFileUpdated($mediaFileId);
                    $read[] = $mediaFileId;
                }
            },
        );
        $publisher->flush();
        foreach (array_chunk($read, SettingsRegistry::MEDIAINFO_POPULATE_CHUNK_SIZE) as $chunk) {
            $this->followUp->filesRead($chunk);
        }

        $elapsedSeconds = max(0.001, $this->monotonicClock->now() - $startedAt);
        $throughput = $stats['processed'] / $elapsedSeconds;

        $this->logger->debug('MediaInfo sync complete.');
        $this->logger->info(sprintf(
            'MediaInfo sync complete: processed %s, refreshed %s, skipped %s and failed %s.%s',
            CountFormatter::withNoun($stats['processed'], 'file', 'files'),
            CountFormatter::format($stats['refreshed']),
            CountFormatter::format($stats['skipped']),
            CountFormatter::format($stats['failed']),
            match (true) {
                $stats['gone'] === 1 => ' 1 file was replaced or removed before it was read.',
                $stats['gone'] > 1   => ' ' . CountFormatter::format($stats['gone']) . ' files were replaced or removed before they were read.',
                default              => '',
            },
        ));
        $this->logger->debug(sprintf(
            'Elapsed=%.2fs Throughput=%.2f files/s Workers=%s',
            $elapsedSeconds,
            $throughput,
            CountFormatter::format($workerCount),
        ));
    }
}
