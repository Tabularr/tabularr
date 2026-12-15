<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\Json;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Filter\FilterCondition;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNamer;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * The same language values through each of the five places that normalize a language code, as
 * `tests/Fixtures/language-code-table.json` records them, so a change to any of them shows as a
 * changed cell of the table rather than as a filter that quietly stops finding a track.
 *
 * The table holds the disagreements a person can see, which stand until someone decides how to
 * settle them: a subtitle file named with `pob` reads as `pt` and one named with `enm` as no
 * language. One named with `ice` reads as none on purpose, because `Black.Ice.srt` is a title. A cell that changes on purpose changes in the fixture in the same commit.
 */
final class LanguageCodeTableTest extends TestCase
{
    public function testEachNormalizerGivesTheRecordedAnswer(): void
    {
        $text = file_get_contents(dirname(__DIR__, 3) . '/Fixtures/language-code-table.json');
        self::assertNotFalse($text);
        $expected = Json::decodeObjectOrEmpty($text);
        self::assertCount(16, $expected);

        $utils = new LanguageUtils();
        $matcher = new LanguageMatcher($utils);
        $parser = new SubtitleNameParser($utils);
        $tracks = new TrackLanguageNormalizer($utils);
        $equals = FilterCondition::parse('Audio.Language = en');
        $contains = FilterCondition::parse('Audio.Language ~ en');

        foreach (array_keys($expected) as $input) {
            $input = (string) $input;
            $actual = [
                'LanguageUtils::normalizeToIso2' => $utils->normalizeToIso2($input),
                'LanguageUtils::wholeTag' => $utils->wholeTag($input),
                'LanguageMatcher matches [en]' => $matcher->matches($input, ['en']),
                'LanguageMatcher [input] matches eng' => $matcher->matches('eng', [$input]),
                'FilterCondition::normalizeLanguage' => FilterCondition::normalizeLanguage($input),
                'filter "Language = en" passes' => $equals->passes($input, $matcher),
                'filter "Language ~ en" passes' => $contains->passes($input, $matcher),
                'SubtitleFileNamer::canonicalLanguage' => SubtitleFileNamer::canonicalLanguage($parser->parse('Movie.' . ($input === '' ? '' : $input . '.') . 'srt')),
                'TrackLanguageNormalizer::normalize' => $tracks->normalize($input),
                'TrackLanguageNormalizer::comparisonTag' => $tracks->comparisonTag($input),
            ];
            self::assertSame($expected[$input], $actual, 'The answers for "' . $input . '" changed.');
        }
    }

    /** A selection and Edit Tracks count the same written forms, so a track is never Norwegian in one alone. */
    public function testASelectionAndEditTracksAgreeOnTheWrittenForms(): void
    {
        $utils = new LanguageUtils();
        $matcher = new LanguageMatcher($utils);
        $tracks = new TrackLanguageNormalizer($utils);

        foreach (['no', 'nb', 'nn', 'sv'] as $track) {
            foreach (['no', 'nb', 'nn', 'sv'] as $named) {
                self::assertSame($tracks->isNamedBy($track, $named), $matcher->matches($track, [$named]), $track . ' named by ' . $named);
            }
        }
        self::assertTrue($matcher->matches('nb', ['no']));
        self::assertTrue($matcher->matches('pob', ['pt-BR']));
        self::assertSame('pt-br', $utils->wholeTag('pob'));
        self::assertSame($tracks->comparisonTag('en-US'), $tracks->comparisonTag('en_US'));
    }
}
