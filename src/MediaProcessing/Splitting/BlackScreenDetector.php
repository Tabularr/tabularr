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
     * @param float|null $end Optional end time in seconds (absolute time).
     * @param float|null $downscaleFactor Optional downscale factor, where 2 means width/2. Null or 1 does not scale.
     * @param float|null $readFrom Where FFmpeg is sought to, at or before `$start`, as {@see SplitCutFinder} finds it,
     *                             because a seek can land past its time. Null seeks to `$start` itself.
     * @return Result<list<array{start:float, end:float, middle:float, duration:float}>>
     */
    public function detectBlackScreens(
        string       $file,
        SplitOptions $options,
        ?float       $start = null,
        ?float       $end = null,
        ?float       $downscaleFactor = null,
        ?float       $readFrom = null,
    ): Result {
        if (!file_exists(WindowsLongPath::forPhp($file))) {
            return Result::fileNotFoundFailure('File not found: ' . LogText::path($file));
        }

        $cmd = $this->toolPaths->commandLine(ExternalTool::Ffmpeg);

        // An input seek is a fast container-level seek, and every time FFmpeg gives counts from it.
        $sought = max(0.0, min($readFrom ?? INF, $start ?? 0.0));
        if ($sought > 0.0) {
            $cmd = $cmd->with('-ss', (string) $sought);
        }

        $cmd = $cmd->with('-i', $file);

        if ($end !== null && $end > ($start ?? 0.0)) {
            $cmd = $cmd->with('-t', (string) round($end - $sought, 6));
        }

        // Build the filtergraph: leave out what comes before the window, optionally downscale, then
        // blackdetect.
        $vfParts = SearchWindow::filters($start ?? 0.0, $end, $sought);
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
            // The sound is copied to nowhere rather than left out, because in an MPEG transport stream
            // FFmpeg counts its times from the start of the tracks it reads, and the sound can start
            // before the video.
            ->with('-map', '0:V:0', '-map', '0:a?', '-c:a', 'copy', '-f', 'null', '-');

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

        // With -ss before -i the times count from the seek, which is added back to each.
        if ($sought > 0.0) {
            foreach ($results as &$r) {
                $r['start'] += $sought;
                $r['end'] += $sought;
                $r['middle'] += $sought;
            }
            unset($r);
        }

        return Result::successWithArray($results, 'Detected ' . CountFormatter::withNoun(count($results), 'black screen', 'black screens') . '.', LogLevel::Debug);
    }
}
