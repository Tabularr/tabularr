<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRedactor;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;

/**
 * Finds the weaker signs of a cut in one search window of a multi-episode file, which
 * {@see SplitCutFinder} reads only where the window holds no black screen and no chapter mark.
 *
 * One FFmpeg run over the window reads two things. A nearly black screen is a stretch that
 * blackdetect finds with looser thresholds than the task's own, such as a dark gray card or a
 * black screen that carries a logo. A scene change during a silence is a change of picture that
 * scdet scores at 20 or more while silencedetect hears quiet, which is how one cartoon often hands
 * over to the next with no black between them. A nearly black screen marks a break only during a
 * silence too, because one heard over sound is most often a dark scene inside an episode, but in a
 * file with no sound, which has no silence, every one does. Either is weaker evidence than a black
 * screen, so a cut taken from one is unsure.
 */
final class FaintCutDetector
{
    /** The blackdetect thresholds of a nearly black screen: shortest stretch, share of dark pixels, and darkness. */
    private const string BLACK_FILTER = 'blackdetect=d=0.04:pic_th=0.9:pix_th=0.15';

    /** The least scdet score of a scene change. */
    private const string SCENE_FILTER = 'scdet=threshold=20';

    /** A silence is a quarter of a second or more under -45 dB. */
    private const string SILENCE_FILTER = 'silencedetect=noise=-45dB:d=0.25';

    /** How far a scene change or a nearly black screen may lie outside a silence and still count as during it, in seconds. */
    private const float SILENCE_MARGIN_SECONDS = 0.3;

    private const string RE_BLACK = '/black_start:(\S+).black_end:(\S+).black_duration:\S+/';
    private const string RE_SCENE = '/lavfi\.scd\.score:\s*([0-9.]+),\s*lavfi\.scd\.time:\s*([0-9.]+)/';
    private const string RE_NO_SCENE_FILTER = "/No such filter: '?scdet/";
    private const string RE_SILENCE = '/silence_(start|end):\s*(-?[0-9.]+)/';

    /** A sound track in the list of streams FFmpeg prints before it runs the filters. */
    private const string RE_SOUND = '/^\s*Stream #\d+:\d+\S*: Audio: /m';

    public function __construct(
        private readonly CommandRunner $execCommand,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly ToolPathResolver $toolPaths,
    ) {}

    /**
     * The nearly black screens and the scene changes during a silence between two times.
     *
     * @param int $downscaleFactor how many times smaller each frame is read, where 1 reads it whole
     * @param float|null $readFrom where FFmpeg is sought to, at or before `$start`, as {@see SplitCutFinder} finds it,
     *                             because a seek can land past its time, or null to seek to `$start` itself
     * @return Result<FaintCuts>
     */
    public function detect(string $file, float $start, float $end, int $downscaleFactor, bool $debug = false, ?float $readFrom = null): Result
    {
        $sought = max(0.0, min($readFrom ?? $start, $start));
        $length = max(0.0, round($end - $sought, 6));

        $video = SearchWindow::filters($start, $end, $sought);
        if ($downscaleFactor > 1) {
            $video[] = 'scale=iw/' . $downscaleFactor . ':-1';
        }
        $video[] = self::BLACK_FILTER;
        $video[] = self::SCENE_FILTER;

        // Input seek is fast, and every time FFmpeg reports counts from the seek, which is added
        // back to each. The sound before the window is heard too, because a silence there that runs
        // into the window is during its first pictures all the same. A file with no sound has no
        // silence, so it gets no scene change.
        $cmd = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->withWhen($sought > 0.0, '-ss', (string) $sought)
            ->with('-i', $file)
            ->with('-t', (string) $length)
            ->with('-sn', '-dn')
            ->with('-vf', implode(',', $video))
            ->with('-af', self::SILENCE_FILTER)
            ->with('-f', 'null', '-');
        if ($debug) {
            $this->logger->debug(CommandRedactor::redact($cmd->render()), LogChannel::COMMAND);
        }

        $run = $this->execCommand->run($cmd)->log($this->resultHandler, __METHOD__);
        if ($run->isFailure()) {
            $message = 'The search for nearly black screens and scene changes failed: ' . $run->getMessage();

            return preg_match(self::RE_NO_SCENE_FILTER, $this->execCommand->output()) === 1
                ? Result::commandFailure($message)->withCause($run)->withFailureReason(FaintSearchFailure::NoSceneFilter)
                : Result::commandFailure($message)->withCause($run);
        }
        $output = $this->execCommand->output();

        $blacks = [];
        preg_match_all(self::RE_BLACK, $output, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $blacks[] = [$sought + (float) $match[1], $sought + (float) $match[2]];
        }

        // A silence still running when the window ends lasts to the window's end.
        $silences = [];
        $opened = null;
        preg_match_all(self::RE_SILENCE, $output, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            if ($match[1] === 'start') {
                $opened = max(0.0, (float) $match[2]);
            } elseif ($opened !== null) {
                $silences[] = [$opened, (float) $match[2]];
                $opened = null;
            }
        }
        if ($opened !== null) {
            $silences[] = [$opened, $length];
        }

        $scenes = [];
        preg_match_all(self::RE_SCENE, $output, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $time = (float) $match[2];
            if (self::inASilence($time, $time, $silences)) {
                $scenes[] = $sought + $time;
            }
        }

        // The window's times are from the seek, as the silences' are, so each stretch is compared
        // with them as they are.
        $sound = preg_match(self::RE_SOUND, $output) === 1;
        $silentBlacks = array_values(array_filter(
            $blacks,
            static fn(array $black): bool => !$sound || self::inASilence($black[0] - $sought, $black[1] - $sought, $silences),
        ));

        return Result::successWithObject(
            new FaintCuts($blacks, $scenes, $silentBlacks),
            self::foundLine(count($blacks), count($silentBlacks), count($scenes)),
            LogLevel::Debug,
        );
    }

    /**
     * Whether the stretch from `$from` to `$to` meets one of the silences, each widened by the
     * margin a scene change is given.
     *
     * @param list<array{float, float}> $silences
     */
    private static function inASilence(float $from, float $to, array $silences): bool
    {
        foreach ($silences as [$silenceStart, $silenceEnd]) {
            if ($to >= $silenceStart - self::SILENCE_MARGIN_SECONDS && $from <= $silenceEnd + self::SILENCE_MARGIN_SECONDS) {
                return true;
            }
        }

        return false;
    }

    /** The line of the nearly black screens and scene changes found, and how many of each meet a silence. */
    private static function foundLine(int $blacks, int $silentBlacks, int $scenes): string
    {
        return sprintf('Found %s during a silence or in a file with no sound, out of %s in all, and %s during a silence.', CountFormatter::withNoun($silentBlacks, 'nearly black screen', 'nearly black screens'), CountFormatter::format($blacks), CountFormatter::withNoun($scenes, 'scene change', 'scene changes'));
    }
}
