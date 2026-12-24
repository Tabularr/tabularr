<?php

declare(strict_types=1);

namespace App\Tasks\User\Metadata;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Artwork\ArtworkExporter;
use App\Library\Artwork\ArtworkExportOptions;
use App\Library\Artwork\ArtworkExportResult;
use App\Library\Files\TrashCopyRole;
use App\Library\Models\ArtworkKind;
use App\Library\Paths\TitlePathResolver;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MetadataProvider\SearchMatchHolds;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\SkipsSearchMatchedTitles;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\ScheduleOptionGuard;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\TaskOptionSchemaProvider;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskRunOptions;

/**
 * Saves title artwork once per title, season posters included, and reports by title: each title is
 * one row with the export's report, and each of its files carries the title's outcome.
 */
#[Task(
    key: 'bb911f39',
    label: 'Write Artwork Files',
    writesFiles: true,
    schedulable: Schedulable::Yes,
    triggerable : Triggerable::Yes,
    description: 'Posters and other artwork are saved as image files in each title folder, where Plex, Jellyfin, Emby, and Kodi read them. Plex reads them only when Local Media Assets is turned on in the library\'s settings in Plex.',
    icon: 'fa-file-image',
    category: 'metadata',
    defaults: self::DEFAULTS,
    optionsSchema: self::OPTIONS_SCHEMA,
    mutatesFiles: false,
    resultProfile: TaskResultProfile::Metadata,
    changeVerb: 'updated',
    reportUnit: ReportUnit::Title,
    takesFilesOut: true,
    removesFilesTitle: 'Puts the new image in place of the one in the folder, which goes to the trash. This happens only while ' . NameMark::OPEN . 'Existing Artwork Files' . NameMark::CLOSE . ' is set to ' . NameMark::OPEN . 'Replace' . NameMark::CLOSE . ' or ' . NameMark::OPEN . 'Replace When Different' . NameMark::CLOSE . '.',
    searchTerms: ['fanart', 'folder.jpg', 'cover'],
)]
final class ExportArtwork extends AbstractBatchProcessor implements TaskOptionSchemaProvider, ScheduleOptionGuard
{
    use SkipsSearchMatchedTitles;

    #[\Override]
    public static function scheduleOptionRefusal(array $options): ?string
    {
        return Cast::toString($options['existing_files'] ?? self::DEFAULT_EXISTING_FILES) === 'replace'
            ? NameMark::fromStars('*Write Artwork Files* cannot run on a schedule with *Existing Artwork Files* set to *Replace*, because each run writes every image again and moves the last copy to the trash. *Replace When Different* can run on a schedule.')
            : null;
    }

    #[SkipReason(when: 'The file sits outside every library, so it belongs to no title.', blocked: true)]
    private const string NOT_IN_TITLE = 'The file is not inside a resolved title';

    public const bool DEFAULT_EXPORT_POSTER = true;
    public const bool DEFAULT_EXPORT_FANART = false;
    public const bool DEFAULT_EXPORT_BANNER = false;
    public const bool DEFAULT_EXPORT_CLEARLOGO = false;
    public const bool DEFAULT_EXPORT_SQUARE_ART = false;
    public const bool DEFAULT_EXPORT_SEASON_POSTERS = false;
    public const string DEFAULT_ARTWORK_SOURCE = ArtworkExportOptions::AUTOMATIC;
    public const string DEFAULT_SAVE_LOCATION = 'title_folder';
    public const string DEFAULT_EXISTING_FILES = 'skip';
    public const string DEFAULT_POSTER_NAME = 'poster';
    public const string DEFAULT_ALBUM_COVER_NAME = 'cover';
    public const string DEFAULT_FANART_NAME = 'fanart';
    public const string DEFAULT_BANNER_NAME = 'banner';
    public const string DEFAULT_CLEARLOGO_NAME = 'clearlogo';
    public const string DEFAULT_SQUARE_ART_NAME = 'squareArt';
    public const string DEFAULT_SEASON_POSTER_NAME = 'Season{season:00}';

    public const array DEFAULTS = [
        'export_poster' => self::DEFAULT_EXPORT_POSTER,
        'export_fanart' => self::DEFAULT_EXPORT_FANART,
        'export_banner' => self::DEFAULT_EXPORT_BANNER,
        'export_clearlogo' => self::DEFAULT_EXPORT_CLEARLOGO,
        'export_square_art' => self::DEFAULT_EXPORT_SQUARE_ART,
        'export_season_posters' => self::DEFAULT_EXPORT_SEASON_POSTERS,
        'artwork_source' => self::DEFAULT_ARTWORK_SOURCE,
        'save_location' => self::DEFAULT_SAVE_LOCATION,
        'existing_files' => self::DEFAULT_EXISTING_FILES,
        'poster_name' => self::DEFAULT_POSTER_NAME,
        'album_cover_name' => self::DEFAULT_ALBUM_COVER_NAME,
        'fanart_name' => self::DEFAULT_FANART_NAME,
        'banner_name' => self::DEFAULT_BANNER_NAME,
        'clearlogo_name' => self::DEFAULT_CLEARLOGO_NAME,
        'square_art_name' => self::DEFAULT_SQUARE_ART_NAME,
        'season_poster_name' => self::DEFAULT_SEASON_POSTER_NAME,
    ];

    public const array OPTIONS_SCHEMA = [
        ['key' => 'export_poster', 'type' => 'checkbox', 'label' => 'Write Poster', 'description' => 'The title poster or album cover is saved.', 'heading' => 'Artwork'],
        ['key' => 'export_fanart', 'type' => 'checkbox', 'label' => 'Write Background', 'description' => 'The title background is saved.', 'heading' => 'Artwork'],
        ['key' => 'export_banner', 'type' => 'checkbox', 'label' => 'Write Banner', 'description' => 'The title banner is saved.', 'heading' => 'Artwork'],
        ['key' => 'export_clearlogo', 'type' => 'checkbox', 'label' => 'Write Clear Logo', 'description' => 'The clear logo is saved for movies and series.', 'heading' => 'Artwork'],
        ['key' => 'export_square_art', 'type' => 'checkbox', 'label' => 'Write Square Art', 'description' => 'Square art is saved for movies and series. Only Plex reads it.', 'heading' => 'Artwork'],
        ['key' => 'export_season_posters', 'type' => 'checkbox', 'label' => 'Write Season Posters', 'description' => 'Series season posters are saved inside their season folders using the Plex convention.', 'heading' => 'Artwork'],
        ['key' => 'artwork_source', 'type' => 'select', 'label' => 'Artwork Source', 'description' => 'Automatic takes each image from the first source that has it: media managers and media servers in the order of ' . NameMark::OPEN . 'Metadata Priority' . NameMark::CLOSE . ' on the ' . NameMark::OPEN . SettingsPath::Metadata->value . NameMark::CLOSE . ' page, then metadata providers, then, for an album, the cover embedded in its music files. A named source is the only one asked, with no fallback to another.', 'heading' => 'Source and Location', 'options' => [['value' => ArtworkExportOptions::AUTOMATIC, 'label' => 'Automatic']]],
        ['key' => 'save_location', 'type' => 'select', 'label' => 'Artwork Save Location', 'description' => 'Artwork is saved in the title folder or beside each movie video file. Series and albums always use the title folder.', 'heading' => 'Source and Location', 'options' => [['value' => 'title_folder', 'label' => 'Title Folder'], ['value' => 'beside_file', 'label' => 'Beside Video File']]],
        ['key' => 'existing_files', 'type' => 'select', 'label' => 'Existing Artwork Files', 'description' => 'Existing artwork is kept, replaced, or replaced only when its bytes differ. A replaced image goes to the trash. An album\'s existing cover may be named cover or folder.', 'heading' => 'Source and Location', 'options' => [['value' => 'skip', 'label' => 'Skip'], ['value' => 'replace', 'label' => 'Replace'], ['value' => 'different', 'label' => 'Replace When Different']]],
        ['key' => 'poster_name', 'type' => 'text', 'label' => 'Poster Filename', 'description' => 'The poster uses this base name without an extension.', 'heading' => 'File Names', 'folded' => true],
        ['key' => 'album_cover_name', 'type' => 'text', 'label' => 'Album Cover Filename', 'description' => 'The album cover uses this base name without an extension.', 'heading' => 'File Names', 'folded' => true],
        ['key' => 'fanart_name', 'type' => 'text', 'label' => 'Background Filename', 'description' => 'The background uses this base name without an extension.', 'heading' => 'File Names', 'folded' => true],
        ['key' => 'banner_name', 'type' => 'text', 'label' => 'Banner Filename', 'description' => 'The banner uses this base name without an extension.', 'heading' => 'File Names', 'folded' => true],
        ['key' => 'clearlogo_name', 'type' => 'text', 'label' => 'Clear Logo Filename', 'description' => 'The clear logo uses this base name without an extension.', 'heading' => 'File Names', 'folded' => true],
        ['key' => 'square_art_name', 'type' => 'text', 'label' => 'Square Art Filename', 'description' => 'Square art uses this base name without an extension.', 'heading' => 'File Names', 'folded' => true],
        ['key' => 'season_poster_name', 'type' => 'text', 'label' => 'Season Poster Filename', 'description' => 'Season posters use this base name with {season} or {season:00}. Specials always uses season-specials-poster.', 'heading' => 'File Names', 'folded' => true],
    ];

    private ?ArtworkExportResult $titleResult = null;

    /** Why the batch's title writes no image, when its only match is a search match. */
    private ?TaskSkip $held = null;
    private ?TaskRunFile $firstFile = null;

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly TitlePathResolver $titlePaths,
        private readonly ArtworkExporter $exporter,
        private readonly TaskRunOptions $taskOptions,
        private readonly SearchMatchHolds $searchMatchHolds,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * The options, with Artwork Source offering Automatic and every source an export may name. Each
     * named source carries the connection types it needs in `connections`, so Run Task offers only
     * the sources that are connected, while a schedule or a preset that names another still runs and
     * reports that the source has no image.
     *
     * @return list<array{key: string, type: string, label: string, description: string, heading: string, options?: list<array{value: string, label: string, connections?: list<string>}>, folded?: bool}>
     */
    #[\Override]
    public static function taskOptionsSchema(): array
    {
        $schema = self::OPTIONS_SCHEMA;
        foreach ($schema as &$field) {
            if ($field['key'] !== 'artwork_source') {
                continue;
            }
            $choices = [['value' => self::DEFAULT_ARTWORK_SOURCE, 'label' => 'Automatic']];
            foreach (ArtworkExportOptions::namedSources() as $source) {
                $choices[] = ['value' => $source['value'], 'label' => $source['label'], 'connections' => $source['types']];
            }
            $field['options'] = $choices;
        }
        return $schema;
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    /**
     * Validates text and select values before discovery.
     * @return Result<null>
     */
    #[\Override]
    public function prepareDiscovery(): Result
    {
        foreach (self::taskOptionsSchema() as $field) {
            $key = $field['key'];
            $value = Cast::toString($this->taskOptions->get($key, self::DEFAULTS[$key]));
            if ($field['type'] === 'text') {
                $valid = ArtworkExportOptions::validateName($field['label'], $value, $key === 'season_poster_name')->log($this->resultHandler, __METHOD__);
                if ($valid->isFailure()) {
                    return $valid;
                }
            }
            if ($field['type'] === 'select' && isset($field['options']) && !in_array($value, array_column($field['options'], 'value'), true)) {
                return Result::invalidArgumentFailure(LogText::name($field['label']) . ' has an unknown choice', LogLevel::Error);
            }
        }
        return Result::success();
    }

    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        $this->titleResult = null;
        $this->held = null;
        $this->firstFile = $batch->getTaskRunFiles()[0] ?? null;
        if ($this->firstFile === null) {
            return;
        }
        $titlePath = $this->titlePaths->getTitlePath($this->firstFile->getRealPath());
        if ($titlePath === '') {
            return;
        }
        $files = [];
        foreach ($batch->getTaskRunFiles() as $index => $file) {
            $files[$file->getMediaFileId() ?? -($index + 1)] = $file->getEffectivePath();
        }
        $this->held = $this->searchMatchSkip($this->searchMatchHolds, $this->exporter->titleIdOf($titlePath));
        if ($this->held !== null) {
            return;
        }
        $dryRun = $this->runOptions->isDryRun();
        $this->titleResult = $this->exporter->export($titlePath, $files, $this->exportOptions(), $dryRun);
    }

    /**
     * Each file of the title carries the export's outcome under its summary, and the title's row
     * carries the whole report. The first file holds the images the export wrote, so each image
     * is one output of the run. An unchanged file is still processed, which lets Skip processed
     * pass over a finished title.
     * @return Result<ProcessOutcome>
     */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        if ($this->held !== null) {
            return ItemResult::skipped($this->held);
        }
        $result = $this->titleResult;
        if ($result === null || $this->firstFile === null) {
            return ItemResult::skipped(TaskSkip::of(self::NOT_IN_TITLE));
        }
        $summary = match (true) {
            $result->failed => 'Could not write all the artwork',
            $result->written !== [] => 'Saved ' . CountFormatter::withNoun(count($result->written), 'artwork image', 'artwork images'),
            $result->wouldWrite => 'Would save artwork images',
            default => 'No artwork files changed',
        };
        $report = FileReport::summary($summary);
        foreach ($result->details as $detail) {
            $report = $report->withDetail(FileReportDetail::tags('', [['text' => $detail['text']]], FileReportTagTone::from($detail['action'])));
        }
        $first = $taskRunFile === $this->firstFile;
        if ($first) {
            $this->reportUnit($taskRunFile, $report);
        }
        $outcome = new ProcessOutcomeBuilder()->report($first ? $report : FileReport::summary($summary));
        if ($result->failed) {
            $outcome->markFailed();
        } elseif ($result->written !== []) {
            $outcome->markChanged();
        } elseif ($result->wouldWrite) {
            $outcome->markWouldChange();
        }
        if (!$first) {
            // The images are the first file's outputs, so another file of the title records them as
            // what changed for it, by name, which its own history shows.
            if (!$result->failed) {
                foreach ($result->written as $path) {
                    $outcome->recordMetadataChange(MetadataChangeFact::sidecarWritten(basename(PathNormalizer::toUnix($path))));
                }
            }

            return Result::successWithObject($outcome->build());
        }
        $titlePath = $this->titlePaths->getTitlePath($taskRunFile->getRealPath());
        // A file at title depth gives each companion a different title path when resolved alone.
        $kind = is_file(WindowsLongPath::forPhp($titlePath)) ? OutputKind::Add : OutputKind::AddIndependent;
        foreach ($result->written as $path) {
            $outcome->withOutput(new OutputFile($path, $kind));
        }
        // An image replaced at the same name went to the trash too, but its path now holds the
        // new image, whose row stays live, so the item records the copy.
        foreach ($result->trashed as $path => $trashPath) {
            if (in_array($path, $result->written, true)) {
                $taskRunFile->addTrashFile(TrashCopyRole::REPLACED, $trashPath, originalPath: $path);
            } else {
                $outcome->withOutput(new OutputFile($path, OutputKind::TrashConsumed, trashPath: $trashPath));
            }
        }
        return Result::successWithObject($outcome->build());
    }

    /** Reads this run's options without retaining them on the reused processor. */
    private function exportOptions(): ArtworkExportOptions
    {
        $kinds = [];
        $names = [];
        $keys = [ArtworkKind::Poster->value => 'poster', ArtworkKind::Fanart->value => 'fanart', ArtworkKind::Banner->value => 'banner', ArtworkKind::ClearLogo->value => 'clearlogo', ArtworkKind::SquareArt->value => 'square_art'];
        foreach (ArtworkKind::cases() as $kind) {
            $key = $keys[$kind->value];
            if (Cast::toBool($this->taskOptions->get('export_' . $key, self::DEFAULTS['export_' . $key]))) {
                $kinds[] = $kind;
            }
            $names[$kind->value] = Cast::toString($this->taskOptions->get($key . '_name', self::DEFAULTS[$key . '_name']));
        }
        return new ArtworkExportOptions(
            $kinds,
            Cast::toBool($this->taskOptions->get('export_season_posters', self::DEFAULT_EXPORT_SEASON_POSTERS)),
            Cast::toString($this->taskOptions->get('artwork_source', self::DEFAULT_ARTWORK_SOURCE)),
            Cast::toString($this->taskOptions->get('save_location', self::DEFAULT_SAVE_LOCATION)),
            Cast::toString($this->taskOptions->get('existing_files', self::DEFAULT_EXISTING_FILES)),
            $names,
            Cast::toString($this->taskOptions->get('album_cover_name', self::DEFAULT_ALBUM_COVER_NAME)),
            Cast::toString($this->taskOptions->get('season_poster_name', self::DEFAULT_SEASON_POSTER_NAME)),
        );
    }
}
