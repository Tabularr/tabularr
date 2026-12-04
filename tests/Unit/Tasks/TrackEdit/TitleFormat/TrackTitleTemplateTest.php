<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\TitleFormat;

use App\Tasks\TrackEdit\TitleFormat\TrackTitleTemplate;
use PHPUnit\Framework\TestCase;

/**
 * Parser-facing helpers on the renderer. Render itself is covered by the shared
 * parity fixture ({@see TitleFormatParityTest}).
 */
final class TrackTitleTemplateTest extends TestCase
{
    public function testWhitespaceAlternativeFallsThroughAndPlainTextIsTrimmed(): void
    {
        self::assertSame('English', TrackTitleTemplate::render('{properties|language_name}', ['properties' => '  ', 'language_name' => 'English']));
        self::assertSame('Dialogue', TrackTitleTemplate::clean('  Dialogue  '));
    }

    public function testTokenIdsFlattensOrChainsAndKeepsSeparateBracePairsApart(): void
    {
        self::assertSame(
            ['properties', 'language_name', 'codec'],
            TrackTitleTemplate::tokenIds('{properties|language_name} ({codec})'),
        );
        self::assertSame(
            ['properties', 'language_name'],
            TrackTitleTemplate::tokenIds('{properties}|{language_name}'),
        );
        self::assertSame(
            ['properties', 'language_name'],
            TrackTitleTemplate::tokenIds('{properties | language_name}'),
        );
        self::assertSame([], TrackTitleTemplate::tokenIds('SDH'));
    }
}
