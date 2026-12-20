<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cues;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaProcessing\Subtitles\Cues\WebVttCueText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The examples in the fixture are read by tests/js/subtitle-cue-text.test.js too. */
#[CoversClass(WebVttCueText::class)]
final class WebVttCueTextTest extends TestCase
{
    #[DataProvider('shownExamples')]
    public function testACueShowsItsTextAndComesBackAsItWas(string $written, string $shown): void
    {
        self::assertSame($shown, WebVttCueText::shown($written));
        self::assertSame($shown, WebVttCueText::shown(WebVttCueText::written($shown, $shown)), 'What was written reads as the person saw it.');
    }

    #[DataProvider('writtenExamples')]
    public function testWhatAPersonTypesIsWhatTheCueHolds(string $shown, string $before, string $written): void
    {
        self::assertSame($written, WebVttCueText::written($shown, $before));
    }

    /** @return iterable<string, array{string, string}> */
    public static function shownExamples(): iterable
    {
        foreach (self::examples()['shown'] as $example) {
            yield $example['name'] => [$example['written'], $example['shown']];
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function writtenExamples(): iterable
    {
        foreach (self::examples()['written'] as $example) {
            yield $example['name'] => [$example['shown'], $example['before'], $example['written']];
        }
    }

    /** @return array{shown: list<array{name: string, written: string, shown: string}>, written: list<array{name: string, shown: string, before: string, written: string}>} */
    private static function examples(): array
    {
        $file = Json::decodeArrayOrEmpty((string) file_get_contents(dirname(__DIR__, 4) . '/Fixtures/webvtt-cue-text.json'));
        $of = static fn(mixed $row, string $name): string => is_array($row) ? Cast::toString($row[$name] ?? null) : '';

        return [
            'shown' => array_map(static fn(mixed $row): array => ['name' => $of($row, 'name'), 'written' => $of($row, 'written'), 'shown' => $of($row, 'shown')], array_values((array) ($file['shown'] ?? []))),
            'written' => array_map(static fn(mixed $row): array => ['name' => $of($row, 'name'), 'shown' => $of($row, 'shown'), 'before' => $of($row, 'before'), 'written' => $of($row, 'written')], array_values((array) ($file['written'] ?? []))),
        ];
    }
}
