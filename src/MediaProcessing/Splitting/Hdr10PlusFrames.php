<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TempPathProvider;

/**
 * Carries the HDR10+ metadata of the frames an exact cut re-encodes into the re-encoded ones.
 *
 * FFmpeg passes none of it to libx265. An x265 built with HDR10+ reads it from a file, a list of the frames in
 * the order they are encoded, which is written here from what FFprobe reads of each frame. Not every FFmpeg has such an x265: the one
 * Media Tools installs on Windows has, and the one Debian packages has not, as a lab guest measured (the private
 * verify/exact-cuts-small-leftovers-2026-12-23). An x265 without it says so in a line of its log and encodes on, so
 * {@see isWritten()} encodes one small frame and looks for the metadata in it.
 *
 * The file cannot hold every kind of the metadata, so {@see difference()} compares each re-encoded frame with its original.
 */
class Hdr10PlusFrames
{
    /** The name FFprobe gives the metadata, as its compact list writes it. */
    private const string SIDE_DATA = 'side_datum/hdr_dynamic_metadata_smpte2094_40__hdr10__:';

    /** The first bytes of the metadata in a frame: a registered user message of Samsung's, of the kind HDR10+ is. */
    private const string SIGNATURE = "\xB5\x00\x3C\x00\x01\x04";

    /** How far from a frame's own time one may stand to be told by it, in seconds. */
    private const float NEAR = 0.002;

    /** What the values are a share of in the file x265 reads, by the name FFprobe gives them. */
    private const array SCALES = ['maxscl' => 100000, 'average_maxrgb' => 100000, 'distribution_maxrgb_percentile' => 100000, 'knee_point_x' => 4095, 'knee_point_y' => 4095, 'bezier_curve_anchors' => 1023];

    /** What FFprobe gives with the metadata that says nothing of the picture. */
    private const array OF_THE_WRITER = ['side_data_type', 'application version'];

    /** @var array<string, bool> Whether the FFmpeg each command names writes the metadata, by its command. */
    private array $written = [];

    public function __construct(
        private readonly CommandRunner $runner,
        private readonly ToolPathResolver $toolPaths,
        private readonly TempPathProvider $scratch,
        private readonly FileTransfer $fileTransfer,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** Whether the libx265 of the FFmpeg Tabularr runs writes the metadata, or null when a time limit or a Stop ended the question. */
    public function isWritten(): ?bool
    {
        $ffmpeg = $this->toolPaths->commandLine(ExternalTool::Ffmpeg);
        $key = $ffmpeg->render();
        if (isset($this->written[$key])) {
            return $this->written[$key];
        }
        $facts = ['num_windows' => ['1'], 'targeted_system_display_maximum_luminance' => ['0/1'], 'maxscl' => ['1/100000', '1/100000', '1/100000'], 'average_maxrgb' => ['1/100000'], 'distribution_maxrgb_percentage' => ['1'], 'distribution_maxrgb_percentile' => ['1/100000']];
        $list = $this->write([$facts]);
        if ($list->isFailure()) {
            return false;
        }
        $output = $this->path('hevc');
        $ran = $this->runner->run($ffmpeg->with('-hide_banner', '-y', '-f', 'lavfi', '-i', 'color=c=black:s=64x64:r=25', '-frames:v', '1', '-c:v', 'libx265', '-pix_fmt', 'yuv420p10le', '-x265-params', self::option($list->getValue()), '-f', 'hevc', $output), logDebug: false)
            ->log($this->resultHandler, __METHOD__);
        $this->runner->clearOutput();
        $bytes = $ran->isSuccess() ? @file_get_contents(WindowsLongPath::forPhp($output)) : false;
        $this->delete($output, $list->getValue());
        if (WorkStops::in($ran) !== null) {
            return null;
        }

        return $this->written[$key] = $bytes !== false && str_contains($bytes, self::SIGNATURE);
    }

    /**
     * The metadata of the frames of the video at `$path` shown from `$from` up to `$to`, in the file's own times, in the order they
     * are shown. `$seek` is where the read starts, at or before the keyframe they are decoded from, or null for the first
     * packet of the file.
     *
     * @return Result<list<array<string, list<string>>>>
     */
    public function read(string $path, ?float $seek, float $from, float $to): Result
    {
        return $this->framesOf($path, ['-read_intervals', ($seek === null ? '' : sprintf('%.3F', $seek)) . sprintf('%%%.3F', $to + 1.0)], $from, $to);
    }

    /**
     * The metadata of every frame of the video at `$path`, as {@see read()} gives it.
     *
     * @return Result<list<array<string, list<string>>>>
     */
    public function readAll(string $path): Result
    {
        return $this->framesOf($path, [], -INF, INF);
    }

    /**
     * @param list<string> $interval
     * @return Result<list<array<string, list<string>>>>
     */
    private function framesOf(string $path, array $interval, float $from, float $to): Result
    {
        $ran = $this->runner->run($this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'error', '-select_streams', 'v:0')->withAll($interval)
            ->with('-show_entries', 'frame=pts_time:frame_side_data', '-print_format', 'compact=p=0', $path), logDebug: false)->log($this->resultHandler, __METHOD__);
        $output = $this->runner->stdout();
        $this->runner->clearOutput();
        if ($ran->isFailure()) {
            return Result::commandFailure('ffprobe could not read the HDR10+ metadata of ' . LogText::path($path))->withCause($ran);
        }
        $frames = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $facts = [];
            $time = null;
            foreach (explode('|', trim($line)) as $field) {
                if (preg_match('/^pts_time=(-?[\d.]+)$/', $field, $found) === 1) {
                    $time = (float) $found[1];
                } elseif (str_starts_with($field, self::SIDE_DATA)) {
                    [$name, $value] = [...explode('=', substr($field, strlen(self::SIDE_DATA)), 2), ''];
                    if (!in_array($name, self::OF_THE_WRITER, true)) {
                        $facts[$name][] = $value;
                    }
                }
            }
            if ($time !== null && $time >= $from - self::NEAR && $time < $to - self::NEAR) {
                $frames[] = $facts;
            }
        }

        return Result::successWithArray($frames, '', LogLevel::Debug);
    }

    /**
     * Writes the file x265 reads for frames with this metadata, which the caller deletes with {@see delete()}, and gives its path.
     *
     * @param list<array<string, list<string>>> $frames
     * @return Result<string>
     */
    public function write(array $frames): Result
    {
        $scenes = [];
        $hasCurve = false;
        foreach ($frames as $position => $facts) {
            $values = static fn(string $name): array => array_map(static fn(string $value): int => self::scaled($value, self::SCALES[$name] ?? 1), $facts[$name] ?? []);
            $scene = [
                'LuminanceParameters' => [
                    'AverageRGB' => $values('average_maxrgb')[0] ?? 0,
                    'LuminanceDistributions' => ['DistributionIndex' => $values('distribution_maxrgb_percentage'), 'DistributionValues' => $values('distribution_maxrgb_percentile')],
                    'MaxScl' => $values('maxscl'),
                ],
                'NumberOfWindows' => 1,
                'TargetedSystemDisplayMaximumLuminance' => $values('targeted_system_display_maximum_luminance')[0] ?? 0,
                'SceneFrameIndex' => $position,
                'SceneId' => 0,
                'SequenceFrameIndex' => $position,
            ];
            if (isset($facts['bezier_curve_anchors'])) {
                $hasCurve = true;
                $scene['BezierCurveData'] = ['Anchors' => $values('bezier_curve_anchors'), 'KneePointX' => $values('knee_point_x')[0] ?? 0, 'KneePointY' => $values('knee_point_y')[0] ?? 0];
            }
            $scenes[] = $scene;
        }
        $json = Json::encodeStored([
            'JSONInfo' => ['HDR10plusProfile' => $hasCurve ? 'B' : 'A', 'Version' => '1.0'],
            'SceneInfo' => $scenes,
            'SceneInfoSummary' => ['SceneFirstFrameIndex' => [0], 'SceneFrameNumbers' => [count($scenes)]],
        ]);
        $path = $this->path('json');
        $saved = $json === null
            ? Result::logicFailure('The HDR10+ metadata of the re-encoded frames could not be written as JSON')
            : $this->fileTransfer->writeFile($path, $json, TransferOptions::labeled('hdr10plus-frames'))->log($this->resultHandler, __METHOD__);

        return $saved->isFailure()
            ? Result::fileSystemFailure('Could not write the HDR10+ metadata for the re-encoded frames')->withCause($saved)->withCategory(LogCategory::forClass(self::class))
            : Result::successWithString($path, '', LogLevel::Debug);
    }

    /** The x265 parameter that names the file, in the quotes FFmpeg reads a parameter's own colons and backslashes in. */
    public static function option(string $path): string
    {
        return "dhdr10-info='" . str_replace("'", "'\\''", str_replace('\\', '/', $path)) . "'";
    }

    /**
     * Why the re-encoded frames `$written` do not carry the metadata of the originals `$frames`, or null when each does.
     *
     * @param list<array<string, list<string>>> $frames
     * @param list<array<string, list<string>>> $written
     */
    public static function difference(array $frames, array $written): ?string
    {
        if (count($frames) !== count($written)) {
            return sprintf('%d frames were re-encoded in place of %d', count($written), count($frames));
        }
        $same = 0;
        foreach ($frames as $position => $facts) {
            $same += $facts === $written[$position] ? 1 : 0;
        }

        return $same === count($frames) ? null : sprintf('%d of %d frames carry other HDR10+ metadata than the original', count($frames) - $same, count($frames));
    }

    /** Deletes files made here. */
    public function delete(string ...$paths): void
    {
        foreach ($paths as $path) {
            if (is_file(WindowsLongPath::forPhp($path))) {
                @unlink(WindowsLongPath::forPhp($path));
            }
        }
    }

    /** A value FFprobe writes as a fraction, such as "1240/100000", as a share of `$scale`. */
    private static function scaled(string $value, int $scale): int
    {
        [$top, $bottom] = [...explode('/', $value, 2), (string) 1];

        return is_numeric($top) && is_numeric($bottom) && (float) $bottom > 0.0 ? (int) round((float) $top * ($scale === 1 ? 1 : $scale) / (float) $bottom) : 0;
    }

    private function path(string $extension): string
    {
        return $this->scratch->getProcessTempDir() . '/hdr10plus-' . bin2hex(random_bytes(8)) . '.' . $extension;
    }
}
