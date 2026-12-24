<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../tools/export-subtitle-languages.php';

/** Holds the languages the manual and the document say Tabularr reads to the ones the detector reads. */
final class SubtitleLanguagesPageTest extends TestCase
{
    private const string REPOSITORY = __DIR__ . '/../../..';

    public function testEachPageListsTheLanguagesTheDetectorReads(): void
    {
        foreach (SUBTITLE_LANGUAGES_FILES as $file) {
            $text = (string) file_get_contents(self::REPOSITORY . '/' . $file);

            self::assertSame(1, substr_count($text, SUBTITLE_LANGUAGES_LEAD), $file);
            self::assertSame(subtitle_languages_text($text), $text, "$file is stale. Run:\n    php tools/export-subtitle-languages.php\n");
        }
    }

    public function testTheListNamesEveryLanguageInWords(): void
    {
        $line = subtitle_languages_line();

        self::assertStringContainsString(' Afrikaans, ', $line);
        self::assertStringContainsString(' Bosnian, ', $line);
        self::assertStringEndsWith(', and Yiddish.', $line);
        self::assertDoesNotMatchRegularExpression('/\b[A-Z]{2}\b/', $line);
    }
}
