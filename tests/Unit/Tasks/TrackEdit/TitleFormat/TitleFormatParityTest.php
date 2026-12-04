<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\TitleFormat;

use App\Tasks\TrackEdit\TitleFormat\TrackTitleTemplate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PHP half of the shared parity fixture. The JS half (tests/js/title-template.test.js)
 * runs the exact same tests/Fixtures/title-format-parity.json cases through the JS
 * renderer. If the two implementations drift, one of the two gates goes red.
 */
final class TitleFormatParityTest extends TestCase
{
    /**
 * @param array<string, string> $context
 */
    #[DataProvider('parityCases')]
    public function testRenderMatchesFixtureExpectation(string $template, array $context, string $expected): void
    {
        $rendered = TrackTitleTemplate::render($template, $context);
        self::assertSame($expected, $rendered);
        // Rendering must be idempotent: cleaning the output again changes nothing.
        self::assertSame($expected, TrackTitleTemplate::render($rendered, $context));
    }

    /**
 * @return iterable<string, array{string, array<string, string>, string}>
 */
    public static function parityCases(): iterable
    {
        $path = dirname(__DIR__, 4) . '/Fixtures/title-format-parity.json';
        $json = file_get_contents($path);
        self::assertIsString($json, 'Could not read the title-format parity fixture.');
        /** @var array{cases: list<array{name: string, template: string, context: array<string, string>, expected: string}>} $data */
        $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $case) {
            yield $case['name'] => [$case['template'], $case['context'], $case['expected']];
        }
    }
}
