<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Parsing\VobSubIndex;

/**
 * The languages of a VobSub `.idx` that holds several, read from the file.
 *
 * A name has room for one language, so for such a file Edit Subtitles and New Subtitles go by what
 * the file says, as Embed Subtitles does. A file with one language goes by its name, as every other
 * subtitle file does.
 */
final readonly class VobSubLanguages
{
    public function __construct(
        private LanguageUtils $languages,
    ) {}

    /**
     * The lowercase two-letter code of each language of the file, each once and in the order of the
     * file. The list is empty for a file of another format, for an index with one language, and for
     * one whose languages have no code Tabularr knows, which all go by their name.
     *
     * @return Result<list<string>>
     */
    public function of(string $path): Result
    {
        if (strtolower(TempDirectoryNames::extensionOf($path)) !== 'idx') {
            return Result::successWithArray([], 'The file is no VobSub index.', LogLevel::Debug);
        }
        $index = @file_get_contents(WindowsLongPath::forPhp($path));
        if ($index === false) {
            return Result::fileSystemFailure('The languages of a VobSub file could not be read: ' . LogText::path($path))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $held = VobSubIndex::languageCodes($index);
        $codes = [];
        foreach (count($held) > 1 ? $held : [] as $code) {
            $known = $this->languages->normalizeToIso2($code);
            if ($known !== null && $this->languages->getNameFromIso2($known) !== null) {
                $codes[] = strtolower($known);
            }
        }

        return Result::successWithArray(array_values(array_unique($codes)), 'Read the languages of a VobSub file.', LogLevel::Debug);
    }
}
