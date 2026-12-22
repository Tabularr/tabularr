<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\Core\Files\TempDirectoryNames;
use App\Core\Utils\Cast;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\SubtitleLanguageFromName;
use App\Library\Cleanup\TrashFileMover;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Analysis\AssStyling;
use App\MediaProcessing\Subtitles\Analysis\StyledAssCheck;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack;
use App\Tasks\Execution\Models\SubtitleCleaningTaskOption;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Plans\StagedTrackEditPlan;
use App\Tasks\Plans\VideoSubtitlePlan;
use App\Tasks\TrackEdit\TrackEditConversion;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use App\Tasks\User\Subtitles\EmbedSubtitles;

/**
 * Why the task of an Apply would refuse a source, with the run's options.
 *
 * Each gate asks the code the task itself runs, so step 2 never lists a change the Apply
 * will not make. A null answer means the task processes the source.
 */
final readonly class SubtitleApplyGates
{
    public const string IMAGE_BASED = 'Image-based subtitles have no text.';

    public const string TRACK_EDIT_CONTAINER = NameMark::OPEN . 'Edit Tracks' . NameMark::CLOSE . ' changes MKV, MP4, M4V, and MOV files only.';

    public const string EXTRACT_EXTERNAL = 'Only embedded tracks can be extracted.';

    public const string EXTRACT_CONTAINER = NameMark::OPEN . 'Extract Subtitles' . NameMark::CLOSE . ' reads tracks from MKV videos only.';

    public const string EXTRACT_FORMAT = 'This track\'s format cannot be written to a file.';

    public const string EMBED_EMBEDDED = 'This track is already in its video.';

    public const string EMBED_MP4_IMAGE = 'An MP4 or M4V video takes text subtitles only. Turn on ' . NameMark::OPEN . 'Convert Video to MKV' . NameMark::CLOSE . ' to embed this file.';

    public const string EMBED_CONTAINER = 'Only MKV, MP4, and M4V keep their container. Turn on ' . NameMark::OPEN . 'Convert Video to MKV' . NameMark::CLOSE . ' to embed into this video.';

    public const string EDIT_FORMAT = 'Edit reads SRT, ASS, SSA, and WebVTT subtitles only.';

    /** Convert ASS Subtitles to SRT Tracks's option that converts a styled track too. */
    private const string CONVERT_STYLED = 'convert_styled';

    public function __construct(
        private SubtitleCleaner          $cleaner,
        private SubtitleLanguageFromName $languageFromName,
        private TaskRunFileFactory       $fileFactory,
        private TrashFileMover           $trashMover,
        private StyledAssCheck           $styledAss,
    ) {}

    /**
     * The refusal for this source, or null when `$definition` processes it.
     *
     * `$definition` is null when the action's task for this kind does not exist.
     * `$videoPath` is the path of the source's video, which Embed reads the container from.
     *
     * @param array<string, mixed> $options the per-run option values of the Apply
     */
    public function refusal(
        SubtitleApplyAction $action,
        SubtitleSource      $source,
        ?TaskDefinition     $definition,
        array               $options,
        string              $videoPath = '',
    ): ?string {
        if ($action->changesNames()) {
            return $this->nameRefusal($source, $definition, $options);
        }
        $fileAction = match ($action) {
            SubtitleApplyAction::Extract, SubtitleApplyAction::Embed, SubtitleApplyAction::Trash => true,
            default => false,
        };
        if ($fileAction && $definition === null) {
            return 'This task is not available.';
        }
        if ($fileAction && $definition !== null) {
            return match ($action) {
                SubtitleApplyAction::Trash => $this->trashRefusal($source, $definition, $options),
                SubtitleApplyAction::Embed => $this->embedRefusal($source, $definition, $options, $videoPath !== '' ? $videoPath : $source->path),
                default => $this->extractRefusal($source),
            };
        }
        if ($source->isImageBased()) {
            return self::IMAGE_BASED;
        }
        // A track of a copy that waits in Staged Files is changed by Edit alone, through its own task.
        if ($source->isWaitingTrack()) {
            return match (true) {
                $action !== SubtitleApplyAction::Edit => NameMark::fromStars(WaitingVideoTrack::ONLY_EDIT),
                $definition === null || $definition->getPlanClass() !== StagedTrackEditPlan::class => 'This task is not available.',
                !$source->format->canEdit() => self::EDIT_FORMAT,
                default => null,
            };
        }
        if ($definition === null || (!$source->isExternal() && $definition->getPlanClass() !== VideoSubtitlePlan::class)) {
            return 'Embedded tracks can\'t be ' . $action->pastParticiple() . ' here yet.';
        }

        if ($action === SubtitleApplyAction::Convert) {
            $target = strtolower(Cast::toString($options['target_format'] ?? 'srt'));
            $targetFormat = SubtitleFormat::fromExtension($target);
            if (!in_array($targetFormat, [SubtitleFormat::Srt, SubtitleFormat::Ass], true)) {
                return 'Choose SRT or ASS as the output subtitle format.';
            }
            if ($source->isExternal()) {
                $input = strtolower(TempDirectoryNames::extensionOf($source->path));
                if (!in_array($targetFormat, SubtitleFormat::fromExtension($input)->convertsTo(), true)) {
                    return match (true) {
                        $input === $target => 'The file is already ' . strtoupper($target) . '.',
                        $target === 'ass' => 'Only an SRT file converts to ASS.',
                        default => 'Only ASS, SSA, and WebVTT files convert to SRT.',
                    };
                }
                $destination = preg_replace('/\.[^.]+$/', '.' . $target, $source->path) ?? $source->path;
                if (file_exists($destination)) {
                    return 'The target subtitle already exists.';
                }
            } elseif ($target === 'ass') {
                return 'Embedded tracks cannot be converted to ASS.';
            } elseif (!in_array($source->format, [SubtitleFormat::Ass, SubtitleFormat::Ssa, SubtitleFormat::WebVtt], true)) {
                return 'Convert works on embedded ASS and WebVTT tracks.';
            }
            $styled = $source->isExternal() ? null : $this->styledRefusal($source, $definition, $options);
            if ($styled !== null) {
                return $styled;
            }
        }

        if ($source->isExternal()) {
            $extensions = $this->includedExtensions($definition, $options);
            $extension = strtolower(TempDirectoryNames::extensionOf($source->path));
            if ($extensions !== [] && !in_array($extension, $extensions, true)) {
                return $definition->getLabel() . ' works on ' . self::extensionList($extensions) . ' files.';
            }
        } else {
            $formats = $this->trackExtensions($action, $definition, $options);
            $extension = $source->format->isText() ? $source->format->sidecarExtension() : '';
            if (!in_array($extension, $formats, true)) {
                return $definition->getLabel() . ' works on ' . self::extensionList($formats) . ' tracks.';
            }
        }

        if ($action === SubtitleApplyAction::Clean) {
            return $this->languageRefusal($source, $definition, $options);
        }

        return null;
    }

    /**
     * Convert ASS Subtitles to SRT Tracks skips a styled track unless `convert_styled` is on. The styling
     * is known once the track's text is in the embedded text cache, which a preview of the
     * track fills, and until then the task decides as it runs.
     *
     * @param array<string, mixed> $options
     */
    private function styledRefusal(SubtitleSource $source, TaskDefinition $definition, array $options): ?string
    {
        $convertStyled = Cast::toBool(
            $options[self::CONVERT_STYLED] ?? $definition->getDefaultOptions()[self::CONVERT_STYLED] ?? false,
            false,
        );
        if ($convertStyled) {
            return null;
        }
        $styling = $this->styledAss->stylingOf($source);
        if ($styling === AssStyling::NoEvents) {
            return $styling->description();
        }

        return $styling === null || !$styling->isStyled()
            ? null
            : $styling->description() . ' ' . NameMark::of(ConvertAssToSrt::STYLED_OPTION_LABEL) . ' is off.';
    }

    /**
     * Name and language renames any listed file, image-based or not, and changes a track
     * through Edit Tracks, which writes only the containers its `include_extensions` names.
     *
     * @param array<string, mixed> $options
     */
    private function nameRefusal(SubtitleSource $source, ?TaskDefinition $definition, array $options): ?string
    {
        if ($definition === null) {
            return 'This task is not available.';
        }
        if ($source->isExternal()) {
            return null;
        }
        // The person's yes to Edit Subtitles' question, which the run carries as Edit Tracks' option.
        if (TrackEditConversion::isOn($options) && TrackEditConversion::isUnsupportedVideo($source->path)) {
            return null;
        }
        $containers = $this->includedExtensions($definition, $options);
        $container = strtolower(TempDirectoryNames::extensionOf($source->path));

        return $containers === [] || in_array($container, $containers, true) ? null : self::TRACK_EDIT_CONTAINER;
    }

    /**
     * Move to Trash takes any listed file the trash accepts, and removes a track through Edit
     * Tracks, which writes only the containers its `include_extensions` names.
     *
     * @param array<string, mixed> $options
     */
    private function trashRefusal(SubtitleSource $source, TaskDefinition $definition, array $options): ?string
    {
        if ($source->isExternal()) {
            $refusal = $this->trashMover->refusalFor($source->path);

            return $refusal === '' ? null : $refusal;
        }

        return $this->nameRefusal($source, $definition, $options);
    }

    /**
     * Extract Subtitles reads a track with mkvextract, which opens Matroska only, and writes
     * only the formats it has an extension for.
     */
    private function extractRefusal(SubtitleSource $source): ?string
    {
        return match (true) {
            $source->isExternal() => self::EXTRACT_EXTERNAL,
            strtolower(TempDirectoryNames::extensionOf($source->path)) !== 'mkv' => self::EXTRACT_CONTAINER,
            !$source->format->canExtract() => self::EXTRACT_FORMAT,
            default => null,
        };
    }

    /**
     * Embed Subtitles muxes the formats mkvmerge reads into the videos its `include_extensions`
     * names, and an MP4 or an M4V that keeps its container takes text formats only.
     *
     * @param array<string, mixed> $options
     */
    private function embedRefusal(SubtitleSource $source, TaskDefinition $definition, array $options, string $videoPath): ?string
    {
        if (!$source->isExternal()) {
            return self::EMBED_EMBEDDED;
        }
        $extension = strtolower(TempDirectoryNames::extensionOf($source->path));
        if (!in_array($extension, EmbedSubtitles::embeddableExtensions(), true)) {
            return $definition->getLabel() . ' works on ' . self::extensionList(EmbedSubtitles::embeddableExtensions()) . ' files.';
        }
        $convertToMkv = Cast::toBool(
            $options['convert_to_mkv'] ?? $definition->getDefaultOptions()['convert_to_mkv'] ?? EmbedSubtitles::DEFAULT_CONVERT_TO_MKV,
            EmbedSubtitles::DEFAULT_CONVERT_TO_MKV,
        );
        $containers = $this->includedExtensions($definition, $options);
        $container = strtolower(TempDirectoryNames::extensionOf($videoPath));
        // The run takes every video a conversion makes an MKV of, so the extensions narrow the rest.
        if ($containers !== [] && !in_array($container, $containers, true) && !TrackEditConversion::isConvertible($videoPath)) {
            return $definition->getLabel() . ' works on ' . self::extensionList($containers) . ' videos.';
        }

        return match (true) {
            VideoContainers::has(VideoContainers::MP4_FAMILY, $container) && !$convertToMkv && !SubtitleFormat::fromExtension($extension)->canEmbedInMp4() => self::EMBED_MP4_IMAGE,
            !VideoContainers::has(VideoContainers::EMBED_INTO, $container) && !$convertToMkv => self::EMBED_CONTAINER,
            default => null,
        };
    }

    /**
     * The cleaner's language selection, asked with the name the task hands the cleaner: the
     * file's own name, or the extracted track's `_track{n}_[{language}]` name.
     *
     * @param array<string, mixed> $options
     */
    private function languageRefusal(SubtitleSource $source, TaskDefinition $definition, array $options): ?string
    {
        $name = $source->isExternal() ? $source->path : self::extractedTrackName($source, 'srt');

        $skip = $this->cleaner->languageSkipResult(
            $this->fileFactory->createSubtitleFile($name),
            SubtitleCleaningOptions::fromValues([
                SubtitleCleaningTaskOption::KEY => $options[SubtitleCleaningTaskOption::KEY]
                    ?? $definition->getDefaultOptions()[SubtitleCleaningTaskOption::KEY]
                    ?? SubtitleCleaningOptions::DEFAULT_LANGUAGES,
            ], false),
        );
        if ($skip === null) {
            return null;
        }

        $language = $this->languageFromName->languageName(basename($name));

        return 'This subtitle is ' . ($language ?? 'undetermined')
            . ' and its language is outside ' . SubtitleCleaningTaskOption::FIELD['label'] . '.';
    }

    /**
     * The name a video task gives an embedded track it extracts, as far as the cleaner's
     * language gate reads it: `{video stem}_track{n}_[{language}].{extension}`.
     */
    public static function extractedTrackName(SubtitleSource $source, string $extension): string
    {
        return pathinfo($source->path, PATHINFO_FILENAME) . '_track' . ($source->streamOrder ?? 0) . '_[' . $source->language . '].' . $extension;
    }

    /**
     * The run's include_extensions, or the task's default when the Apply sets none.
     *
     * @param array<string, mixed> $options
     * @return list<string>
     */
    private function includedExtensions(TaskDefinition $definition, array $options): array
    {
        $raw = $options['include_extensions'] ?? $definition->getDefaultOptions()['include_extensions'] ?? [];

        return self::extensionsFrom($raw);
    }

    /**
     * A list option read as lowercase extensions, from an array or a comma-separated string.
     *
     * @return list<string>
     */
    private static function extensionsFrom(mixed $raw): array
    {
        $list = is_array($raw) ? $raw : explode(',', Cast::toString($raw));

        return array_values(array_filter(array_map(
            static fn(mixed $extension): string => strtolower(ltrim(trim(Cast::toString($extension)), '.')),
            $list,
        ), static fn(string $extension): bool => $extension !== ''));
    }

    /**
     * The track formats the video task of this action processes: Clean's `subtitle_formats`,
     * with the run's value over the task's default, and SRT for Fix and Sync, whose tasks
     * rewrite through the same workflow.
     *
     * @param array<string, mixed> $options
     * @return list<string>
     */
    private function trackExtensions(SubtitleApplyAction $action, TaskDefinition $definition, array $options): array
    {
        if ($action === SubtitleApplyAction::Fix || $action === SubtitleApplyAction::Sync) {
            return SubtitleFormat::fixableExtensions();
        }
        if ($action === SubtitleApplyAction::Edit) {
            return SubtitleFormat::editableExtensions();
        }
        if ($action === SubtitleApplyAction::Convert) {
            return $definition->getClassName() === ConvertVttToSrt::class ? ['vtt'] : ['ass'];
        }

        // An empty list falls back to the task's default, as TaskRunOptions::getStringList()
        // reads it in the task.
        $formats = self::extensionsFrom($options['subtitle_formats'] ?? []);
        if ($formats === []) {
            $formats = self::extensionsFrom($definition->getDefaultOptions()['subtitle_formats'] ?? []);
        }

        return $formats === [] ? CleanEmbeddedSubtitles::DEFAULT_SUBTITLE_FORMATS : $formats;
    }

    /**
     * Lists the extensions by the names a person reads elsewhere, so a text subtitle format is
     * called by its format's name, WebVTT for `vtt`, and any other extension, a video's included,
     * by its extension in capitals.
     *
     * @param list<string> $extensions
     */
    private static function extensionList(array $extensions): string
    {
        return ListWords::joined(array_map(static function (string $extension): string {
            $format = SubtitleFormat::fromExtension($extension);

            return $format->isText() ? $format->label() : strtoupper($extension);
        }, $extensions));
    }
}
