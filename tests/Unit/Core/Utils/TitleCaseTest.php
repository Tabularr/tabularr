<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\TitleCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** UI title case keeps small words lowercase inside a title and keeps fixed spellings. */
final class TitleCaseTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function cases(): iterable
    {
        yield 'every ordinary word' => ['save preset', 'Save Preset'];
        yield 'small words inside' => ['copy to clipboard', 'Copy to Clipboard'];
        yield 'a long preposition' => ['load from file…', 'Load from File…'];
        yield 'a small word last' => ['used by', 'Used By'];
        yield 'a small word first' => ['in progress', 'In Progress'];
        yield 'an article after a dash' => ['Task Log - the end', 'Task Log - The End'];
        yield 'a small word after a colon' => ['Scan: a summary', 'Scan: A Summary'];
        yield 'hyphenated parts' => ['write-ahead log', 'Write-Ahead Log'];
        yield 'a small word in a compound' => ['burn-in at 480p', 'Burn-in at 480p'];
        yield 'a small word in a last compound' => ['install add-on', 'Install Add-On'];
        yield 'a part after a prefix' => ['re-read absolute numbers', 'Re-read Absolute Numbers'];
        yield 'auto, which stands alone' => ['title folder auto-expand depth', 'Title Folder Auto-Expand Depth'];
        yield 'auto with a capital left out' => ['Auto-scan Folders', 'Auto-Scan Folders'];
        yield 'a prefix before a fixed spelling' => ['re-MediaInfo', 'Re-MediaInfo'];
        yield 'a prefix before a proper noun' => ['remove non-English audio', 'Remove Non-English Audio'];
        yield 'inner capitals' => ['update MediaInfo', 'Update MediaInfo'];
        yield 'an abbreviation' => ['new API token', 'New API Token'];
        yield 'a digit' => ['convert to x265', 'Convert to x265'];
        yield 'a name that begins with a dot' => ['write .plexmatch files', 'Write .plexmatch Files'];
        yield 'a first name that begins with a dot' => ['.plexmatch files', '.plexmatch Files'];
        yield 'a sentence end is no such name' => ['one. two', 'One. Two'];
        yield 'a contraction' => ["don't convert", "Don't Convert"];
        yield 'an ampersand' => ['run & monitor', 'Run & Monitor'];
        yield 'a title-cased small word' => ['Show In Library', 'Show in Library'];
        yield 'accented letters' => ['éditer le titre', 'Éditer Le Titre'];
    }

    #[DataProvider('cases')]
    public function testApplyWritesChicagoTitleCase(string $text, string $expected): void
    {
        self::assertSame($expected, TitleCase::apply($text));
    }

    public function testHoldsOnlyForTextAlreadyInTitleCase(): void
    {
        self::assertTrue(TitleCase::holds('Copy to Clipboard'));
        self::assertTrue(TitleCase::holds('Save'));
        self::assertFalse(TitleCase::holds('Copy To Clipboard'));
        self::assertFalse(TitleCase::holds('Save preset'));
    }
}
