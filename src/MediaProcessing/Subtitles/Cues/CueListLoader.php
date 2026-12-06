<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cues;

use App\Core\Files\TrashDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\SubtitleBytes;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;

/**
 * Reads a text subtitle into a {@see CueList} through the parser the cleaner uses.
 *
 * The text passes through {@see SubtitleTextNormalizer} first, so a legacy encoding or a
 * byte order mark reads as it does when a task opens the file. SSA is read by the ASS rule.
 */
final readonly class CueListLoader
{
    /** The extension each readable format is parsed as. */
    private const array PARSED_AS = ['srt' => 'srt', 'vtt' => 'vtt', 'ass' => 'ass', 'ssa' => 'ass'];

    public function __construct(
        private SubtitleParser $parser,
        private SubtitleTextNormalizer $normalizer,
        private CueListAdapter $adapter,
        private TaskRunFileFactory $fileFactory,
        private ResultHandler $resultHandler,
    ) {}

    /** Whether a file with this extension can be read into cues. */
    public static function canRead(string $extension): bool
    {
        return isset(self::PARSED_AS[strtolower(ltrim($extension, '.'))]);
    }

    /**
     * Reads a subtitle file. A copy in the trash is read as the format its name had.
     *
     * @return Result<CueList>
     */
    public function fromPath(string $path): Result
    {
        $extension = TrashDirectoryNames::extensionOf($path);
        if (!self::canRead($extension)) {
            return Result::invalidFileExtensionFailure('Cannot read cues from ' . LogText::name(basename($path)) . '.')->withCategory(LogCategory::forClass(self::class));
        }

        // Linux and macOS open a folder and read it as empty, where Windows refuses the open.
        $contents = SubtitleBytes::read($path);
        if ($contents === false || ($contents === '' && is_dir(WindowsLongPath::forPhp($path)))) {
            return Result::fileSystemFailure('Cannot read ' . LogText::path($path) . '.')->withCategory(LogCategory::forClass(self::class));
        }

        return $this->fromText($contents, $extension, basename($path));
    }

    /**
     * Parse subtitle text held in memory. `$name` only labels the parser's log lines.
     *
     * @return Result<CueList>
     */
    public function fromText(string $text, string $extension, string $name = 'subtitle'): Result
    {
        $parsedAs = self::PARSED_AS[strtolower(ltrim($extension, '.'))] ?? null;
        if ($parsedAs === null) {
            return Result::invalidFileExtensionFailure('Cannot read cues from a .' . $extension . ' file.')->withCategory(LogCategory::forClass(self::class));
        }

        $normalized = $this->normalizer->normalize($text, $name);
        if (trim($normalized) === '') {
            return Result::successWithObject(new CueList([]), 'The subtitle holds no text.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $file = $this->fileFactory->createSubtitleFile(pathinfo($name, PATHINFO_FILENAME) . '.' . $parsedAs);
        $file->setContents($normalized);
        $parsed = $this->parser->parseFile($file)->log($this->resultHandler, __METHOD__);
        if ($parsed->isFailure()) {
            return $parsed;
        }

        $cues = $this->adapter->fromSubtitleFile($file);

        return Result::successWithObject($cues, 'Read ' . $cues->count() . ' cues from ' . LogText::name($name) . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
