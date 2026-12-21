<?php

declare(strict_types=1);

namespace App\MediaProcessing\SpokenLanguage;

use App\Config\AppDataRoot;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolAvailability;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Tools\Provisioning\ManagedToolPaths;
use App\Tools\Provisioning\ToolPackage;

/**
 * Hears which language an audio track speaks, with the speech language model a person installs on
 * Settings, Media Tools: sherpa-onnx's voice activity detector, Silero VAD, and its spoken language
 * identification with OpenAI's multilingual Whisper.
 *
 * It listens to stretches of {@see self::STRETCH_SECONDS} seconds at fixed places in the track,
 * never its start, because a film opens with music and credits, and Whisper names a language for
 * music alone, English or Latin most often. Silero VAD keeps only the speech of a stretch, and a
 * stretch with less than {@see self::MIN_SPEECH_SECONDS} seconds of it is not asked, so a stretch
 * of music or effects decides nothing. A language is heard when at least
 * {@see self::MIN_STRETCHES} stretches with speech name it and no stretch with speech names
 * another. The measurements behind each number are in the private
 * `verify/audio-language-model-and-staged-originals-2026-12-17/README.md`.
 *
 * Each stretch is cut with FFmpeg to a 16 kHz mono WAV in the data root's runtime folder, never
 * beside the video, so a dry run writes nothing into a library, and every file is deleted after.
 * The runtime folder is Tabularr's own, so nothing there needs the permissions a library's group
 * reads, and FFmpeg and sherpa-onnx create the files themselves.
 */
class SpokenLanguageListener
{
    /** How long each stretch is. Whisper hears 30 seconds at most. */
    public const int STRETCH_SECONDS = 30;

    /** Where the stretches lie, as shares of the track's length, in the order they are heard. */
    public const array PLACES = [0.3, 0.5, 0.7, 0.2, 0.4, 0.6, 0.8];

    /** The speech a stretch must hold before it is asked for its language. */
    public const float MIN_SPEECH_SECONDS = 5.0;

    /** How many stretches with speech must name the same language. */
    public const int MIN_STRETCHES = 2;

    /** The threads each program uses, which keeps a run beside the server's other work. */
    private const int THREADS = 2;

    /** How the names of the stretches in the runtime folder begin. */
    private const string FILE_PREFIX = AppDataRoot::SPOKEN_LANGUAGE_PREFIX;

    public function __construct(
        private readonly ToolPathResolver $tools,
        private readonly ToolAvailability $availability,
        private readonly CommandRunner $runner,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /** Whether the speech language model is installed and both its programs and its models are there. */
    public function isInstalled(): bool
    {
        if (!$this->availability->isAvailable(ExternalTool::SherpaVad) || !$this->availability->isAvailable(ExternalTool::SherpaLanguageId)) {
            return false;
        }
        foreach ([self::VAD_MODEL, self::WHISPER_ENCODER, self::WHISPER_DECODER] as $model) {
            if (!is_file($this->model($model))) {
                return false;
            }
        }

        return true;
    }

    /**
     * What the audio track at `$audioIndex` among the file's audio tracks speaks, which `$seconds`,
     * the file's length, places the stretches in.
     *
     * @return Result<HeardLanguage>
     */
    public function listen(string $path, int $audioIndex, float $seconds): Result
    {
        if ($seconds < self::STRETCH_SECONDS * 2) {
            return Result::successWithObject(HeardLanguage::nothing('the track is too short to hear its language reliably'), '');
        }
        // Each listen names its files apart in the runtime folder, which every install has.
        $prefix = AppDataRoot::runtimeDir() . DIRECTORY_SEPARATOR . self::FILE_PREFIX . bin2hex(random_bytes(6)) . '-';
        try {
            return $this->heardIn($prefix, $path, $audioIndex, $seconds);
        } finally {
            foreach (glob($prefix . '*.wav') ?: [] as $file) {
                @unlink($file);
            }
        }
    }

    /** @return Result<HeardLanguage> */
    private function heardIn(string $prefix, string $path, int $audioIndex, float $seconds): Result
    {
        $heard = [];
        $places = 0;
        foreach (self::PLACES as $i => $share) {
            // The first three places are always heard, and each later one only while too few
            // stretches had speech.
            if ($i >= 3 && count($heard) >= self::MIN_STRETCHES) {
                break;
            }
            $places++;
            $start = max(0.0, min($seconds - self::STRETCH_SECONDS, $seconds * $share - self::STRETCH_SECONDS / 2));
            $stretch = $prefix . $i . '.wav';
            $speech = $prefix . $i . '-speech.wav';
            $cut = $this->run($this->tools->commandLine(ExternalTool::Ffmpeg)->with(
                '-hide_banner',
                '-loglevel',
                'error',
                '-y',
                '-ss',
                sprintf('%.2F', $start),
                '-t',
                (string) self::STRETCH_SECONDS,
                '-i',
                $path,
                '-map',
                '0:a:' . $audioIndex,
                '-vn',
                '-sn',
                '-dn',
                '-ac',
                '1',
                '-ar',
                '16000',
                '-c:a',
                'pcm_s16le',
                $stretch,
            ), 'Could not cut a stretch of the track');
            if ($cut->isFailure()) {
                return $cut;
            }
            $vad = $this->run($this->tools->commandLine(ExternalTool::SherpaVad)->with(
                '--silero-vad-model=' . $this->model(self::VAD_MODEL),
                '--vad-num-threads=1',
                $stretch,
                $speech,
            ), 'Could not find the speech in a stretch of the track');
            if ($vad->isFailure()) {
                return $vad;
            }
            if (self::wavSeconds($speech) < self::MIN_SPEECH_SECONDS) {
                continue;
            }
            $named = $this->run($this->tools->commandLine(ExternalTool::SherpaLanguageId)->with(
                '--whisper-encoder=' . $this->model(self::WHISPER_ENCODER),
                '--whisper-decoder=' . $this->model(self::WHISPER_DECODER),
                '--num-threads=' . self::THREADS,
                $speech,
            ), 'Could not hear the language of a stretch of the track');
            if ($named->isFailure()) {
                return $named;
            }
            $language = self::languageIn($this->runner->output());
            if ($language === null) {
                return Result::commandFailure('The speech language model named no language for a stretch of the track.')
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $heard[] = $language;
        }

        return Result::successWithObject(self::verdict($heard, $places), '');
    }

    /**
     * The language the stretches agree on, or why there is none.
     *
     * @param list<string> $heard the language of each stretch with speech
     */
    public static function verdict(array $heard, int $places): HeardLanguage
    {
        $languages = array_values(array_unique($heard));
        if (count($languages) > 1) {
            return HeardLanguage::nothing('its stretches sounded like different languages', $heard);
        }
        if (count($heard) < self::MIN_STRETCHES) {
            return HeardLanguage::nothing(count($heard) === 0
                ? 'none of ' . $places . ' stretches of the track held enough speech'
                : 'only 1 of ' . $places . ' stretches of the track held enough speech', $heard);
        }

        return HeardLanguage::heard($languages[0], $heard);
    }

    /** The language code sherpa-onnx prints alone on the last line it writes, or null. */
    public static function languageIn(string $output): ?string
    {
        $found = null;
        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            $line = trim($line);
            if (preg_match('/^[a-z]{2,3}$/D', $line) === 1) {
                $found = $line;
            }
        }

        return $found;
    }

    /** How many seconds a 16 kHz mono 16-bit WAV holds, from the size of its data chunk, or 0 for no file. */
    public static function wavSeconds(string $path): float
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return 0.0;
        }
        try {
            $header = (string) fread($handle, 12);
            if (strlen($header) < 12 || !str_starts_with($header, 'RIFF') || substr($header, 8, 4) !== 'WAVE') {
                return 0.0;
            }
            $rate = 16000;
            $blockAlign = 2;
            while (!feof($handle)) {
                $chunk = (string) fread($handle, 8);
                if (strlen($chunk) < 8) {
                    return 0.0;
                }
                $unpacked = unpack('Vsize', substr($chunk, 4, 4));
                $size = is_array($unpacked) ? Cast::toInt($unpacked['size'] ?? 0) : 0;
                $id = substr($chunk, 0, 4);
                if ($id === 'fmt ') {
                    $format = (string) fread($handle, max(1, $size));
                    $fields = strlen($format) >= 14 ? unpack('vformat/vchannels/Vrate/Vbytes/valign', $format) : false;
                    if (is_array($fields)) {
                        $rate = max(1, Cast::toInt($fields['rate'] ?? 0));
                        $blockAlign = max(1, Cast::toInt($fields['align'] ?? 0));
                    }
                    continue;
                }
                if ($id === 'data') {
                    return $size / ($rate * $blockAlign);
                }
                fseek($handle, $size + ($size % 2), SEEK_CUR);
            }

            return 0.0;
        } finally {
            fclose($handle);
        }
    }

    private const string VAD_MODEL = 'silero_vad.onnx';
    private const string WHISPER_ENCODER = 'whisper-encoder.int8.onnx';
    private const string WHISPER_DECODER = 'whisper-decoder.int8.onnx';

    /** Where the installed package keeps one of its models. */
    private function model(string $name): string
    {
        return ManagedToolPaths::packageDir(ToolPackage::SpeechLanguageModel) . DIRECTORY_SEPARATOR . 'models' . DIRECTORY_SEPARATOR . $name;
    }

    /** @return Result<null> */
    private function run(CommandLine $command, string $failure): Result
    {
        $ran = $this->runner->run($command)->log($this->resultHandler, __METHOD__);
        if ($ran->isSuccess()) {
            return Result::success();
        }
        $this->logger->debug($failure . ': ' . $this->runner->output(), LogCategory::forClass(self::class));

        return Result::commandFailure($failure)->withCause($ran)->withCategory(LogCategory::forClass(self::class));
    }
}
