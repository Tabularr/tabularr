<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction\Matroska;

use App\MediaProcessing\Subtitles\Extraction\Matroska\MkvExtractLanguage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The code on a VobSub `.idx` file's `id:` line is the one mkvextract writes, and a tag whose code
 * the table is not sure of answers null, so the reader leaves the track to mkvextract.
 */
final class MkvExtractLanguageTest extends TestCase
{
    /** @return iterable<string, array{string|null, string|null, string|null}> */
    public static function tags(): iterable
    {
        yield 'no element at all reads as English' => [null, null, 'en'];
        yield 'an ISO 639-2 code with a two-letter code' => [null, 'fre', 'fr'];
        yield 'a terminology code' => [null, 'deu', 'de'];
        yield 'a code with no two-letter code' => [null, 'und', 'und'];
        yield 'the IETF tag comes before the Language element' => ['pt-BR', 'por', 'pt'];
        yield 'a script and a region' => ['zh-Hant-TW', 'chi', 'zh'];
        yield 'a numeric region' => ['es-419', 'spa', 'es'];
        yield 'case does not matter' => ['EN-gb', null, 'en'];
        yield 'a retired code mkvtoolnix still reads' => ['iw', null, 'he'];
        yield 'a retired three-letter code' => [null, 'mol', 'ro'];
        yield 'a code for local use' => [null, 'qaa', null];
        yield 'a code the two versions name differently' => [null, 'bih', null];
        yield 'a variant' => ['de-CH-1996', 'ger', null];
        yield 'an extended language' => ['zh-yue', 'chi', null];
        yield 'a grandfathered tag' => ['i-klingon', null, null];
        yield 'private use' => ['x-lab', null, null];
        yield 'an empty element' => ['', 'eng', null];
    }

    #[DataProvider('tags')]
    public function testTheCodeIsTheOneMkvextractWritesOrNull(?string $ietf, ?string $language, ?string $code): void
    {
        self::assertSame($code, MkvExtractLanguage::idxCode($ietf, $language));
    }
}
