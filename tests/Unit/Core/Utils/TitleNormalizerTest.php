<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\TitleNormalizer;
use PHPUnit\Framework\TestCase;

final class TitleNormalizerTest extends TestCase
{
    public function testLowercasesAscii(): void
    {
        self::assertSame('the office', TitleNormalizer::normalize('The Office'));
    }

    public function testFoldsDiacritics(): void
    {
        self::assertSame('amelie', TitleNormalizer::normalize('Amélie'));
        self::assertSame('motorhead', TitleNormalizer::normalize('Motörhead'));
    }

    public function testCollapsesWhitespace(): void
    {
        self::assertSame('a b c', TitleNormalizer::normalize("  a   b\tc  "));
    }

    public function testEmptyInputReturnsEmpty(): void
    {
        self::assertSame('', TitleNormalizer::normalize(''));
        self::assertSame('', TitleNormalizer::normalize('   '));
    }

    public function testSearchTermFoldsSameAsStoredTitle(): void
    {
        // The whole point: a folded search term must equal the folded title so
        // '%term%' LIKE matching works diacritic-insensitively.
        $storedKey = TitleNormalizer::normalize('Amélie Poulain');
        $searchKey = TitleNormalizer::normalize('amelie');

        self::assertStringContainsString($searchKey, $storedKey);
    }

    /**
     * The folded key has no surrounding whitespace. Collapsing runs of whitespace to a
     * single space leaves the leading and trailing ones as single spaces, so the final
     * trim is the only thing that makes ' Amélie ' and 'Amelie' the same search key.
     */
    public function testTheFoldedKeyIsTrimmed(): void
    {
        self::assertSame('amelie', TitleNormalizer::normalize('  Amélie  '));
        self::assertSame('the show', TitleNormalizer::normalize("\t The   Show \n"));
    }
}
