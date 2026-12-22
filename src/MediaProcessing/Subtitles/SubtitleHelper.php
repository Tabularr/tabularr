<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

use App\Config\Cli\RunOptions;
use App\Core\Files\PhpErrorMessage;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

class SubtitleHelper
{
    /** Three cues with no text, which mkvmerge and ffmpeg accept where they refuse an empty SRT file. */
    public const string PLACEHOLDER_SRT = "1\n00:00:00,000 --> 00:00:10,000\n\n"
        . "2\n00:00:10,000 --> 00:00:20,000\n\n"
        . "3\n00:00:20,000 --> 00:00:30,000\n\n";

    /** @var list<string> */
    private array $tempFiles = [];

    public function __construct(
        private readonly RunOptions      $runOptions,
        private readonly LoggerInterface $logger,
        private readonly StringUtils     $stringUtils,
    ) {}

    /**
     * Writes {@see PLACEHOLDER_SRT} into an SRT temp the app made that is empty. One that cannot
     * be read or written is a failure, because blank cues would replace the track.
     *
     * @return Result<null>
     */
    public function writePlaceholderIfEmpty(string $srtFile): Result
    {
        $size = SubtitleBytes::size($srtFile);
        if ($size->isFailure()) {
            return $size;
        }
        if ($size->getValue() > 0) {
            return Result::success();
        }

        error_clear_last();

        return @file_put_contents(WindowsLongPath::forPhp($srtFile), self::PLACEHOLDER_SRT) === strlen(self::PLACEHOLDER_SRT)
            ? Result::success()
            : Result::fileSystemFailure("The subtitle could not be written\n" . LogText::path($srtFile) . ': ' . PhpErrorMessage::last('the system gave no reason'))
                ->withCategory(LogCategory::forClass(self::class));
    }

    /** Writes {@see PLACEHOLDER_SRT} to a new scratch file under the app's temp directory, and says whether it did. */
    public function writePlaceholderScratch(string $scratchPath): bool
    {
        return @file_put_contents(WindowsLongPath::forPhp($scratchPath), self::PLACEHOLDER_SRT) !== false;
    }

    /**
     * @param string $assFile
     * @return Result<array<string, array<string, mixed>>>
     */
    public function parseAssSubtitle(string $assFile): Result
    {
        /** @var array<string, array<string, mixed>> $result */
        $result = [];
        $formatKeys = [];
        $currentSection = '';

        $read = SubtitleBytes::load($assFile);
        if ($read->isFailure()) {
            return $read;
        }
        $contents = $read->getValue();
        if ($contents === '') {
            return Result::fileSystemFailure('Could not read file: ' . LogText::path($assFile));
        }

        $contents = $this->stringUtils->removeBom($contents);
        $contents = str_replace(["\r\n", "\r"], "\n", $contents);

        $lines = explode("\n", $contents);

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            // Section headers.
            if (preg_match('/^\[(.*)]$/', $line, $matches)) {
                $currentSection = $matches[1];
                $result[$currentSection] = [];
                continue;
            }

            // Key and value pairs in Script Info.
            if ($currentSection === 'Script Info') {
                if (str_starts_with($line, ';')) {
                    $notes = (array) ($result[$currentSection]['Notes'] ?? []);
                    $notes[] = $line;
                    $result[$currentSection]['Notes'] = $notes;
                } elseif (str_contains($line, ': ')) {
                    [$key, $value] = explode(': ', $line, 2);
                    // Written straight into $result, and never through a reference bound to
                    // `$result['Script Info']`. A reference left standing turns the plain
                    // `$section = $result[$currentSection];` in the Events arm below into a
                    // write that copies the whole Events section over Script Info and
                    // discards its keys. Every real ASS file has both a `Title:` and
                    // dialogue, so both arms run on one.
                    $scriptInfo = $result[$currentSection];
                    $scriptInfo[$key] = is_numeric($value) ? (float) $value : $value;
                    $result[$currentSection] = $scriptInfo;
                }
            }

            // V4+ Styles.
            if ($currentSection === 'V4+ Styles' || $currentSection === 'V4 Styles') {
                if (str_starts_with($line, 'Format: ')) {
                    $formatKeys = array_map('trim', explode(',', substr($line, 8)));
                } elseif (str_starts_with($line, 'Style: ')) {
                    $styleData = substr($line, 7);
                    $values = array_map('trim', explode(',', $styleData));
                    $styleName = array_shift($values);
                    $styleArray = [];

                    foreach ($formatKeys as $index => $key) {
                        if ($index > 0 && isset($values[$index - 1])) {
                            $value = $values[$index - 1];
                            $styleArray[$key] = is_numeric($value) ? (float) $value : $value;
                        }
                    }
                    $result[$currentSection][$styleName] = $styleArray;
                } else {
                    $this->logger->error(LogText::path($assFile));
                    return Result::parsingFailure('Error: Can\'t figure out Style: ' . $line);
                }
            }

            // Events.
            if ($currentSection === 'Events') {
                if (str_starts_with($line, ';')) {
                    continue;
                }
                if (str_starts_with($line, 'Format: ')) {
                    $formatKeys = array_map('trim', explode(',', substr($line, 8)));
                } elseif (preg_match('/^(?:Dialogue|Comment): /', $line, $eventPrefix)) {
                    // The prefix is measured rather than assumed. `'Dialogue: '` is ten
                    // characters and `'Comment: '` is nine, so a hard-coded 10 eats the
                    // first character of a Comment's first field. With the usual
                    // `Format: Layer, …` that turns a `Comment: 1,…` into Layer `''`, read
                    // back as 0, so a commented cue with a layer stops counting as one. With
                    // a format that opens on `Start` it takes an hour off a two-digit
                    // timestamp.
                    $dialogueData = substr($line, strlen($eventPrefix[0]));
                    $values = array_map('trim', explode(',', $dialogueData, count($formatKeys)));
                    $dialogueArray = [];

                    foreach ($formatKeys as $index => $key) {
                        if (isset($values[$index])) {
                            $value = $values[$index];
                            if (is_numeric($value) && in_array($key, ['Layer', 'MarginL', 'MarginR', 'MarginV'], true)) {
                                $dialogueArray[$key] = (int) $value;
                            } else {
                                $dialogueArray[$key] = $value;
                            }
                        }
                    }
                    $events = $result[$currentSection];
                    $dialogues = (array) ($events['Dialogue'] ?? []);
                    $dialogues[] = $dialogueArray;
                    $events['Dialogue'] = $dialogues;
                    $result[$currentSection] = $events;
                } else {
                    $this->logger->error(LogText::path($assFile));
                    return Result::parsingFailure('Error: Can\'t figure out Style: ' . $line);
                }
            }
        }
        if (!$result) {
            return Result::parsingFailure('Failed to parse ASS file.');
        }

        /** @var Result<array<string, array<string, mixed>>> $resultObj */
        $resultObj = Result::successWithArray($result);
        return $resultObj;
    }

    /**
     * Deletes the extracted tracks and the temp files the run made. One that cannot be deleted is
     * logged with the reason and left, because the subtitle it was made for is already written.
     *
     * @param TaskRunFile $taskRunFile
     * @param array<int, SubtitleTrack>|SubtitleTrackCollection|null $tracks
     * @return void
     */
    public function deleteTempFiles(TaskRunFile $taskRunFile, array|SubtitleTrackCollection|null $tracks): void
    {
        // Accepts both arrays and collection objects that implement Traversable.
        foreach (($tracks ?? []) as $track) {
            $path = $track->getSubtitleFile()->getRealPath();
            $this->deleteTempFile($path);
            if (strtolower(TempDirectoryNames::extensionOf($path)) === 'idx') {
                $this->deleteTempFile(preg_replace('/\.idx$/', '.sub', $path) ?? '');
            }
        }
        // Deletes only the temp files this helper was told it created, through
        // addTempFile(). Deleting a computed getTempFile() path could unlink a temp file
        // another process is still writing to.
        foreach ($this->tempFiles as $tempFile) {
            $this->deleteTempFile($tempFile);
        }
        $this->tempFiles = [];
    }

    private function deleteTempFile(string $path): void
    {
        if ($path === '' || !file_exists(WindowsLongPath::forPhp($path))) {
            return;
        }
        if (!$this->runOptions->isRemoveTempTracks()) {
            $this->logger->verbose('Warning: cleanup is disabled for temporary file: ' . LogText::path($path));

            return;
        }
        $this->logger->verbose('Warning: deleting temporary file: ' . LogText::path($path));
        error_clear_last();
        if (!@unlink(WindowsLongPath::forPhp($path)) && file_exists(WindowsLongPath::forPhp($path))) {
            $this->logger->warning('A temporary file could not be deleted: ' . LogText::path($path) . ': ' . PhpErrorMessage::last('the system gave no reason'), LogCategory::forClass(self::class));
        }
    }

    /**
     * Takes a file off the temp files this helper deletes, because its caller keeps it, as Edit
     * Subtitle Tracks in Staged Files keeps the copy it wrote once a Staged Files row names it.
     */
    public function keepTempFile(string $file): void
    {
        $this->tempFiles = array_values(array_filter($this->tempFiles, static fn(string $path): bool => $path !== $file));
    }

    /**
     * @param string $file
     * @return void
     */
    public function addTempFile(string $file): void
    {
        $this->tempFiles[] = $file;
    }
}
