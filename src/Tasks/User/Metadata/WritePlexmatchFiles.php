<?php

declare(strict_types=1);

namespace App\Tasks\User\Metadata;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\Library\Services\LiveFileRegistrar;
use App\MediaManager\PlexmatchWarnings;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Plexmatch\PlexmatchResult;
use App\MediaServer\Plexmatch\PlexmatchRun;
use App\MediaServer\Plexmatch\PlexmatchRunFactory;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskRunOptions;

/**
 * Writes one `.plexmatch` into each series folder whose files Plex shows as the wrong episode in the
 * order it shows the series in. It tells Plex the TMDB number of each file in that order, so the
 * files keep their names. See docs/MEDIA_SERVERS.md "The .plexmatch files".
 */
#[Task(
    resultProfile: TaskResultProfile::Metadata,
    changeVerb   : 'written',
    resultWords  : ['noun' => '.plexmatch file', 'nouns' => '.plexmatch files'],
    key          : '1708a5da',
    label        : 'Write .plexmatch Files',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'A small text file in each series folder tells Plex which TMDB episode each video is, so the videos keep their names. Only a series whose files Plex shows as the wrong episode gets one.',
    icon         : 'fa-file-circle-plus',
    category     : 'metadata',
    defaults     : [
        'include_extensions'       => ['@video'],
        'skip_processed'     => false,
        'check_file_use'     => false,
        self::OPTION_SAVE    => self::DEFAULT_SAVE,
        self::OPTION_REFRESH => self::DEFAULT_REFRESH,
    ],
    optionsSchema: [
        [
            'key'         => self::OPTION_SAVE,
            'type'        => 'checkbox',
            'label'       => 'Keep Watch History',
            'description' => 'Watched state, counts, and positions of each series are kept and put back, because files that change season can trade theirs. The Plex connection needs Allow Writing Watch History.',
            'help'        => ['topic' => 'subject:write-plexmatch-keeps-watch-history', 'label' => 'Why keep watch history?'],
        ],
        [
            'key'         => self::OPTION_REFRESH,
            'type'        => 'checkbox',
            'label'       => 'Scan Series in Plex',
            'description' => 'Plex scans each series folder after its file is written, which puts the episodes at the numbers the file gives. When this is off, Plex reads the file at its next scan.',
            'folded'      => true,
        ],
    ],
    mutatesFiles : false,
    hiddenSharedOptions: ['ask_connections_to_rescan', 'rename_in_media_manager'],
    notice       : self::NOTICE,
    requiredConnections: [ConnectionRole::MediaServer],
    connectionKinds: [MediaKind::Series],
    reportUnit: ReportUnit::Title,
)]
final class WritePlexmatchFiles extends AbstractPlexmatchTask
{
    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        TitlePathResolver $titlePathResolver,
        PlexmatchRunFactory $runs,
        PlexmatchWarnings $plexmatchWarnings,
        TaskRunOptions $taskRunOptions,
        private readonly LiveFileRegistrar $liveFileRegistrar,
    ) {
        parent::__construct($config, $logger, $resultHandler, $titlePathResolver, $runs, $plexmatchWarnings, $taskRunOptions);
    }

    /** A file the run names may be one no scan has found yet, and its line is planned from the library. */
    #[\Override]
    protected function processSeries(PlexmatchRun $run, string $titlePath, TaskRunFile $taskRunFile): PlexmatchResult
    {
        foreach ($this->runOptions->isDryRun() ? [] : $this->namedFiles[$titlePath] ?? [] as $file) {
            $this->liveFileRegistrar->register($file, $titlePath);
        }

        return $run->write($titlePath);
    }

    #[\Override]
    protected function saveReason(): string
    {
        return 'Write .plexmatch Files, before the change';
    }
}
