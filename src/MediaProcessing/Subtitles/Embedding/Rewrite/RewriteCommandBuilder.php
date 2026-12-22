<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\Core\Files\TempDirectoryNames;
use App\Core\Process\CommandLine;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\MediaProcessing\Pipeline\Services\Mp4TrackTitles;
use App\MediaProcessing\Subtitles\Embedding\SubtitleInsertionPlan;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;

/**
 * Builds the commands that rewrite a video's subtitle tracks in one mux.
 *
 * Matroska copies every unchanged track from the source and takes each replaced track from
 * a one-track Matroska file that already carries the source track's properties and UID,
 * because mkvmerge keeps the UID of a Matroska input and draws a new one for a bare subtitle
 * file. `--track-order` puts each track back in its source position. MP4 maps every stream
 * in source order through ffmpeg and lets ffmpeg write the chapter track again, and so does a
 * Matroska file mkvmerge cannot read whole, with its attachments.
 */
final readonly class RewriteCommandBuilder
{
    /**
     * The clock of a text track ffmpeg writes into an MP4, M4V, or MOV from an SRT file, in whole
     * milliseconds as the file has. FFmpeg 9.1 gives it one of microseconds, and the video then gets a
     * clock so fine that a chapter of more than about six minutes does not fit the chapter track, which
     * ffmpeg leaves out of the new video.
     */
    public const string TEXT_CLOCK = '1/1000';

    /** mkvmerge's flag options, keyed by the names `TrackProperties::flags()` uses. */
    private const array MKVMERGE_FLAG_OPTIONS = [
        'default' => '--default-track-flag',
        'enabled' => '--track-enabled-flag',
        'forced' => '--forced-display-flag',
        'hearing_impaired' => '--hearing-impaired-flag',
        'visual_impaired' => '--visual-impaired-flag',
        'text_descriptions' => '--text-descriptions-flag',
        'original' => '--original-flag',
        'commentary' => '--commentary-flag',
    ];

    /** ffmpeg's disposition names, keyed by the names `TrackProperties::flags()` uses. */
    private const array FFMPEG_DISPOSITIONS = [
        'default' => 'default',
        'forced' => 'forced',
        'hearing_impaired' => 'hearing_impaired',
        'visual_impaired' => 'visual_impaired',
        'text_descriptions' => 'descriptions',
        'original' => 'original',
        'commentary' => 'comment',
    ];

    public function __construct(private ToolPathResolver $toolPaths) {}

    /**
     * Copies every source track and inserts each new bare subtitle file with its planned
     * properties, in the plan's order. A source track whose properties the plan changes, as a
     * source that gives its Default flag to its new track does, takes the change in the source
     * file's options.
     */
    public function matroskaInsertSubtitles(string $sourcePath, ContainerLayout $layout, SubtitleInsertionPlan $plan, string $outputPath): CommandLine
    {
        $command = $this->toolPaths->commandLine(ExternalTool::MkvMerge)
            ->with('-o', $outputPath)
            ->withWhen($layout->segmentUid !== '', '--segment-uid', $layout->segmentUid);
        foreach ($plan->tracks as $track) {
            if (in_array($track, $plan->additions, true)) {
                continue;
            }
            if ($track->changesProperties()) {
                $command = $command->withAll($this->mkvMergePropertyOptions($track->source->index, $track->properties, $track->source->properties));
            }
            if ($track->source->isSubtitle()) {
                $command = $command->with('--compression', $track->source->index . ':' . ($track->source->zlibCompressed ? 'zlib' : 'none'));
            }
        }
        $command = $command->with($sourcePath);
        foreach ($plan->additions as $addition) {
            $contentPath = (string) $addition->contentPath;
            $extension = strtolower(TempDirectoryNames::extensionOf($contentPath));
            $command = $command
                ->withWhen(SubtitleFormat::fromExtension($extension)->readsWithCharset(), '--sub-charset', '0:UTF-8')
                ->withAll($this->mkvMergePropertyOptions(0, $addition->properties, null))
                ->with('--compression', '0:none', $contentPath);
        }
        $order = array_map(
            static function (PlannedTrack $track) use ($plan): string {
                $file = array_search($track, $plan->additions, true);

                return $file === false ? '0:' . $track->source->index : ($file + 1) . ':0';
            },
            $plan->tracks,
        );

        return $command->with('--track-order', implode(',', $order));
    }

    /** The mkvmerge call that wraps one replacement in a one-track Matroska file. */
    public function matroskaTrackFile(PlannedTrack $track, string $trackFile): CommandLine
    {
        $contentPath = (string) $track->contentPath;
        $extension = strtolower(TempDirectoryNames::extensionOf($contentPath));

        return $this->toolPaths->commandLine(ExternalTool::MkvMerge)
            ->with('-o', $trackFile)
            ->withWhen(SubtitleFormat::fromExtension($extension)->readsWithCharset(), '--sub-charset', '0:UTF-8')
            ->withAll($this->mkvMergePropertyOptions(0, $track->properties, null))
            ->with($contentPath);
    }

    /** The mkvpropedit call that gives a one-track file's track the source track's UID. */
    public function matroskaTrackUid(string $trackFile, string $uid): CommandLine
    {
        return $this->toolPaths->commandLine(ExternalTool::MkvPropEdit)
            ->with($trackFile, '--edit', 'track:1', '--set', 'track-uid=' . $uid);
    }

    /**
     * The mkvmerge call that writes the rewritten file.
     *
     * @param list<PlannedTrack>  $plan       Every source track, in file order.
     * @param array<int, string>  $trackFiles The one-track file for each replaced track, keyed
     *                                        by the source track's index.
     */
    public function matroskaRemux(string $sourcePath, ContainerLayout $layout, array $plan, array $trackFiles, string $outputPath): CommandLine
    {
        $command = $this->toolPaths->commandLine(ExternalTool::MkvMerge)
            ->with('-o', $outputPath)
            ->withWhen($layout->segmentUid !== '', '--segment-uid', $layout->segmentUid);

        $replaced = [];
        foreach ($plan as $track) {
            if ($track->replacesContent()) {
                $replaced[] = $track;
                continue;
            }
            $index = $track->source->index;
            if ($track->changesProperties()) {
                $command = $command->withAll($this->mkvMergePropertyOptions($index, $track->properties, $track->source->properties));
            }
            if ($track->source->isSubtitle()) {
                $command = $command->with('--compression', $index . ':' . ($track->source->zlibCompressed ? 'zlib' : 'none'));
            }
        }

        $excluded = array_map(static fn(PlannedTrack $track): string => (string) $track->source->index, $replaced);
        $command = $command
            ->withWhen($excluded !== [], '--subtitle-tracks', '!' . implode(',', $excluded))
            ->with($sourcePath);

        $order = [];
        $fileIds = [];
        foreach ($replaced as $position => $track) {
            $fileIds[$track->source->index] = $position + 1;
            $command = $command
                ->with('--compression', '0:' . ($track->source->zlibCompressed ? 'zlib' : 'none'))
                ->with($trackFiles[$track->source->index] ?? '');
        }
        foreach ($plan as $track) {
            $order[] = isset($fileIds[$track->source->index])
                ? $fileIds[$track->source->index] . ':0'
                : '0:' . $track->source->index;
        }

        return $command->with('--track-order', implode(',', $order));
    }

    /**
     * The ffmpeg call that writes the rewritten file for the MP4 family.
     *
     * @param list<PlannedTrack> $plan Every source track, in file order.
     */
    public function mp4Remux(string $sourcePath, array $plan, string $outputPath, string $muxer): CommandLine
    {
        return $this->ffmpegRemux($sourcePath, $plan, $outputPath, $muxer, []);
    }

    /**
     * The ffmpeg call that writes a Matroska file mkvmerge cannot read whole, as the MP4 family is
     * written, with each attachment after the tracks, and each cover attached again from the file
     * {@see MatroskaCovers} took it out to, under its own name and MIME type. A replaced track is
     * copied in the format of its file, because Matroska carries SRT, ASS, and WebVTT as they are.
     *
     * @param list<PlannedTrack> $plan Every source track, in file order.
     * @param list<MatroskaCover> $covers
     */
    public function ffmpegMatroskaRemux(string $sourcePath, ContainerLayout $layout, array $plan, string $outputPath, array $covers = []): CommandLine
    {
        $attach = [];
        foreach ($covers as $position => $cover) {
            $attachment = count($layout->attachmentStreams) + $position;
            $attach = [...$attach, '-attach', $cover->path,
                '-metadata:s:t:' . $attachment, 'mimetype=' . $cover->mimetype,
                '-metadata:s:t:' . $attachment, 'filename=' . $cover->name];
        }

        return $this->ffmpegRemux($sourcePath, $plan, $outputPath, 'matroska', $layout->attachmentStreams, $attach, keepTimes: true);
    }

    /**
     * @param list<PlannedTrack> $plan Every source track, in file order.
     * @param list<int> $attachmentStreams The source streams that are attachments, mapped after the tracks.
     * @param list<string> $attach The options that attach each cover again, after every other option.
     * @param bool $keepTimes Whether every stream keeps the times the source holds, with `-copyts`, which
     *                        a Matroska file needs, because its new subtitle tracks are written with the
     *                        times the file holds, and without it ffmpeg takes the source's first time
     *                        off its own streams alone.
     */
    private function ffmpegRemux(string $sourcePath, array $plan, string $outputPath, string $muxer, array $attachmentStreams, array $attach = [], bool $keepTimes = false): CommandLine
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-y')
            ->withWhen($keepTimes, '-copyts')
            ->with('-i', $sourcePath);

        $inputs = 0;
        $maps = [];
        $streamOptions = [];
        $outputIndex = 0;
        foreach ($plan as $track) {
            if ($track->source->kind === TrackKind::Chapters) {
                continue;
            }
            if ($track->replacesContent()) {
                $inputs++;
                $command = $command->with('-i', (string) $track->contentPath);
                $maps[] = $inputs . ':0';
                if ($muxer !== 'matroska') {
                    $streamOptions = [...$streamOptions, '-c:' . $outputIndex, 'mov_text', '-time_base:' . $outputIndex, self::TEXT_CLOCK];
                }
            } else {
                $maps[] = '0:' . $track->source->index;
            }
            $streamOptions = [...$streamOptions, ...$this->ffmpegStreamOptions($outputIndex, $track)];
            $outputIndex++;
        }

        foreach ($attachmentStreams as $stream) {
            $maps[] = '0:' . $stream;
        }
        foreach ($maps as $map) {
            $command = $command->with('-map', $map);
        }

        return $command
            ->with('-map_metadata', '0', '-map_chapters', '0', '-c', 'copy')
            ->withAll($streamOptions)
            ->withAll($attach)
            ->with('-f', $muxer, $outputPath);
    }

    /**
     * The mkvmerge options that set a track's properties. With a base, only the properties
     * that differ from it are set, and without one a flag the track never had is left out.
     *
     * @return list<string>
     */
    private function mkvMergePropertyOptions(int $trackId, TrackProperties $properties, ?TrackProperties $base): array
    {
        $changed = $base === null ? null : $properties->differencesFrom($base);
        $options = [];
        if ($changed === null || in_array('language', $changed, true)) {
            $language = (string) $properties->language;
            $options[] = '--language';
            $options[] = $trackId . ':' . ($language !== '' ? $language : 'und');
        }
        if (($changed === null && (string) $properties->name !== '') || in_array('name', $changed ?? [], true)) {
            $options[] = '--track-name';
            $options[] = $trackId . ':' . $properties->name;
        }
        foreach ($changed === null ? $properties->namedFlags() : $properties->flags() as $flag => $value) {
            if ($changed !== null && !in_array($flag, $changed, true)) {
                continue;
            }
            $options[] = self::MKVMERGE_FLAG_OPTIONS[$flag];
            $options[] = $trackId . ':' . ($value ? '1' : '0');
        }

        return $options;
    }

    /**
     * The ffmpeg metadata and disposition options for one output stream.
     *
     * A replaced stream carries the source stream's tags, which hold its MP4 handler name.
     * The MP4 muxer writes a track's name only from `title`, so every stream with a name gets
     * it there, and its handler name is cleared, because {@see Mp4TrackTitles} reads both.
     *
     * @return list<string>
     */
    private function ffmpegStreamOptions(int $outputIndex, PlannedTrack $track): array
    {
        $replaced = $track->replacesContent();
        $changed = $track->properties->differencesFrom($track->source->properties);
        $tags = $replaced ? $track->source->tags : [];
        unset($tags['name']);
        $name = (string) $track->properties->name;
        if ($name !== '' || in_array('name', $changed, true)) {
            $tags['title'] = $name;
            $tags['handler_name'] = '';
        }
        if ($replaced || in_array('language', $changed, true)) {
            $tags['language'] = (string) $track->properties->language;
        }

        $options = [];
        foreach ($tags as $key => $value) {
            $options[] = '-metadata:s:' . $outputIndex;
            $options[] = $key . '=' . $value;
        }
        if (!$replaced && $changed === []) {
            return $options;
        }

        $dispositions = [];
        $flags = $track->properties->flags();
        foreach (self::FFMPEG_DISPOSITIONS as $flag => $disposition) {
            if ($flags[$flag] ?? false) {
                $dispositions[] = $disposition;
            }
        }
        $options[] = '-disposition:' . $outputIndex;
        $options[] = $dispositions === [] ? '0' : implode('+', $dispositions);

        return $options;
    }
}
