<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Files\TempDirectoryNames;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Subtitles\Extraction\ExtractedSubtitlePathPlanner;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRouter;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\TrackEdit\TrackEditConversion;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\ExtractSubtitles;

/**
 * Step 2's panel for Extract, Embed into the video and Move to Trash: the run options, and
 * what the Apply does to each file.
 *
 * Each video the routing sends to a task gets a group listing its subtitles with what
 * becomes of each, and a note on what happens to the video. Extract names each file the
 * way the task will, from the folder listing the inventory already read. See
 * docs/SUBTITLE_MANAGER.md "Plans and the apply router".
 *
 * @phpstan-import-type StepOptionsView from SubtitleStepOptions
 * @phpstan-type FileLine array{external: bool, name: string, number: string, about: string, result: string, resultIsFile: bool, resultNote: string, warn: bool}
 * @phpstan-type FileGroup array{videoName: string, title: string, lines: list<FileLine>, notes: list<array{text: string, warn: bool}>}
 * @phpstan-type FilePanel array{action: string, heading: string, description: string, options: StepOptionsView|null, groups: list<FileGroup>}
 */
final readonly class SubtitleFileActionStep
{
    /** The lists a plan replaces, because it names the tracks and the files. */
    private const array HIDDEN_OPTIONS = [
        ExtractSubtitles::class => ['languages', 'subtitle_formats'],
        EmbedSubtitles::class => ['languages', 'subtitle_extensions'],
    ];

    /** The extension Extract Subtitles gives each track format. */
    private const array EXTRACT_EXTENSIONS = [
        SubtitleFormat::Srt->value => 'srt',
        SubtitleFormat::Ass->value => 'ass',
        SubtitleFormat::Ssa->value => 'ass',
        SubtitleFormat::WebVtt->value => 'vtt',
        SubtitleFormat::Pgs->value => 'sup',
        SubtitleFormat::VobSub->value => 'idx',
    ];

    public function __construct(
        private SubtitleStepOptions $options,
        private ExtractedSubtitlePathPlanner $pathPlanner,
        private LanguageUtils $languageUtils,
    ) {}

    /** Whether this action's step 2 is drawn here. */
    public static function handles(SubtitleApplyAction $action): bool
    {
        return in_array($action, [SubtitleApplyAction::Extract, SubtitleApplyAction::Embed, SubtitleApplyAction::Trash], true);
    }

    /** @return FilePanel */
    public function panel(
        SubtitleApplyAction  $action,
        SubtitleApplyRequest $request,
        SubtitleApplyRouting $routing,
        SubtitleInventory    $inventory,
        string               $preset,
    ): array {
        $routed = [];
        foreach ($routing->routes as $route) {
            foreach ($route->sourceKeys as $key) {
                $routed[$key] = true;
            }
        }

        // The groups and their subtitles follow the tree's order.
        $groups = [];
        foreach ($inventory->videos as $video) {
            $sources = array_values(array_filter($video->sources, static fn(SubtitleSource $source): bool => isset($routed[$source->key()])));
            if ($sources === []) {
                continue;
            }
            $group = match ($action) {
                SubtitleApplyAction::Extract => $this->extractGroup($video, $sources, $request->options, $inventory),
                SubtitleApplyAction::Embed => $this->embedGroup($video, $sources, $request->options),
                default => $this->trashGroup($video, $sources, $request->options),
            };
            $groups[] = ['videoName' => SubtitleStepPresenter::codeOf($video), 'title' => SubtitleStepPresenter::titleOf($video), ...$group];
        }

        return [
            'action' => $action->value,
            'heading' => match ($action) {
                SubtitleApplyAction::Extract => 'Extract Subtitles',
                SubtitleApplyAction::Embed => 'Embed into the Video',
                default => 'Move to Trash',
            },
            'description' => match ($action) {
                SubtitleApplyAction::Extract => 'Each track becomes a subtitle file beside its video. The video is unchanged.',
                SubtitleApplyAction::Embed => 'Each file becomes a subtitle track of its video. The video is copied, not re-encoded.',
                default => 'Files move to the trash. Tracks are removed from a copy of their video, and the old video moves to the trash.',
            },
            'options' => match ($action) {
                SubtitleApplyAction::Extract => $this->options->describe([ExtractSubtitles::class => SubtitleOrigin::Embedded], $request->options, self::HIDDEN_OPTIONS[ExtractSubtitles::class], $preset),
                SubtitleApplyAction::Embed => $this->options->describe([EmbedSubtitles::class => SubtitleOrigin::External], $request->options, self::HIDDEN_OPTIONS[EmbedSubtitles::class], $preset),
                default => null,
            },
            'groups' => $groups,
        ];
    }

    /**
     * Each track and the file it becomes, planned as the task plans it: over the planned
     * tracks alone, against the names the folder listing holds.
     *
     * @param list<SubtitleSource> $sources
     * @param array<string, mixed> $options
     * @return array{lines: list<FileLine>, notes: list<array{text: string, warn: bool}>}
     */
    private function extractGroup(VideoSubtitles $video, array $sources, array $options, SubtitleInventory $inventory): array
    {
        $taken = $inventory->listedPathKeys();
        $overwrite = self::flag($options, 'overwrite_existing', ExtractSubtitles::DEFAULT_OVERWRITE_EXISTING);
        $tracks = [];
        foreach ($sources as $source) {
            $tracks[] = $this->trackOf($source);
        }
        $planned = $this->pathPlanner->plan(
            $video->path,
            new SubtitleTrackCollection($tracks),
            self::flag($options, 'hidden_files', ExtractSubtitles::DEFAULT_HIDDEN_FILES),
            $overwrite,
            self::flag($options, 'language_tag', ExtractSubtitles::DEFAULT_LANGUAGE_TAG),
            self::flag($options, 'disposition_tags', ExtractSubtitles::DEFAULT_DISPOSITION_TAGS),
            self::flag($options, 'track_numbers', ExtractSubtitles::DEFAULT_TRACK_NUMBERS),
            static fn(string $path): bool => isset($taken[PathNormalizer::onDiskKey($path)]),
        );

        $lines = [];
        foreach ($sources as $index => $source) {
            $path = $planned->isSuccess() ? ($planned->getValue()[$index] ?? '') : '';
            $replaces = $overwrite && $path !== '' && isset($taken[PathNormalizer::onDiskKey($path)]);
            $lines[] = $this->line($source, $this->trackDescription($source), $path === '' ? '' : basename($path), true, $replaces ? 'Moves the file that has this name to the trash.' : '', $replaces);
        }
        $notes = $planned->isSuccess()
            ? []
            : [['text' => 'Extract fails for this video: ' . ReaderMessage::of($planned), 'warn' => true]];

        return ['lines' => $lines, 'notes' => $notes];
    }

    /**
     * Each file and the track it becomes, and what happens to the video's other subtitle
     * tracks and to the files, under the run's options.
     *
     * @param list<SubtitleSource> $sources
     * @param array<string, mixed> $options
     * @return array{lines: list<FileLine>, notes: list<array{text: string, warn: bool}>}
     */
    private function embedGroup(VideoSubtitles $video, array $sources, array $options): array
    {
        $keepFiles = self::flag($options, 'keep_subtitle_files', EmbedSubtitles::DEFAULT_KEEP_SUBTITLE_FILES);
        $lines = [];
        foreach ($sources as $source) {
            $lines[] = $this->line($source, '', $this->trackDescription($source), false, $keepFiles ? 'The file stays beside the video.' : 'The file moves to the trash.', false);
        }

        $embedded = count(array_filter($video->sources, static fn(SubtitleSource $source): bool => !$source->isExternal()));
        $notes = [];
        if ($embedded > 0) {
            $notes[] = self::flag($options, 'keep_existing_subtitles', EmbedSubtitles::DEFAULT_KEEP_EXISTING_SUBTITLES)
                ? ['text' => 'Keeps its ' . CountFormatter::withNoun($embedded, 'embedded subtitle track', 'embedded subtitle tracks') . '.', 'warn' => false]
                : ['text' => 'Removes its ' . CountFormatter::withNoun($embedded, 'embedded subtitle track', 'embedded subtitle tracks') . NameMark::fromStars('. Turn on *Keep Existing Subtitle Tracks* to keep them.'), 'warn' => true];
        }
        $container = strtolower(TempDirectoryNames::extensionOf($video->path));
        $needsMkv = !VideoContainers::has(VideoContainers::EMBED_INTO, $container)
            || (VideoContainers::has(VideoContainers::MP4_FAMILY, $container) && array_any($sources, static fn(SubtitleSource $source): bool => !$source->format->canEmbedInMp4()));
        $toMkv = self::flag($options, 'convert_to_mkv', EmbedSubtitles::DEFAULT_CONVERT_TO_MKV)
            && $container !== 'mkv'
            && ($needsMkv || !self::flag($options, SubtitleApplyRouter::CONVERT_ONLY_NEEDED, false));
        $notes[] = ['text' => $toMkv ? 'The video becomes MKV, and the old video moves to the trash.' : 'The old video moves to the trash.', 'warn' => false];

        return ['lines' => $lines, 'notes' => $notes];
    }

    /**
     * Each file that moves to the trash and each track removed from the video.
     *
     * @param list<SubtitleSource> $sources
     * @param array<string, mixed> $options
     * @return array{lines: list<FileLine>, notes: list<array{text: string, warn: bool}>}
     */
    private function trashGroup(VideoSubtitles $video, array $sources, array $options): array
    {
        $lines = [];
        $tracks = 0;
        foreach ($sources as $source) {
            if ($source->isExternal()) {
                $vobSub = $source->format === SubtitleFormat::VobSub;
                $lines[] = $this->line($source, '', $vobSub ? 'Moves to the trash with its .sub' : 'Moves to the trash', false, '', false);
                continue;
            }
            $tracks++;
            $lines[] = $this->line($source, $this->trackDescription($source), 'Removed from the video', false, '', false);
        }
        $notes = $tracks === 0 ? [] : [[
            'text' => TrackEditConversion::isOn($options) && TrackEditConversion::isUnsupportedVideo($video->path)
                ? 'The video becomes MKV without ' . ($tracks === 1 ? 'this track' : 'these tracks') . '. It is not re-encoded, and the old video moves to the trash.'
                : 'The video is copied without ' . ($tracks === 1 ? 'this track' : 'these tracks') . '. It is not re-encoded, and the old video moves to the trash.',
            'warn' => false,
        ]];

        return ['lines' => $lines, 'notes' => $notes];
    }

    /**
     * One subtitle's row: its name, with `$about` under it, and what becomes of it, with
     * `$resultNote` under that. `$resultIsFile` marks a result that is a file name.
     *
     * @return FileLine
     */
    private function line(SubtitleSource $source, string $about, string $result, bool $resultIsFile, string $resultNote, bool $warn): array
    {
        return [
            'external' => $source->isExternal(),
            'name' => $source->isExternal()
                ? ($source->nameSuffix !== '' ? $source->nameSuffix : $source->fileName)
                : ($source->title !== '' ? $source->title : $this->languageName($source)),
            'number' => $source->isExternal() || $source->streamOrder === null ? '' : '#' . $source->streamOrder,
            'about' => $about,
            'result' => $result,
            'resultIsFile' => $resultIsFile,
            'resultNote' => $resultNote,
            'warn' => $warn,
        ];
    }

    /** A subtitle's language and type, as `English, SDH, SRT`. */
    private function trackDescription(SubtitleSource $source): string
    {
        $parts = [$this->languageName($source)];
        if ($source->forced) {
            $parts[] = 'Forced';
        }
        if ($source->hearingImpaired) {
            $parts[] = 'SDH';
        }
        $parts[] = $source->format->label();

        return implode(', ', $parts);
    }

    private function languageName(SubtitleSource $source): string
    {
        return $source->languageName($this->languageUtils) ?: 'No language';
    }

    /** The track as the task reads it from mkvmerge, for the path planner. */
    private function trackOf(SubtitleSource $source): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setId($source->streamOrder ?? 0);
        $track->setStreamOrder($source->streamOrder);
        $track->setLanguage($source->language !== '' ? $source->language : $source->languageCode);
        $track->setTitle($source->title);
        $track->setForced($source->forced);
        $track->setHearingImpaired($source->hearingImpairedFlag);
        $track->setCommentary($source->commentary);
        $track->setExtension(self::EXTRACT_EXTENSIONS[$source->format->value] ?? '');

        return $track;
    }

    /** @param array<string, mixed> $options */
    private static function flag(array $options, string $key, bool $default): bool
    {
        return Cast::toBool($options[$key] ?? $default, $default);
    }

}
