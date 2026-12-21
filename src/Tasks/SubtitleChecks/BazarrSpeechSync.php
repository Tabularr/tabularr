<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleChecks;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckRow;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Triggers\Trigger;
use App\Tasks\User\Subtitles\SubtitleSyncTaskOption;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;

/**
 * Syncs a subtitle from Bazarr to the speech once its check found how to line it up, while Sync
 * Subtitles from Bazarr to the Audio is on, which it is not unless a person turns it on.
 *
 * Only a check no person asked for is followed, because a person who asked looks at the result
 * and syncs from Edit Subtitles. Only a row that still waits is followed, because a row a person
 * marked checked or ignored is theirs, and a sync would put it back on the page. A row listed
 * again after its check was asked for holds a subtitle that changed since, so that check is about
 * the file as it was and is not followed either. The sync is Retime Subtitle Files with the method Against the
 * Speech, so it reads the check again from the kept profile, leaves a file it does not line up
 * clearly as it was, and keeps the history and the report every run keeps.
 *
 * The launch says that the writer handed the file over, as the hook from Bazarr that listed the
 * subtitle does, because the sync follows from that hook. Without it the file use check finds a
 * file Bazarr wrote seconds before and defers it, and nothing runs the sync again. The check
 * still defers a file written after the launch, because that write is not Bazarr's.
 */
final readonly class BazarrSpeechSync
{
    public function __construct(
        private Config $config,
        private TaskHandler $tasks,
        private TaskRegistry $registry,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * Launches the sync of each subtitle from Bazarr among these checks that found a change.
     *
     * @param list<SpeechCheckRow> $settled
     * @param array<int, NewSubtitleListing> $listings The rows of New Subtitles the checks belong to, by id.
     * @return list<string> The subtitle files it launched a sync for.
     */
    public function after(array $settled, array $listings): array
    {
        if (!$this->config->settingBool(SpeechCheckSetting::BAZARR_WRITE)) {
            return [];
        }
        $paths = [];
        foreach ($settled as $row) {
            $path = $row->subject->filePath;
            $listing = $row->subject->newSubtitleId === null ? null : ($listings[$row->subject->newSubtitleId] ?? null);
            if ($path === null || $row->askedByPerson || $listing?->source !== NewSubtitleSource::Bazarr || !$row->check->kind()->hasChange()
                || !$listing->isWaiting() || $listing->listedAt > $row->askedAt) {
                continue;
            }
            $paths[] = $path;
        }
        if ($paths === []) {
            return [];
        }
        $launched = $this->tasks->launch([
            'task_key' => $this->registry->keyFor(SyncSubtitleFiles::class),
            'target_paths' => $paths,
            'trigger_source' => Trigger::SOURCE_BAZARR,
            'writer_handover' => true,
            'options' => [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH],
        ])->log($this->resultHandler, __METHOD__);
        if ($launched->isFailure()) {
            return [];
        }
        $this->logger->verbose('Syncing ' . CountFormatter::withNoun(count($paths), 'subtitle', 'subtitles') . ' from Bazarr to the audio, the first ' . LogText::path($paths[0]) . '.', LogCategory::forClass(self::class));

        return $paths;
    }
}
