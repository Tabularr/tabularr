<?php

declare(strict_types=1);

namespace App\Tasks\User\Metadata;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Files\FolderListing;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\Library\Artwork\ArtworkSourceRepository;
use App\Library\Artwork\TitleArtworkResolver;
use App\Library\Files\TitleAudioFiles;
use App\Library\Models\ArtworkKind;
use App\MediaProcessing\MusicTags\CoverImagePreparer;
use App\MediaProcessing\MusicTags\EmbeddedPicture;
use App\MediaProcessing\MusicTags\MusicTagEdit;
use App\MediaProcessing\MusicTags\MusicTagFiles;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MetadataProvider\SearchMatchHolds;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\SkipsSearchMatchedTitles;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;

/**
 * Writes an album's cover into each of its music files as the front cover, so a player or a device
 * that reads no image file beside the music still shows it.
 *
 * The cover comes from the image in the album folder, such as cover.jpg or folder.jpg, which the
 * folder is read for when the task runs, or from the artwork sources as Write Artwork Files takes
 * an album cover, and last from the cover already embedded in another file of the album. A cover
 * larger than Largest Cover Size is scaled down to a JPEG by {@see CoverImagePreparer}. Each file
 * takes it in the form its format keeps a picture, see {@see MusicTagFiles}.
 *
 * Wait When Unsure holds a file whose cover it replaces with a smaller one that was not made smaller
 * by Largest Cover Size, because the cover the file had may be the better one.
 */
#[Task(
    key: '67054a09',
    label: 'Embed Cover Art in Music Files',
    writesFiles: true,
    schedulable: Schedulable::Yes,
    triggerable: Triggerable::Yes,
    description: 'The album\'s cover is written into each of its music files, so players and devices that read no image file beside the music still show it.',
    icon: 'fa-compact-disc',
    category: 'metadata',
    defaults: self::DEFAULTS,
    optionsSchema: self::OPTIONS_SCHEMA,
    mutatesFiles: true,
    leavesDiscTreesWhole: true,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'The output differs from the original only in its embedded cover, which comes from the source the options name, so ' . NameMark::OPEN . 'Run Again with Other Options' . NameMark::CLOSE . ' is the way to take another cover.',
    ]),
    toolsFor: [
        'A cover it scales down or converts to a JPEG' => [ExternalTool::Ffmpeg],
        'A cover it takes from another file of the album' => [ExternalTool::Ffmpeg],
    ],
    searchTerms: ['album art'],
)]
final class EmbedCoverArtInMusicFiles extends AbstractMusicTagTask
{
    use SkipsSearchMatchedTitles;

    #[SkipReason(when: '*Existing Covers* is *Skip*, and the file already holds a front cover, or a picture of no stated kind, which players show as the cover.')]
    private const string ALREADY_HAS_COVER = 'The file already has an embedded cover';

    #[SkipReason(when: 'The cover the file holds is the same image as the album\'s cover.')]
    private const string SAME_COVER = 'The file already has this cover';

    #[SkipReason(when: 'The file belongs to no album of a music library, so it has no album cover.')]
    private const string NOT_IN_ALBUM = 'The file belongs to no album';

    #[SkipReason(when: 'Neither the album folder nor the source *Cover Source* names holds a cover for the album.')]
    private const string NO_COVER = 'No cover was found for the album';

    #[SkipReason(when: 'A source that may hold the album\'s cover did not answer, so no other source stands in for it. The run can be started again once it answers.', blocked: true)]
    private const string SOURCE_SILENT = 'No cover was written, because {sources} did not answer';

    #[SkipReason(when: 'The album\'s cover could not be read or scaled down, as the report says.', blocked: true)]
    private const string COVER_UNREADABLE = 'The album\'s cover could not be used: {reason}';

    public const string SOURCE_FOLDER_FIRST = 'folder_first';
    public const string SOURCE_FOLDER = 'folder';
    public const string SOURCE_ARTWORK = 'artwork';
    public const string EXISTING_SKIP = 'skip';
    public const string EXISTING_REPLACE = 'replace';

    public const string DEFAULT_COVER_SOURCE = self::SOURCE_FOLDER_FIRST;
    public const string DEFAULT_EXISTING_COVERS = self::EXISTING_SKIP;
    public const int DEFAULT_LARGEST_SIDE = 1000;

    public const array DEFAULTS = [
        // A run on a folder never hands it the videos beside the music.
        'include_extensions' => ['@audio'],
        // A file's own tags say whether it has a cover, and Existing Covers decides.
        'skip_processed' => false,
        'cover_source' => self::DEFAULT_COVER_SOURCE,
        'existing_covers' => self::DEFAULT_EXISTING_COVERS,
        'largest_side' => self::DEFAULT_LARGEST_SIDE,
    ];

    public const array OPTIONS_SCHEMA = [
        [
            'key' => 'cover_source',
            'type' => 'select',
            'label' => 'Cover Source',
            'description' => NameMark::OPEN . 'Folder Image First' . NameMark::CLOSE . ' takes the image in the album folder, such as cover.jpg or folder.jpg, and otherwise the album cover from the artwork sources in the order of ' . NameMark::OPEN . 'Metadata Priority' . NameMark::CLOSE . ' on the ' . NameMark::OPEN . SettingsPath::Metadata->value . NameMark::CLOSE . ' page, and then the cover embedded in another file of the album.',
            'options' => [
                ['value' => self::SOURCE_FOLDER_FIRST, 'label' => 'Folder Image First'],
                ['value' => self::SOURCE_FOLDER, 'label' => 'Folder Image Only'],
                ['value' => self::SOURCE_ARTWORK, 'label' => 'Artwork Sources Only'],
            ],
        ],
        [
            'key' => 'existing_covers',
            'type' => 'select',
            'label' => 'Existing Covers',
            'description' => 'A file that already has a cover is skipped, or its cover is replaced. Other pictures in the file, such as a back cover, stay.',
            'options' => [
                ['value' => self::EXISTING_SKIP, 'label' => 'Skip'],
                ['value' => self::EXISTING_REPLACE, 'label' => 'Replace'],
            ],
        ],
        [
            'key' => 'largest_side',
            'type' => 'number',
            'label' => 'Largest Cover Size',
            'description' => 'A larger cover is scaled down to this many pixels on its longer side and saved as a JPEG, so each file stays small. 0 embeds the cover at its own size.',
            'min' => 0,
            'max' => 10000,
            'unit' => 'px',
            'zero_label' => 'Original Size',
        ],
    ];

    /**
     * @var array<int, array{picture: EmbeddedPicture, source: string}|TaskSkip> The cover of each
     *      album of this batch, by title, or why it has none.
     */
    private array $covers = [];

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        MusicTagFiles $musicTags,
        OutputTempPathProvider $outputTempPaths,
        FileInstaller $fileInstaller,
        private readonly TitleAudioFiles $titleAudioFiles,
        private readonly TitleArtworkResolver $artwork,
        private readonly CoverImagePreparer $preparer,
        private readonly SearchMatchHolds $searchMatchHolds,
        private readonly ByteFormatter $bytes,
        private readonly TaskRunOptions $taskOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler, $musicTags, $outputTempPaths, $fileInstaller);
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        // The processor outlives the run, so no cover found for one batch is kept for the next.
        $this->covers = [];
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $tags = $this->musicTagsOf($taskRunFile);
        if ($tags instanceof TaskSkip) {
            return ItemResult::skipped($tags);
        }
        if ($tags->isFailure()) {
            return Result::parsingFailure('Could not read the file\'s tags')->withCause($tags);
        }
        ['format' => $format, 'contents' => $contents] = $tags->getValue();
        $replace = Cast::toString($this->taskOptions->get('existing_covers', self::DEFAULT_EXISTING_COVERS), self::DEFAULT_EXISTING_COVERS) === self::EXISTING_REPLACE;
        $existing = $contents->covers();
        if ($existing !== [] && !$replace) {
            return ItemResult::unchanged(TaskSkip::of(self::ALREADY_HAS_COVER));
        }
        $cover = $this->albumCover($taskRunFile);
        if ($cover instanceof TaskSkip) {
            return ItemResult::skipped($cover);
        }
        if ($cover instanceof Result) {
            return Result::databaseFailure('Could not read the album of the file')->withCause($cover);
        }
        $picture = $cover['picture'];
        foreach ($existing as $held) {
            if ($held->bytes === $picture->bytes && count($existing) === 1) {
                return ItemResult::unchanged(TaskSkip::of(self::SAME_COVER));
            }
        }
        $dryRun = $this->runOptions->isDryRun();
        $report = $this->report($picture, $cover['source'], $existing, $dryRun);
        if ($dryRun) {
            return Result::successWithObject(new ProcessOutcomeBuilder()->markWouldChange()->report($report)->build());
        }
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $written = $this->writeInPlaceOf($taskRunFile, $format, new MusicTagEdit([], [], $picture), $this->unsure($picture, $existing), 'the file with the new cover waits');
        if ($written->isFailure()) {
            return Result::fileSystemFailure('Could not embed the cover')->withCause($written);
        }
        $review = $written->getValue();
        $outcome = new ProcessOutcomeBuilder()
            ->markChanged()
            ->markNeedsUpdate()
            ->report(is_string($review) ? $report->withDetail(FileReportDetail::text($review)) : $report)
            ->build();

        return Result::successWithObject(is_string($review) ? $outcome->needingALook($review) : $outcome);
    }

    /**
     * The album's cover ready to embed, with the name of where it came from, a skip that says why
     * the album has none, or a failure when the album could not be read. Each album is looked for
     * once in a batch.
     *
     * @return array{picture: EmbeddedPicture, source: string}|TaskSkip|Result<never>
     */
    private function albumCover(TaskRunFile $taskRunFile): array|TaskSkip|Result
    {
        $fileId = $taskRunFile->getMediaFileId();
        if ($fileId === null) {
            return TaskSkip::of(self::NOT_IN_ALBUM);
        }
        $read = $this->titleAudioFiles->ofFile($fileId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::databaseFailure('Could not read the files of the album')->withCause($read);
        }
        $album = $read->getValue();
        if ($album['titleId'] === 0 || $album['kind'] !== MediaKind::Music) {
            return TaskSkip::of(self::NOT_IN_ALBUM);
        }
        $this->covers[$album['titleId']] ??= $this->findCover($album['titleId'], $album['titlePath'], dirname($taskRunFile->getEffectivePath()));

        return $this->covers[$album['titleId']];
    }

    /**
     * The album's cover from the place Cover Source names first, scaled to Largest Cover Size.
     *
     * @return array{picture: EmbeddedPicture, source: string}|TaskSkip
     */
    private function findCover(int $titleId, string $titlePath, string $fileFolder): array|TaskSkip
    {
        $source = Cast::toString($this->taskOptions->get('cover_source', self::DEFAULT_COVER_SOURCE), self::DEFAULT_COVER_SOURCE);
        $found = null;
        if ($source !== self::SOURCE_ARTWORK) {
            $found = $this->folderImage($titlePath, $fileFolder);
        }
        if ($found === null && $source !== self::SOURCE_FOLDER) {
            $held = $this->searchMatchSkip($this->searchMatchHolds, $titleId);
            if ($held !== null) {
                return $held;
            }
            $diagnostics = new ArtworkFetchDiagnostics();
            $resolved = $this->artwork->resolve($titleId, ArtworkKind::Poster, true, null, $diagnostics)
                ?? ($diagnostics->errors === [] ? $this->artwork->resolveFromProvidersForFiles($titleId, ArtworkKind::Poster, $diagnostics, true) : null);
            if ($resolved === null && $diagnostics->errors !== []) {
                return TaskSkip::of(self::SOURCE_SILENT, sources: ListWords::joined($diagnostics->sources === [] ? ['a source'] : $diagnostics->sources));
            }
            if ($resolved !== null) {
                $found = ['bytes' => $resolved->image->body, 'source' => $resolved->sourceName];
            }
        }
        if ($found === null && $source === self::SOURCE_FOLDER_FIRST) {
            $resolved = $this->artwork->resolveFromFolder($titleId);
            if ($resolved !== null) {
                $found = ['bytes' => $resolved->image->body, 'source' => $resolved->sourceName];
            }
        }
        if ($found === null) {
            return TaskSkip::of(self::NO_COVER);
        }
        $largest = max(0, Cast::toInt($this->taskOptions->get('largest_side', self::DEFAULT_LARGEST_SIDE), self::DEFAULT_LARGEST_SIDE));
        $prepared = $this->preparer->prepare($found['bytes'], $largest)->log($this->resultHandler, __METHOD__);
        if ($prepared->isFailure()) {
            return TaskSkip::of(self::COVER_UNREADABLE, reason: $prepared->getMessage());
        }

        return ['picture' => $prepared->getValue(), 'source' => $found['source']];
    }

    /**
     * The cover image in the album folder, or else in the folder of the file, as the folder holds it
     * now: the first of the names {@see ArtworkSourceRepository::FOLDER_COVER_NAMES} gives, matched
     * without case, and no larger than an artwork image Tabularr reads.
     *
     * @return array{bytes: string, source: string}|null
     */
    private function folderImage(string $titlePath, string $fileFolder): ?array
    {
        foreach (array_unique([$titlePath, $fileFolder]) as $folder) {
            if ($folder === '') {
                continue;
            }
            $names = @FolderListing::scan(WindowsLongPath::forPhp($folder));
            $byName = [];
            foreach ($names === false ? [] : $names as $name) {
                $byName[strtolower($name)] ??= $name;
            }
            foreach (ArtworkSourceRepository::FOLDER_COVER_NAMES as $wanted) {
                if (!isset($byName[$wanted])) {
                    continue;
                }
                $path = PathNormalizer::join($folder, $byName[$wanted]);
                $size = @filesize(WindowsLongPath::forPhp($path));
                $bytes = $size === false || $size > SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES ? false : @file_get_contents(WindowsLongPath::forPhp($path));
                if (is_string($bytes) && $bytes !== '') {
                    return ['bytes' => $bytes, 'source' => $byName[$wanted]];
                }
            }
        }

        return null;
    }

    /**
     * What makes the new cover doubtful, as a clause for Wait When Unsure, or null: a cover it
     * replaces that is larger than the new one, when Largest Cover Size did not make the new one
     * smaller.
     *
     * @param list<EmbeddedPicture> $existing
     */
    private function unsure(EmbeddedPicture $picture, array $existing): ?string
    {
        $new = @getimagesizefromstring($picture->bytes);
        if ($new === false) {
            return null;
        }
        $largest = max(0, Cast::toInt($this->taskOptions->get('largest_side', self::DEFAULT_LARGEST_SIDE), self::DEFAULT_LARGEST_SIDE));
        if ($largest > 0 && max($new[0], $new[1]) >= $largest) {
            return null;
        }
        foreach ($existing as $held) {
            $old = @getimagesizefromstring($held->bytes);
            if ($old !== false && $old[0] * $old[1] > $new[0] * $new[1]) {
                return 'the cover it replaces, ' . $old[0] . ' × ' . $old[1] . ', is larger than the new one, ' . $new[0] . ' × ' . $new[1];
            }
        }

        return null;
    }

    /**
     * The file's report: the cover embedded, where it came from, its size, and the cover it replaced.
     *
     * @param list<EmbeddedPicture> $existing
     */
    private function report(EmbeddedPicture $picture, string $source, array $existing, bool $dryRun): FileReport
    {
        $size = @getimagesizefromstring($picture->bytes);
        $dimensions = $size === false ? '' : ', ' . $size[0] . ' × ' . $size[1];
        $verb = $existing === [] ? ($dryRun ? 'Would embed' : 'Embedded') : ($dryRun ? 'Would replace the embedded cover with' : 'Replaced the embedded cover with');
        $summary = $verb . ' the album cover from ' . $source;

        return FileReport::summary($summary)->withDetail(FileReportDetail::tags(
            $dryRun ? 'Would embed' : 'Embedded',
            [['text' => ($picture->mime === 'image/png' ? 'PNG' : 'JPEG') . $dimensions . ', ' . $this->bytes->format(strlen($picture->bytes)), 'title' => 'From ' . $source]],
            $existing === [] ? FileReportTagTone::Added : FileReportTagTone::Changed,
        ));
    }
}
