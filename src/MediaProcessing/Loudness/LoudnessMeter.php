<?php

declare(strict_types=1);

namespace App\MediaProcessing\Loudness;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;

/**
 * Measures a music file's loudness with FFmpeg, as ReplayGain 2.0 asks: the loudness of each
 * 400-millisecond block, every 100 milliseconds, and the sample peak.
 *
 * FFmpeg's `ebur128` filter weighs each channel as ITU-R BS.1770 says, and works at 48 kHz, so the
 * audio is resampled to 48 kHz and cut into frames of exactly 100 milliseconds, and the filter's
 * momentary loudness after each frame is the loudness of the block that ends there. The blocks of
 * the first 300 milliseconds are not whole and are left out, and so is a last frame shorter than
 * 100 milliseconds, as libebur128 measures. The sample peak is read before the resampling, from the
 * file's own samples as floating point, which is how rsgain reads it.
 *
 * Measured on lab guest 1404 against rsgain 3.6 on FLAC, MP3, MP2, AAC, ALAC, Vorbis, Opus, Ogg
 * FLAC, Speex, WavPack, Monkey's Audio, Musepack, WMA, WAV, and AIFF, the track and album gains
 * agree within 0.03 dB, and with no difference at all for most files. The peaks agree too, except
 * that rsgain caps a peak past full scale at 1.0 and this keeps it as measured.
 *
 * The momentary loudness prints to standard output, and FFmpeg's log goes to standard error with the
 * level of each line in front, so errors while decoding are counted apart from the filters' report.
 */
class LoudnessMeter
{
    /** The rate `ebur128` measures at, and the frames that make one 100-millisecond step. */
    private const int RATE = 48000;

    private const int STEP_SAMPLES = 4800;

    /** The blocks before the first whole 400-millisecond block. */
    private const int PARTIAL_BLOCKS = 3;

    /** Room for the momentary loudness of a day of audio, about 50 MB of lines. */
    private const int MAX_OUTPUT_BYTES = 134217728;

    /** What FFmpeg says of a decoder that names no channel layout, which needs one named. */
    private const string UNKNOWN_LAYOUT = 'Unknown channel layouts not supported';

    public function __construct(
        private readonly CommandRunner $runner,
        private readonly ToolPathResolver $toolPaths,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The loudness of the first audio track of a file.
     *
     * @return Result<LoudnessReading>
     */
    public function measure(string $path): Result
    {
        $run = $this->run($path, null);
        if (is_string($run) && str_contains($run, self::UNKNOWN_LAYOUT)) {
            $layout = self::guessedLayout($run);
            $run = $layout === null ? $run : $this->run($path, $layout);
        }
        if ($run instanceof Result) {
            return Result::commandFailure('FFmpeg did not finish measuring the loudness of ' . LogText::path($path), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class))->withCause($run);
        }
        if (is_string($run)) {
            return Result::commandFailure('FFmpeg could not measure the loudness of ' . LogText::path($path) . ': ' . self::firstError($run), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject($run, '', LogLevel::Debug);
    }

    /**
     * The reading, FFmpeg's log when it failed, or the failure of a command a time limit ended.
     *
     * @return LoudnessReading|string|Result<null>
     */
    private function run(string $path, ?string $layout): LoudnessReading|string|Result
    {
        $chain = 'aformat=sample_fmts=dbl,'
            . 'astats=measure_perchannel=none:measure_overall=Peak_level,'
            . 'aresample=' . self::RATE . ($layout === null ? '' : ':ochl=' . $layout) . ','
            . 'asetnsamples=n=' . self::STEP_SAMPLES . ':p=0,'
            . 'astats=measure_perchannel=none:measure_overall=Number_of_samples,'
            . 'ebur128=metadata=1,'
            // The quotes keep the colon of `pipe:1` from reading as the next option.
            . "ametadata=mode=print:key=lavfi.r128.M:file='pipe\\:1'";
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-nostdin', '-hide_banner', '-nostats', '-loglevel', 'level+info')
            ->with('-i', WindowsLongPath::forToolArgument($path))
            ->with('-map', '0:a:0', '-vn', '-sn', '-dn', '-af', $chain, '-f', 'null', '-');
        $result = $this->runner->run($command, logDebug: false, maxOutputBytes: self::MAX_OUTPUT_BYTES);
        $stdout = $this->runner->stdout();
        $output = $this->runner->output();
        $this->runner->clearOutput();
        $result->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure() && WorkStops::in($result) !== null) {
            return $result;
        }
        if ($result->isFailureOrNoOp()) {
            return $output !== '' ? $output : $result->getMessage();
        }

        return self::reading($stdout, $output) ?? 'FFmpeg gave no loudness for the file';
    }

    /**
     * The reading from FFmpeg's standard output and its log, or null when the log gives no peak or
     * no sample count.
     */
    private static function reading(string $stdout, string $log): ?LoudnessReading
    {
        if (preg_match('/\[Parsed_astats_1 @ [^\]]+\] (?:\[info\] )?Peak level dB:\s*(-?inf|-?[0-9.]+)/', $log, $peak) !== 1
            || preg_match('/\[Parsed_astats_4 @ [^\]]+\] (?:\[info\] )?Number of samples:\s*([0-9]+)/', $log, $samples) !== 1) {
            return null;
        }
        $whole = intdiv((int) $samples[1], self::STEP_SAMPLES);
        preg_match_all('/^lavfi\.r128\.M=(-?inf|nan|-?[0-9.]+)\s*$/m', $stdout, $values);
        $blocks = [];
        foreach (array_slice($values[1], self::PARTIAL_BLOCKS, max(0, $whole - self::PARTIAL_BLOCKS)) as $value) {
            $blocks[] = is_numeric($value) ? (float) $value : -INF;
        }
        $peakDb = $peak[1];
        $errors = preg_match_all('/\[(?:error|fatal)\]/', $log);

        return new LoudnessReading($blocks, is_numeric($peakDb) ? 10 ** ((float) $peakDb / 20) : 0.0, $errors === false ? 0 : $errors);
    }

    /** The layout FFmpeg guessed for a decoder that named none, or the one its channel count names. */
    private static function guessedLayout(string $log): ?string
    {
        if (preg_match('/Guessed Channel Layout: ([a-z0-9.()]+)/', $log, $guess) === 1) {
            return $guess[1];
        }
        if (preg_match('/Audio: [^,]+, \d+ Hz, (mono|stereo|[0-9.]+(?:\(side\))?)[,\s]/', $log, $named) === 1) {
            return $named[1];
        }

        return null;
    }

    /** The first error line of FFmpeg's log, for a report, or its last line when it has none. */
    private static function firstError(string $log): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $log)), static fn(string $line): bool => $line !== ''));
        foreach ($lines as $line) {
            if (preg_match('/\[(?:error|fatal)\]\s*(.+)$/', $line, $error) === 1) {
                return $error[1];
            }
        }

        return $lines === [] ? 'no reason given' : $lines[count($lines) - 1];
    }
}
