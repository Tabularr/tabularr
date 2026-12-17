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
        $this->logger->info(self::closingLine($stats['processed'], $stats['refreshed'], $stats['skipped'], $stats['failed'], $stats['gone']));
        $this->logger->debug(sprintf(
            'Elapsed=%.2fs Throughput=%.2f files/s Workers=%s',
            $elapsedSeconds,
            $throughput,
            CountFormatter::format($workerCount),
        ));
    }

    /**
     * The closing line of a sync, which Read Missing MediaInfo reads back through
     * {@see closingCounts()} for the count under its results bar.
     */
    public static function closingLine(int $processed, int $refreshed, int $skipped, int $failed, int $gone): string
    {
        return sprintf(
            'Looked at %s: read the MediaInfo of %s, %s needed no new read, and %s failed.%s',
            CountFormatter::withNoun($processed, 'file', 'files'),
            CountFormatter::format($refreshed),
            CountFormatter::format($skipped),
            CountFormatter::format($failed),
            match (true) {
                $gone === 1 => ' 1 file was replaced or removed before it was read.',
                $gone > 1   => ' ' . CountFormatter::format($gone) . ' files were replaced or removed before they were read.',
                default     => '',
            },
        );
    }

    /**
     * The counts a {@see closingLine()} names, or null for any other text.
     *
     * @return array{processed: int, refreshed: int, failed: int, gone: int}|null
     */
    public static function closingCounts(string $line): ?array
    {
        $pattern = '/^Looked at ([\d,]+) files?: read the MediaInfo of ([\d,]+), [\d,]+ needed no new read, and ([\d,]+) failed\.(?: (?:1 file was|([\d,]+) files were) replaced or removed before (?:it was|they were) read\.)?$/';
        if (preg_match($pattern, trim($line), $matches) !== 1) {
            return null;
        }
        $number = static fn(string $text): int => (int) str_replace(',', '', $text);
        $gone = isset($matches[4]) ? $number($matches[4]) : (str_contains($line, '1 file was replaced') ? 1 : 0);

        return ['processed' => $number($matches[1]), 'refreshed' => $number($matches[2]), 'failed' => $number($matches[3]), 'gone' => $gone];
    }
}
