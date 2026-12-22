<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Config;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\FileTransfer;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\SidecarFiles;
use App\MediaInfo\AudioCodecFamily;
use App\MediaInfo\DetailedMediaInfoField;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaInfo\MainVideoStream;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\ServarrQuality;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaInfo\VideoResolution;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaManager\Models\RenamedFileQuality;
use App\MediaManager\RenamedFileQualities;
use App\MediaProcessing\Metadata\Analyzers\MediaInfoAnalyzer;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\CarriesSidecarsInterface;
use App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface;
use App\Tasks\Batch\Contracts\UsesDetailedMediaInfoInterface;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\ShortenedNameReport;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\LongNamesTaskOption;
use App\Tasks\Execution\TaskRunOptions;

#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key          : 'fa5b0d84',
    label        : 'Rename from MediaInfo',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    renamesOnly  : true,
    description  : 'The codec, resolution, audio, and language tags in filenames are updated to match MediaInfo.',
    changeVerb   : 'renamed',
    icon         : 'fa-pen-ruler',
    category     : 'rename',
    defaults     : [
        'skip_processed'         => false,
        // Its tags are a video's tags, so a run on a folder never hands it the music beside the videos.
        'include_extensions'     => ['@video'],
        'language_tag_folders'   => self::DEFAULT_LANGUAGE_TAG_FOLDERS,
        'language_tag_exclusions' => self::DEFAULT_LANGUAGE_TAG_EXCLUSIONS,
        'untagged_language'      => self::DEFAULT_UNTAGGED_LANGUAGE,
        'update_codec_tag'       => self::DEFAULT_UPDATE_TAG,
        'update_resolution_tag'  => self::DEFAULT_UPDATE_TAG,
        'update_audio_tag'       => self::DEFAULT_UPDATE_TAG,
        'hevc_label'             => self::DEFAULT_HEVC_LABEL,
        'audio_tag_track'        => self::DEFAULT_AUDIO_TAG_TRACK,
        LongNamesTaskOption::KEY => LongNamesTaskOption::APP_SETTING,
    ],
    optionsSchema: [
        [
            'key'         => 'language_tag_folders',
            'type'        => 'tag-input',
            'label'       => 'Language-Tag Folders',
            'description' => 'Only files under a folder matching one of these whole path segments, in any letter case and at any depth, get an audio-language tag such as [JA+EN] in the filename. Empty means never add language tags.',
        ],
        [
            'key'         => 'language_tag_exclusions',
            'type'        => 'tag-input',
            'label'       => 'Folders Without Language Tags',
            'description' => 'A file under one of these folders never gets a language tag, even inside a language-tag folder above. Matched the same way.',
        ],
        [
            'key'         => 'untagged_language',
            'type'        => 'text',
            'label'       => 'Language Left Untagged',
            'description' => 'A file whose only audio uses this language code gets no language tag. Leave empty to tag every file, including single-language ones.',
        ],
        ['key' => 'update_codec_tag', 'type' => 'checkbox', 'label' => 'Update Video Codec Tag',
            'description' => 'The name of an HEVC file gets the text set in HEVC Filename Label. While that option is empty, a bracketed codec that names another codec, such as [x264], becomes [HEVC], and nothing is added to a name without one.', 'heading' => 'Tags to Update'],
        ['key' => 'update_resolution_tag', 'type' => 'checkbox', 'label' => 'Update Resolution Tag',
            'description' => 'A resolution in the name, such as 720p, is replaced with the one MediaInfo reports, and a quality such as [HDTV-720p] with the quality Sonarr or Radarr gives that source at the size MediaInfo reports, such as [SDTV] for a picture under 720 lines. Both stay as they are while Allow Changing File Qualities is off in the Sonarr or Radarr connection that holds the file.', 'heading' => 'Tags to Update'],
        ['key' => 'update_audio_tag', 'type' => 'checkbox', 'label' => 'Update Audio Tag',
            'description' => 'An audio tag in the name, such as [AAC 2.0], is replaced with the codec and channels MediaInfo reports.', 'heading' => 'Tags to Update'],
        [
            'key'         => 'hevc_label',
            'type'        => 'text',
            'label'       => 'HEVC Filename Label',
            'description' => 'Text that marks an HEVC file in its name, such as x265. It replaces a bracketed codec such as [x264], or goes after the bit depth such as [10bit]. Leave it empty to add nothing, and a bracketed codec that names another codec then becomes [HEVC].',
            'heading'     => 'Tags to Update',
            'depends_on'  => 'update_codec_tag',
        ],
        [
            'key'         => 'audio_tag_track',
            'type'        => 'select',
            'label'       => 'Track for Audio Tag',
            'description' => 'The audio tag describes this track. Default track falls back to the first when no track is flagged default.',
            'options'     => [
                ['value' => self::AUDIO_TRACK_DEFAULT, 'label' => 'Default Track'],
                ['value' => self::AUDIO_TRACK_FIRST, 'label' => 'First Track'],
            ],
            'heading'     => 'Tags to Update',
            'depends_on'  => 'update_audio_tag',
        ],
        LongNamesTaskOption::FIELD,
    ],
    mutatesFiles : true,
    offersUndo   : true,
    leavesDiscTreesWhole: true,
    toolsFor: [
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
)]
class RenameFromMediaInfo extends AbstractBatchProcessor implements CarriesSidecarsInterface, UsesDetailedMediaInfoInterface, RecordsMovesForUndoInterface
{
    /**
     * The audio tag names a track's codec, which a fast read gives as DTS for DTS-HD Master
     * Audio and as TrueHD for TrueHD with Atmos, so a file with such a track is renamed only
     * once its Detailed MediaInfo is read. A run with Update Audio Tag off needs nothing.
     */
    #[\Override]
    public function detailedMediaInfoNeed(TaskRunFile $taskRunFile): DetailedMediaInfoNeed
    {
        return $this->optionEnabled('update_audio_tag')
            ? DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat)
            : DetailedMediaInfoNeed::none();
    }

    #[\Override]
    public static function detailedMediaInfoLabelTitle(): string
    {
        return NameMark::fromStars("Waits for a file's *Detailed MediaInfo* before it renames the file while *Update Audio Tag* is on, because a fast read can give DTS for a DTS-HD Master Audio track and TrueHD for a TrueHD track with Atmos.");
    }

    #[SkipReason(when: 'The name already carries the resolution, codec, and audio language tags the file\'s MediaInfo gives, as the options ask for them.')]
    private const string ALREADY_MATCHES = 'The name already matches MediaInfo';

    #[SkipReason(when: 'Only the quality in the name would change, and *Allow Changing File Qualities* is off in the Sonarr or Radarr connection that holds the file, which the reason names. The quality that stays, and where to turn the permission on, follow the reason.')]
    private const string QUALITY_KEPT = 'The name keeps the quality {connection} holds';

    #[SkipReason(when: 'Only the quality in the name would change, *Allow Changing File Qualities* is off in the Sonarr or Radarr connection that holds the file, which the reason names, and that Sonarr or Radarr holds another quality than the name carries. The quality it holds, and where to turn the permission on, follow the reason.')]
    private const string QUALITY_KEPT_OWN = 'The name keeps its own quality, not the one {connection} holds';

    #[SkipReason(when: 'The new name is longer than the folder allows, and *Long Name Handling* is set to refuse it or its title cannot be cut short enough. The limit follows the reason.', blocked: true)]
    private const string TOO_LONG = 'The new name is too long';

    #[SkipReason(when: 'The new name is longer than the folder allows, and once shortened it is the name the file already has.')]
    private const string ALREADY_SHORTENED = 'The file already has the shortened new name';

    /**
     * No folder, because a library's own folder names decide where a language is worth naming.
     *
     * @var list<string>
     */
    public const array DEFAULT_LANGUAGE_TAG_FOLDERS = [];

    /** @var list<string> */
    public const array DEFAULT_LANGUAGE_TAG_EXCLUSIONS = ['Specials'];

    /** English is the assumed default, so naming it says nothing. */
    public const string DEFAULT_UNTAGGED_LANGUAGE = 'en';

    public const bool DEFAULT_UPDATE_TAG = true;

    /** Empty, so no HEVC label is added until a person sets one, because a label such as x265 is a habit of some libraries, not of most. */
    public const string DEFAULT_HEVC_LABEL = '';

    /** The tag a wrong codec tag of an HEVC file becomes while HEVC Filename Label is empty. */
    private const string EMPTY_LABEL_HEVC_TAG = 'HEVC';

    public const string AUDIO_TRACK_DEFAULT = 'default';
    public const string AUDIO_TRACK_FIRST = 'first';
    public const string DEFAULT_AUDIO_TAG_TRACK = self::AUDIO_TRACK_DEFAULT;

    public function __construct(
        Config            $config,
        LoggerInterface   $logger,
        ResultHandler     $resultHandler,
        private readonly MediaInfoService  $mediainfoService,
        private readonly MediaInfoAnalyzer $mediaInfoAnalyzer,
        private readonly SidecarFiles            $sidecarFiles,
        private readonly LanguageUtils           $languageUtils,
        private readonly TaskRunOptions          $taskRunOptions,
        private readonly VersionTagEditor        $versionTagEditor,
        private readonly VersionTagStyleFactory  $versionTagStyleFactory,
        private readonly FileTransfer $fileTransfer,
        private readonly RenamedNameFitter $renamedNameFitter,
        private readonly AudioLanguageTag $audioLanguageTag,
        private readonly RenamedFileQualities $renamedFileQualities,
        private readonly KeptFileRecords $fileRecords,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * The folder names in lower case, each once, which the path's lowered segments are matched
     * against.
     *
     * @param list<string> $default
     * @return list<string>
     */
    private function folderList(string $key, array $default): array
    {
        $value = $this->taskRunOptions->get($key, $default);
        if (!is_array($value)) {
            // A CLI `--option language_tag_folders=ANIME,ANIME-DUB` arrives as a string.
            $value = explode(',', Cast::toString($value));
        }

        $folders = [];
        foreach ($value as $folder) {
            $folder = mb_strtolower(trim(Cast::toString($folder)));
            if ($folder !== '' && !in_array($folder, $folders, true)) {
                $folders[] = $folder;
            }
        }

        // This deliberately avoids getStringList(). Clearing the list means never tag, which
        // is a real answer here, and getStringList() would give the defaults back.
        return $folders;
    }

    /** Whether one of the tag switches is on. Every tag is updated by default. */
    private function optionEnabled(string $key): bool
    {
        return Cast::toBool($this->taskRunOptions->get($key, self::DEFAULT_UPDATE_TAG), self::DEFAULT_UPDATE_TAG);
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @return Result<ProcessOutcome>
     */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $mediainfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($mediainfoResult);
        }
        $data = $mediainfoResult->getValue();
        $new_file = $taskRunFile->getRealPath();
        $filename = pathinfo($taskRunFile->getRealPath(), PATHINFO_FILENAME); // Work without extension
        $extension = $taskRunFile->getExtension();
        // What each rule below wrote into the name, for the report.
        /** @var list<array{text: string, title?: string}> $changes */
        $changes = [];
        // Why the quality in the name stays while Sonarr or Radarr may not change it, or null when it follows MediaInfo.
        $qualityKept = null;

        // Decide whether to handle audio languages, which by default no folder asks for.
        $normalized_path = PathNormalizer::toUnix($taskRunFile->getRealPath());
        // Folder names match in any letter case, so ANIME matches a folder named Anime.
        $path_parts = array_map(mb_strtolower(...), explode('/', $normalized_path));
        $should_handle_languages
            = array_intersect($this->folderList('language_tag_folders', self::DEFAULT_LANGUAGE_TAG_FOLDERS), $path_parts) !== []
            && array_intersect($this->folderList('language_tag_exclusions', self::DEFAULT_LANGUAGE_TAG_EXCLUSIONS), $path_parts) === [];

        $video_format = $this->mediaInfoAnalyzer->getVideoFormat($data);
        if ($video_format === null) {
            return Result::runtimeFailure('Could not read the video format');
        }
        $hevcLabel = trim(Cast::toString($this->taskRunOptions->get('hevc_label', self::DEFAULT_HEVC_LABEL), self::DEFAULT_HEVC_LABEL));
        // An empty label adds nothing, and every name holds the empty text, so a file that is not
        // HEVC is never reported as carrying it. An HEVC file's bracketed tag that names another
        // codec is still wrong, so it becomes [HEVC], and a tag that names HEVC stays.
        if ($this->optionEnabled('update_codec_tag') && $hevcLabel === '' && $video_format === 'hevc') {
            $relabeled = preg_replace('/\[(?:x264|h264|xvid|avc|vc1|mpeg2|divx|av1|mpeg|vp9)]/i', '[' . self::EMPTY_LABEL_HEVC_TAG . ']', $filename, 1, $wrongTags) ?? $filename;
            if ($wrongTags > 0) {
                $filename = $relabeled;
                $new_file = $taskRunFile->getDirName() . '/' . $filename . '.' . $extension;
                $changes[] = ['text' => 'Video codec ' . self::EMPTY_LABEL_HEVC_TAG, 'title' => 'MediaInfo reports HEVC'];
            }
        }
        $updateCodec = $this->optionEnabled('update_codec_tag') && $hevcLabel !== '';
        if ($updateCodec && $video_format === 'hevc' && !str_contains($filename, $hevcLabel)) {
            $words = ['x264', 'h264', 'xvid', 'x265', 'h265', 'avc', 'hevc', 'vc1', 'mpeg2', 'divx', 'av1', 'mpeg', 'vp9'];
            foreach ($words as $word) {
                if (preg_match('/\[' . preg_quote($word, '/') . ']/i', $filename)) {
                    $filename = preg_replace('/\[' . preg_quote($word, '/') . ']/i', '[' . $hevcLabel . ']', $filename) ?? $filename;
                    $new_file = $taskRunFile->getDirName() . '/' . $filename . '.' . $extension;
                    $changes[] = ['text' => 'Video codec ' . $hevcLabel, 'title' => 'MediaInfo reports HEVC'];
                    break;
                }
            }

            // No video format was found.
            if ($new_file === $taskRunFile->getRealPath()) {
                $this->logger->verbose(['File is HEVC, but no video format in the filename. Adding "[' . $hevcLabel . ']"...']);
                if (preg_match('/\[\d+bit]/i', $filename)) {
                    $filename = preg_replace('/(\[\d+bit])/i', '$1[' . addcslashes($hevcLabel, '\\$') . ']', $filename) ?? $filename;
                    $new_file = $taskRunFile->getDirName() . '/' . $filename . '.' . $extension;
                    $changes[] = ['text' => 'Video codec ' . $hevcLabel, 'title' => 'MediaInfo reports HEVC'];
                } else {
                    $this->logger->warning(['File does not have bit depth in the filename.']);
                }
            }
        } elseif ($updateCodec && $video_format !== 'hevc' && str_contains($filename, $hevcLabel)) {
            $this->logger->error(['File is not HEVC, but has ' . $hevcLabel . ' in the filename.']);
        }

        if ($this->optionEnabled('update_resolution_tag')) {
            $stream = MainVideoStream::of($data);
            if ($stream === null) {
                return Result::runtimeFailure('MediaInfo gives the video no width or height, so the resolution is unknown');
            }
            $retagged = $this->withResolutionTags($taskRunFile, $filename, $stream, $changes, $qualityKept);
            if ($retagged !== $filename) {
                $filename = $retagged;
                $new_file = $taskRunFile->getDirName() . '/' . $filename . '.' . $extension;
            }
        }

        $audio_info = $this->optionEnabled('update_audio_tag') ? $this->getAudioInfo($data) : '';
        if ($audio_info && !str_contains($filename, $audio_info)) {
            $audio_replaced = false;
            foreach (AudioLanguageTag::AUDIO_TAG_PATTERNS as $pattern) {
                if (preg_match($pattern, $filename)) {
                    $filename = preg_replace($pattern, $audio_info, $filename) ?? $filename;
                    $new_file = $taskRunFile->getDirName() . '/' . $filename . '.' . $extension;
                    $changes[] = ['text' => 'Audio ' . trim($audio_info, '[]')];
                    $audio_replaced = true;
                    break;
                }
            }
        }

        // The audio-language tag applies to the language-tag folders alone.
        if ($should_handle_languages) {
            $current_filename = pathinfo($new_file, PATHINFO_FILENAME);
            $new_lang_tag = $this->formatAudioLanguagesTag($this->mediaInfoAnalyzer->getAudioLanguages($data));

            if ($new_lang_tag !== ($this->audioLanguageTag->current($current_filename) ?? '')) {
                $new_filename_part = $this->audioLanguageTag->write($current_filename, $new_lang_tag);
                $filename = $new_filename_part;
                $new_file = $taskRunFile->getDirName() . '/' . $new_filename_part . '.' . $extension;
                if ($new_filename_part !== $current_filename) {
                    $changes[] = $new_lang_tag !== '' && str_contains($new_filename_part, $new_lang_tag)
                        ? ['text' => 'Audio languages ' . trim($new_lang_tag, '[]')]
                        : ['text' => 'Audio language tag removed'];
                }
            }
        }

        if ($new_file === $taskRunFile->getRealPath()) {
            return ItemResult::unchanged($qualityKept === null ? TaskSkip::of(self::ALREADY_MATCHES) : self::qualityKeptSkip($qualityKept));
        }

        $beforeVersionTag = $new_file;
        $new_file = $this->versionTagEditor->normalizeExistingTag(
            $new_file,
            $this->versionTagStyleFactory->fromConfig($new_file),
        );
        $versionTagNormalized = $new_file !== $beforeVersionTag;
        $override = LongNamesTaskOption::override($this->taskRunOptions);
        $requestedName = basename($new_file);
        $fitted = $this->renamedNameFitter->fit($taskRunFile->getRealPath(), $new_file, true, $override)->log($this->resultHandler, __METHOD__);
        if ($fitted->isFailure()) {
            return ItemResult::skipped(TaskSkip::of(self::TOO_LONG)->withDetail(FileReportDetail::text($fitted->getMessage())), 'Skipped: ' . $fitted->getMessage());
        }
        $new_file = $fitted->getValue();
        if ($new_file === $taskRunFile->getRealPath()) {
            return ItemResult::unchanged(TaskSkip::of(self::ALREADY_SHORTENED));
        }
        $report = ShortenedNameReport::withShortened(
            $this->renamedReport($changes, $versionTagNormalized, basename($new_file)),
            $requestedName,
            basename($new_file),
            $override,
        );

        // A name keeps its quality only while the permission is off, so there is nothing to set.
        $quality = $qualityKept === null ? $this->qualityPlan($taskRunFile, basename($new_file)) : null;
        if ($qualityKept !== null) {
            $report = $report->withDetail(FileReportDetail::text((string) $qualityKept->refusal));
        }

        if ($this->runOptions->isDryRun()) {
            if ($quality !== null) {
                $report = $report->withDetail(FileReportDetail::text($this->qualityText($quality, null)));
            }
            $this->logger->verbose('');
            $this->logger->echo('Old Name: ' . LogText::path($taskRunFile->getRealPath()));
            $this->logger->echo('New Name: ' . LogText::path($new_file));
            $sidecars = $this->sidecarFiles->wouldRenameWith($taskRunFile->getRealPath(), $new_file, $override)->log($this->resultHandler, __METHOD__);

            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()->report(RenameReport::withSidecars($report, $sidecars->isSuccess() ? $sidecars->getValue() : []))->build(),
                'Dry run: the file would be renamed from MediaInfo.',
                LogLevel::Verbose,
            );
        }

        // The rename happens from here, so the file is claimed now rather than during the
        // checks above.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        // Written down before the video moves, so a run stopped in between leaves the sidecars
        // for the next run to move rather than at a name no video has.
        $owed = $this->sidecarFiles->writeDown($taskRunFile->getRealPath(), $new_file, $override)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            return Result::fileSystemFailure('Could not rename the file')->withCause($owed);
        }
        // The moves for Undo, the sidecars' with them, and what the media manager records for the file,
        // so it has it again under the new name.
        $noted = $this->writeMovesForUndo([$taskRunFile->getRealPath() => $new_file], $this->sidecarFiles->movesWrittenDown($owed->getValue()))->log($this->resultHandler, __METHOD__);
        $kept = $noted->isFailure() ? $noted : $this->fileRecords->keep([$taskRunFile->getRealPath() => $new_file], RenamedFilePlace::Named)->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            $this->sidecarFiles->settle($owed->getValue());

            return Result::fileSystemFailure('Could not rename the file')->withCause($kept);
        }
        try {
            $renamed = $this->fileTransfer->rename($taskRunFile->getRealPath(), $new_file)
                ->log($this->resultHandler, __METHOD__);
            if ($renamed->isFailure()) {
                $this->sidecarFiles->settle($owed->getValue());

                return Result::fileSystemFailure('Could not rename the file')->withCause($renamed);
            }

            $this->logger->verbose('The file is renamed.');
            $this->logger->info('Old Name: ' . LogText::path($taskRunFile->getRealPath()));
            $this->logger->info('New Name: ' . LogText::path($new_file));

            $sidecars = $this->sidecarFiles->renameWith($taskRunFile->getRealPath(), $new_file, $override)->log($this->resultHandler, __METHOD__);
            $this->sidecarFiles->followed($owed->getValue());
            $moved = $sidecars->isSuccess() ? $sidecars->getValue() : [];
            if ($quality !== null) {
                $set = $quality->settable() ? $this->renamedFileQualities->set($quality)->log($this->resultHandler, __METHOD__) : null;
                $report = $report->withDetail(FileReportDetail::text($this->qualityText($quality, $set)));
            }

            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markChanged()
                    ->markNeedsUpdate()
                    ->withOutputs([
                        new OutputFile($new_file, OutputKind::Move),
                        ...OutputFile::movedSidecars($moved),
                    ])
                    ->report(RenameReport::withSidecars($report, $moved))
                    ->build(),
            );
        } finally {
            // A step that threw leaves no row under this worker, which may go on to other jobs.
            $this->sidecarFiles->release($owed->getValue());
        }
    }

    /**
     * `$filename` with its quality name and its bare resolution tag made to match the main video
     * stream, each change added to `$changes`. The quality name, such as `[HDTV-576p]`, takes the
     * quality Sonarr or Radarr gives its source at the stream's size by {@see ServarrQuality}, the
     * list of the media manager that holds the file or of the one its library's kind belongs to,
     * because they read that name back. A bare tag, such as `576p`, takes the stream's resolution
     * as {@see VideoResolution} names it. A resolution inside a quality name is no bare tag.
     *
     * While the Sonarr or Radarr that holds the file does not allow changing file qualities,
     * neither changes, because the media manager reads the quality from the file name when it
     * reads the renamed file again, from a quality name or from a bare resolution tag, so a new
     * name would change the quality the permission keeps. `$kept` then holds the quality the name
     * keeps, the one the media manager holds, the sentence that says why, and the connection.
     *
     * @param list<array{text: string, title?: string}> $changes
     */
    private function withResolutionTags(TaskRunFile $taskRunFile, string $filename, MediaInfoVideo $stream, array &$changes, ?RenamedFileQuality &$kept): string
    {
        $kind = $this->renamedFileQualities->kindFor($taskRunFile->getMediaFileId(), $taskRunFile->getRealPath());
        $retagged = $filename;
        /** @var list<array{text: string, title?: string}> $retags */
        $retags = [];
        if ($kind !== null) {
            $translated = ServarrQuality::translateName($kind, $retagged, $stream->width, $stream->height);
            $quality = ServarrQuality::nameIn($translated);
            if ($translated !== $retagged && $quality !== null) {
                $retagged = $translated;
                $retags[] = ['text' => 'Quality ' . $quality, 'title' => RenamedFileQualities::managerName($kind) . "'s quality for this source at " . ($stream->width ?? 0) . 'x' . ($stream->height ?? 0)];
            }
        }
        $retagged = self::withBareResolutionTag($retagged, $stream, $retags);
        if ($retagged === $filename) {
            return $filename;
        }
        $held = $this->renamedFileQualities->kept($taskRunFile->getMediaFileId(), ServarrQuality::nameIn($filename) ?? '');
        if ($held !== null) {
            $kept = $held;

            return $filename;
        }
        array_push($changes, ...$retags);

        return $retagged;
    }

    /**
     * The reason a file whose only change would be its quality stays as it is, by the name of the
     * connection that holds it. The headline says the name keeps the quality the media manager
     * holds only when it does, and says the name keeps its own when the media manager holds another.
     * The sentences under it are the ones for a file that keeps its name, because the media
     * manager does not read this file again.
     */
    private static function qualityKeptSkip(RenamedFileQuality $kept): TaskSkip
    {
        $by = $kept->connection !== '' ? $kept->connection : $kept->service;
        $own = $kept->from !== '' && $kept->to !== '' && strcasecmp($kept->from, $kept->to) !== 0;

        $skip = $own ? TaskSkip::of(self::QUALITY_KEPT_OWN, connection: $by) : TaskSkip::of(self::QUALITY_KEPT, connection: $by);

        return $skip->withDetail(FileReportDetail::text($kept->nameKept !== '' ? $kept->nameKept : (string) $kept->refusal));
    }

    /**
     * `$filename` with its first bare resolution tag that differs from the stream's made to match
     * it, the change added to `$changes`.
     *
     * @param list<array{text: string, title?: string}> $changes
     */
    private static function withBareResolutionTag(string $filename, MediaInfoVideo $stream, array &$changes): string
    {
        $label = VideoResolution::ofTrack($stream);
        $tag = $label === null ? null : VideoResolution::nameTag($label);
        if ($tag === null) {
            return $filename;
        }
        $pattern = '/(?<![A-Za-z0-9-])(?:' . implode('|', VideoResolution::nameTags()) . ')(?![A-Za-z0-9])/i';
        if (preg_match_all($pattern, $filename, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as [$word, $offset]) {
                if (strcasecmp($word, $tag) !== 0) {
                    $changes[] = ['text' => 'Resolution ' . $tag];

                    return substr_replace($filename, $tag, $offset, strlen($word));
                }
            }
        }

        return $filename;
    }

    /** What giving the renamed file the quality its new name carries in Sonarr or Radarr would do, or null when nothing. */
    private function qualityPlan(TaskRunFile $taskRunFile, string $newName): ?RenamedFileQuality
    {
        $quality = $this->optionEnabled('update_resolution_tag') ? ServarrQuality::nameIn(pathinfo($newName, PATHINFO_FILENAME)) : null;

        return $quality === null ? null : $this->renamedFileQualities->plan($taskRunFile->getMediaFileId(), $taskRunFile->getRealPath(), $quality);
    }

    /**
     * The report's line on the file's quality in Sonarr or Radarr: what a dry run would set, what
     * a run set, or why the media manager keeps its quality.
     *
     * @param Result<bool>|null $set the setting's result, or null in a dry run or when it was refused
     */
    private function qualityText(RenamedFileQuality $quality, ?Result $set): string
    {
        $keeps = $quality->service . ' keeps ' . ($quality->from === '' ? 'its quality' : 'the quality ' . $quality->from) . '. ';
        if (!$quality->settable()) {
            return $keeps . $quality->refusal;
        }
        $change = ($quality->from === '' ? '' : ' from ' . $quality->from) . ' to ' . $quality->to . '.';
        if ($set === null) {
            return 'Would set the quality in ' . $quality->service . $change;
        }

        return $set->isSuccess() ? 'Set the quality in ' . $quality->service . $change : $keeps . ReaderMessage::of($set);
    }

    /**
     * What MediaInfo put into the name, for the task monitor: one tag per filename tag a rule
     * wrote, and a line when the version tag was normalized.
     *
     * @param list<array{text: string, title?: string}> $changes
     */
    private function renamedReport(array $changes, bool $versionTagNormalized, string $newName): FileReport
    {
        $dryRun = $this->runOptions->isDryRun();
        $report = FileReport::summary(($dryRun ? 'Would rename' : 'Renamed') . ' to match MediaInfo');
        if ($changes !== []) {
            $report = $report->withDetail(FileReportDetail::tags('From MediaInfo', $changes, FileReportTagTone::Changed));
        }
        if ($versionTagNormalized) {
            $report = $report->withDetail(FileReportDetail::text('Normalized the version tag.'));
        }

        return RenameReport::withNewName($report, $dryRun, $newName);
    }

    /**
     * Extract the audio information from a typed MediaInfo record.
     *
     * @return string an audio tag such as [AAC 2.0] or [EAC3 Atmos 5.1]
     */
    private function getAudioInfo(MediaInfoRecord $data): string
    {
        $firstOnly = Cast::toString(
            $this->taskRunOptions->get('audio_tag_track', self::DEFAULT_AUDIO_TAG_TRACK),
            self::DEFAULT_AUDIO_TAG_TRACK,
        ) === self::AUDIO_TRACK_FIRST;
        $audio_track = $firstOnly ? ($data->audioTracks[0] ?? null) : null;
        foreach ($firstOnly ? [] : $data->audioTracks as $track) {
            if ($track->default === true) {
                $audio_track = $track;
                break; // found the best one
            }
            if (!$audio_track) {
                $audio_track = $track; // keep first as fallback, but keep looking
            }
        }

        if (!$audio_track) {
            return '';
        }

        $codec = $audio_track->format ?? '';
        $channels = $audio_track->channels ?? 0;
        if ($channels === 1 && ($audio_track->misc['Channels_Original'] ?? null) === '2') {
            $channels = 2;
        }
        // Map the codec onto its display format.
        $codec_map = [
            'DTS-HD'     => 'DTS-HD MA',
            'MPEG Audio' => 'MP3',
            'MLP FBA'    => 'TrueHD',
        ];
        $display_codec = $codec_map[$codec] ?? $codec;

        $family = AudioCodecFamily::resolve($codec, $audio_track->formatCommercialIfAny, $audio_track->codecId, $audio_track->formatProfile);
        $display_codec = match ($family) {
            'eac3' => 'EAC3',
            'ac3' => 'AC3',
            'truehd' => 'TrueHD',
            'libmp3lame' => 'MP3',
            'mp2' => 'MP2',
            'mp1' => 'MP1',
            default => $display_codec,
        };
        if ($audio_track->formatCommercialIfAny !== null) {
            if ($audio_track->formatCommercialIfAny === 'DTS-HD Master Audio') {
                $display_codec = 'DTS-HD MA';
            } elseif ($audio_track->formatCommercialIfAny === 'Dolby TrueHD with Dolby Atmos') {
                $display_codec = 'TrueHD Atmos';
            }
        }

        // Convert the channel count to the "x.y" form.
        $channel_count = match ((int) $channels) {
            1 => '1.0',
            2 => '2.0',
            4 => '3.1',
            6 => '5.1',
            8 => '7.1',
            default => number_format((float) $channels, 1),
        };

        // Check for Atmos.
        $atmosFields = $audio_track->formatCommercialIfAny . ' ' . $audio_track->formatAdditionalFeatures . ' ' . $audio_track->formatProfile;
        $is_atmos = $family === 'eac3'
            && (stripos($atmosFields, 'Atmos') !== false || stripos($atmosFields, 'JOC') !== false || strcasecmp((string) $audio_track->codecId, 'ec+3') === 0);

        return $is_atmos ? "[EAC3 Atmos $channel_count]" : "[$display_codec $channel_count]";
    }

    /**
     * @param array<int, string> $languages Uppercase ISO-639-1, as MediaInfoAnalyzer returns them.
     */
    private function formatAudioLanguagesTag(array $languages): string
    {
        if ($languages === []) {
            return '';
        }

        // Never tag a file whose only language is the one everything is assumed to be. The
        // value is normalized rather than compared raw, because the user types it, so both
        // "eng" and "English" have to meet the "ENG" or "EN" the tracks report.
        // `substr($x, 0, 2)` would answer JP for jpn where the real code is JA.
        $untagged = $this->languageUtils->normalizeToIso2(
            Cast::toString($this->taskRunOptions->get('untagged_language', self::DEFAULT_UNTAGGED_LANGUAGE)),
        );
        if ($untagged !== null && count($languages) === 1 && $languages[0] === $untagged) {
            return '';
        }

        return '[' . implode('+', $languages) . ']';
    }
}
