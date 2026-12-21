<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRedactor;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;

/**
 * Finds the black-screen intervals in a video, which is where a multi-episode
 * file is cut. Runs ffmpeg's blackdetect filter through the sanctioned
 * {@see CommandRunner} adapter and parses the intervals out of its output.
 *
 * The detection is a PHP port of ffmpeg-black-split,
 * https://github.com/slhck/ffmpeg-black-split, MIT licensed, Copyright (c) 2022-2024
 * Werner Robitza. Its notice is in THIRD-PARTY-NOTICES.txt.
 */
final class BlackScreenDetector
{
    /** Parses ffmpeg blackdetect filter stderr output:
     *    black_start:10.5 black_end:12.3 black_duration:1.8 */
    private const string RE_BLACK = '/black_start:(\S+).black_end:(\S+).black_duration:\S+/';

    public function __construct(
        private readonly CommandRunner     $execCommand,
        private readonly ResultHandler   $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly ToolPathResolver $toolPaths,
    ) {}

    /**
     * Detect all black-screen intervals inside a video file.
     *
     * @param string $file Full path to the video.
     * @param SplitOptions $options Per-run options.
     * @param float|null $start Optional start time in seconds (seek start).
     * @param float|null $end Optional end time in seconds (absolute time). If both $start and $end provided,
     *                                    duration = $end - $start and is passed to ffmpeg as -t (after -i).
     * @param float|null $downscaleFactor Optional downscale factor, where 2 means width/2. Null or 1 does not scale.
     * @return Result<list<array{start:float, end:float, middle:float, duration:float}>>
     */
    public function detectBlackScreens(
        string       $file,
        SplitOptions $options,
        ?float       $start = null,
        ?float       $end = null,
        ?float       $downscaleFactor = null,
    ): Result {
        if (!file_exists(WindowsLongPath::forPhp($file))) {
            return Result::fileNotFoundFailure('File not found: ' . LogText::path($file));
        }

        $cmd = $this->toolPaths->commandLine(ExternalTool::Ffmpeg);

        // A given $start uses input seek, which is a fast container-level seek.
        if ($start !== null && $start > 0.0) {
            $cmd = $cmd->with('-ss', (string) $start);
        }

        $cmd = $cmd->with('-i', $file);

        // Both ends given, with start before end, becomes a duration passed as -t.
        if ($start !== null && $end !== null && $end > $start) {
            $duration = $end - $start;
            $cmd = $cmd->with('-t', (string) $duration);
        } elseif ($start === null && $end !== null) {
            // An end with no start becomes -to, an absolute timestamp.
            $cmd = $cmd->with('-to', (string) $end);
        }

        // Build the filtergraph: optionally downscale, then blackdetect.
        $vfParts = [];
        if ($downscaleFactor !== null && $downscaleFactor > 1.0) {
            // Shrink by the factor and keep the aspect: scale=iw/FACTOR:-1
            $vfParts[] = 'scale=iw/' . (int) $downscaleFactor . ':-1';
        }

        // blackdetect options.
        $vfParts[] = 'blackdetect=d=' . $options->blackMinDuration
            . ':pic_th=' . $options->blackPictureRatio
            . ':pix_th=' . $options->blackPixelLuminance;

        $cmd = $cmd
            ->with('-vf', implode(',', $vfParts))
            ->with('-an', '-f', 'null', '-');

        if ($options->debug) {
            $this->logger->debug(CommandRedactor::redact($cmd->render()), LogChannel::COMMAND);
        }

        // blackdetect reports on stderr, and CommandRunner merges stdout and stderr, so
        // the command needs no shell-level '2>&1'.
        $execResult = $this->execCommand->run($cmd)->log($this->resultHandler, __METHOD__);
        if ($execResult->isFailure()) {
            return Result::commandFailure('Black-screen detection failed: ' . $execResult->getMessage())->withCause($execResult);
        }

        preg_match_all(self::RE_BLACK, $this->execCommand->output(), $matches, PREG_SET_ORDER);

        $results = array_map(static function (array $m): array {
            $s = (float) $m[1];
            $e = (float) $m[2];
            return ['start' => $s, 'end' => $e, 'middle' => ($s + $e) / 2.0, 'duration' => $e - $s];
        }, $matches);

        // With -ss before -i the times are relative to the seek start, so a caller-supplied
        // $start is added back to every time to make them absolute.
        if ($start !== null && $start > 0.0) {
            foreach ($results as &$r) {
                $r['start'] += $start;
                $r['end'] += $start;
                $r['middle'] += $start;
            }
            unset($r);
        }

        return Result::successWithArray($results, 'Detected ' . CountFormatter::withNoun(count($results), 'black screen', 'black screens') . '.', LogLevel::Debug);
    }
}
