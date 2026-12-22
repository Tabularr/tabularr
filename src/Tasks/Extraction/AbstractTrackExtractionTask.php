<?php

declare(strict_types=1);

namespace App\Tasks\Extraction;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\TrackSelection\TrackTaskOption;

/** Reads extraction choices at each run boundary and delegates per-file work to the shared processor. */
abstract class AbstractTrackExtractionTask extends AbstractBatchProcessor
{
    public const string DEFAULT_DESTINATION_FOLDER = '';
    public const bool DEFAULT_HIDDEN_FILES = false;
    public const bool DEFAULT_OVERWRITE_EXISTING = false;
    public const bool DEFAULT_CHAPTERS = true;
    public const bool DEFAULT_COMMENTARY_TRACKS = false;
    /** @var list<string> */
    public const array DEFAULT_LANGUAGES = [];
    /** @var list<string> */
    public const array DEFAULT_AUDIO_CODECS = [];

    /** What a name with a leading dot costs, which each task that writes one says in its options. */
    public const string HIDDEN_OUTPUT_WARNING = 'The files are left out of the ' . NameMark::OPEN . 'Media Table' . NameMark::CLOSE . ' and of scans while ' . NameMark::OPEN . 'Skip Hidden Paths' . NameMark::CLOSE . ' is on.';

    public const array DESTINATION_FIELD = ['key' => 'destination_folder', 'type' => 'folder', 'label' => 'Destination Folder', 'description' => 'Extracted files are written to this folder, which must be outside every library. Leave blank to write beside the video.'];
    public const array OVERWRITE_FIELD = ['key' => 'overwrite_existing', 'type' => 'checkbox', 'label' => 'Replace Existing Output Files', 'description' => "A file that holds an extracted file's name moves to the trash. When the option is off, that file stays, and the track is skipped and reported.", 'folded' => true];

    #[SkipReason(when: 'No library scan has read the file, so the library holds no MediaInfo to choose its tracks from.', blocked: true)]
    private const string NO_MEDIAINFO = 'No MediaInfo. Run a scan first';

    #[SkipReason(when: 'The MediaInfo the library holds for the file lists no track at all.', blocked: true)]
    private const string NO_STREAMS = 'MediaInfo contains no streams';

    #[SkipReason(when: 'mkvmerge reads other tracks than the MediaInfo the library holds, as when the file changed after its last scan.', blocked: true)]
    private const string TRACKS_DIFFER = "The file's tracks differ from its MediaInfo. Rescan the file, then run the task again";

    #[SkipReason(when: 'A file already holds every output name, and *Replace Existing Output Files* is off.')]
    private const string ALREADY_EXTRACTED = 'Already extracted';

    #[SkipReason(when: 'An earlier file of the same run writes to an output name this file needs, as two videos of one name in different folders do when *Destination Folder* gathers them.', blocked: true)]
    private const string TAKEN_IN_RUN = 'Name taken by another file in this run';

    protected const bool VIDEO = false;
    private ?ExtractionPlacement $preparedPlacement = null;
    private ExtractionRunLedger $ledger;

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        protected readonly TaskRunOptions $taskOptions,
        private readonly ExtractionPlacementService $placement,
        private readonly TrackExtractionProcessor $processor,
    ) {
        parent::__construct($config, $logger, $resultHandler);
        $this->ledger = new ExtractionRunLedger();
    }

    /** @return Result<null> */
    #[\Override]
    public function prepareDiscovery(): Result
    {
        $this->preparedPlacement = null;
        $this->ledger = new ExtractionRunLedger();
        $destination = Cast::toString($this->taskOptions->get('destination_folder', self::DEFAULT_DESTINATION_FOLDER));
        $hidden = Cast::toBool($this->taskOptions->get('hidden_files', self::DEFAULT_HIDDEN_FILES));
        $prepared = $this->placement->prepare($destination, static::VIDEO, $hidden, $this->runOptions->isSkipHidden())->log($this->resultHandler, __METHOD__);
        if ($prepared->isFailure()) {
            return $prepared;
        }
        $this->preparedPlacement = $prepared->getValue();
        return Result::success();
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        if ($this->preparedPlacement === null) {
            return Result::invalidArgumentFailure('Extraction placement has not been prepared.', LogLevel::Error);
        }
        $request = new ExtractionRequest(
            static::VIDEO,
            $this->preparedPlacement,
            Cast::toBool($this->taskOptions->get('overwrite_existing', self::DEFAULT_OVERWRITE_EXISTING)),
            Cast::toBool($this->taskOptions->get('chapters', self::DEFAULT_CHAPTERS)),
            $this->taskOptions->getList('languages', static::DEFAULT_LANGUAGES),
            $this->taskOptions->getList('audio_codecs', self::DEFAULT_AUDIO_CODECS),
            Cast::toBool($this->taskOptions->get('commentary_tracks', self::DEFAULT_COMMENTARY_TRACKS)),
            TrackTaskOption::rule($this->taskOptions),
        );
        return $this->processor->process($taskRunFile, $request, $this->ledger, $this->runOptions->isDryRun(), self::extractionSkip(...));
    }

    /** The declared reason for a file the processor leaves without extracting from it. */
    public static function extractionSkip(ExtractionSkip $skip): TaskSkip
    {
        return match ($skip) {
            ExtractionSkip::NoMediaInfo      => TaskSkip::of(self::NO_MEDIAINFO),
            ExtractionSkip::NoStreams        => TaskSkip::of(self::NO_STREAMS),
            ExtractionSkip::TracksDiffer     => TaskSkip::of(self::TRACKS_DIFFER),
            ExtractionSkip::AlreadyExtracted => TaskSkip::of(self::ALREADY_EXTRACTED),
            ExtractionSkip::TakenInRun       => TaskSkip::of(self::TAKEN_IN_RUN),
        };
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->processor->cleanup($taskRunFile);
    }
}
