<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Config\Model\MediaKind;
use App\Library\Rename\ArrNameFormatter;
use App\Library\Rename\FilenameTemplate;
use App\Library\Rename\FilenameTemplateEngine;
use App\Library\Rename\TemplateContext;
use PHPUnit\Framework\TestCase;

/** Holds parsed template boundaries, scalar formatting, and Unicode filename cleanup. */
final class FilenameTemplateEngineTest extends TestCase
{
    /** Parsed templates retain escaped braces and literal boundaries. */
    public function testParsedRenderingRetainsLiteralAndEscapedParts(): void
    {
        $source = '{{{Series Title}}} end';
        $context = new TemplateContext(['seriestitle' => 'Title']);
        $parts = FilenameTemplateEngine::parseParts($source);

        self::assertSame(['escape', 'naming', 'escape', 'literal'], array_column($parts, 'kind'));
        self::assertSame(['{{', '{Series Title}', '}}', ' end'], array_column($parts, 'raw'));
        self::assertNull(FilenameTemplateEngine::skipReason(FilenameTemplate::parse($source), $context));
        self::assertSame('{Title} end', FilenameTemplateEngine::renderParsed(FilenameTemplate::parse($source), $context)->stem);
        self::assertSame([], FilenameTemplateEngine::parseParts(''));
        self::assertSame(['naming'], array_column(FilenameTemplateEngine::parseParts('{Series Title}'), 'kind'));
    }

    /**
     * A separator replaces the spaces before the colon is cleaned, in Sonarr's order. Its
     * ReplaceToken swaps the spaces, then calls CleanFileName, whose Smart colon replacement
     * turns a colon with no space after it into a dash. The clean title drops the colon first.
     */
    public function testASeparatedTitleWithAColonIsNamedAsSonarrNamesIt(): void
    {
        $title = 'Missing: Dead or Alive?';
        $context = new TemplateContext([
            'seriestitle' => $title,
            'seriescleantitle' => ArrNameFormatter::cleanTitle($title),
        ]);

        self::assertSame('Missing - Dead or Alive!', FilenameTemplateEngine::render('{Series Title}', $context)->stem);
        self::assertSame('Missing-.Dead.or.Alive!', FilenameTemplateEngine::render('{Series.Title}', $context)->stem);
        self::assertSame('Missing-_Dead_or_Alive!', FilenameTemplateEngine::render('{Series_Title}', $context)->stem);
        self::assertSame('Missing.Dead.or.Alive', FilenameTemplateEngine::render('{Series.CleanTitle}', $context)->stem);
    }

    /**
     * A token in all capitals or in all lowercase changes the letters Sonarr changes, such as the
     * one in `Café`, and leaves the ones it leaves, such as `ß` and the Turkish `İ` and `ı`.
     */
    public function testTheCaseOfATokenChangesTheLettersSonarrChanges(): void
    {
        $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/sonarr-token-case.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($fixture);
        /** @var list<array{title: string, upper: string, lower: string}> $cases */
        $cases = $fixture['cases'];
        self::assertGreaterThan(100, count($cases));
        foreach ($cases as $case) {
            $context = new TemplateContext(['episodetitle' => $case['title']]);
            self::assertSame('x' . $case['upper'], FilenameTemplateEngine::render('x{EPISODE TITLE}', $context)->stem);
            self::assertSame('x' . $case['lower'], FilenameTemplateEngine::render('x{episode title}', $context)->stem);
            self::assertSame('x' . $case['title'], FilenameTemplateEngine::render('x{Episode Title}', $context)->stem);
        }
    }

    /**
     * A length in a token cuts a title where Sonarr and Radarr cut it: a title of more characters is
     * cut to as many bytes, its three dots included, and an episode title of more bytes is.
     */
    public function testALengthCutsATitleWhereSonarrAndRadarrCutIt(): void
    {
        /** @var list<array{app: string, token: string, key: string, value: string, written: string}> $cases */
        $cases = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/title-token-cuts.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertGreaterThan(100, count($cases));
        $wrong = [];
        foreach ($cases as $case) {
            $written = FilenameTemplateEngine::render('x[' . $case['token'] . ']x', new TemplateContext([$case['key'] => $case['value']]))->stem;
            if ($written !== 'x[' . $case['written'] . ']x') {
                $wrong[] = $case['app'] . ' ' . $case['token'] . ' ' . $case['value'] . ' => ' . $written . ' and not ' . $case['written'];
            }
        }
        self::assertSame([], $wrong);
    }

    /** Rendered tokens honor Unicode lengths and remove invalid filename characters. */
    public function testMetadataTokensRespectFormattingAndFilenameCleanup(): void
    {
        foreach ([
            ['{seriestitle}', 'MiXeD', 'mixed'],
            ['{Series Title:0}', 'abcdef', 'abcdef'],
            ['{Series Title:3}', 'abcdef', '...'],
            ['{Series Title:4}', 'abcdef', 'a...'],
            ['{Series Title:-4}', 'abcdef', '...f'],
            ['{Series Title:5}', 'éà中好文名', 'é...'],
            ['{Series Title:3}', 'éà中', 'éà中'],
            ['{Series Title:x0}', 'abcdef', 'abcdef'],
            ['{Series Title:0x}', 'abcdef', 'abcdef'],
            ['{Series Title:4x}', 'abcdef', 'abcdef'],
            ['{Series Title:x4}', 'abcdef', 'abcdef'],
            ['{Series Title}', 'Name:Part', 'Name-Part'],
            ['{Series Title}', 'Name<Part>?"*|', 'NamePart!'],
            ['X{Series Title}Y', ' .Name ', 'XNameY'],
            ['{EDITION-{Edition Tags}}', 'IMAX', '{edition-IMAX}'],
            ['{edition-{Edition Tags}}', 'Cut:stream<x>|y?*', '{edition-Cut-streamxy!-}'],
            ['{edition-{Edition Tags}}', '../../Extended', '{edition-+.+Extended}'],
            ['{edition-{Edition Tags}}', 'Director\'s "Cut"', '{edition-Director\'s Cut}'],
        ] as [$template, $value, $expected]) {
            $context = new TemplateContext(['seriestitle' => $value, 'editiontags' => $value]);
            $result = FilenameTemplateEngine::render($template, $context);
            self::assertFalse($result->isSkip(), $template);
            self::assertSame($expected, $result->stem, $template);
        }
    }

    /** One episode remains supported and only all-zero formatters request padding. */
    public function testEpisodeCountBoundaryAndNonPaddingFormatters(): void
    {
        foreach ([0, 1] as $count) {
            $context = new TemplateContext(['episode' => 7, 'entry.count' => $count], MediaKind::Series);
            self::assertSame('7', FilenameTemplateEngine::render('{Episode:0x}', $context)->stem);
            self::assertSame('7', FilenameTemplateEngine::render('{Episode:x0}', $context)->stem);
        }
        $result = FilenameTemplateEngine::render('{Episode}', new TemplateContext(['episode' => 7, 'entry.count' => 2], MediaKind::Series));
        self::assertTrue($result->isSkip());
        self::assertNull($result->stem);
    }

    /** A field stripped to an empty filename does not count as resolved metadata. */
    public function testFieldTokensRemoveInvalidCharactersBeforeCountingAResolution(): void
    {
        $context = new TemplateContext(['title.title' => 'Name:Part']);
        self::assertSame('Name-Part', FilenameTemplateEngine::render('{title.title}', $context)->stem);

        $result = FilenameTemplateEngine::render('{title.title}', new TemplateContext(['title.title' => '<>']));
        self::assertTrue($result->isSkip());
        self::assertNull($result->stem);
        self::assertSame('Name - End', FilenameTemplateEngine::clean(' Name - - End '));
    }

    /** A template names the library fields of its `{group.field}` tokens once each, and nothing else. */
    public function testATemplateNamesTheFieldsOfItsFieldTokens(): void
    {
        self::assertSame(
            ['themoviedb_title.title', 'video.height'],
            FilenameTemplate::parse('{Series Title} {themoviedb_title.title} {-video.height} [{themoviedb_title.title}] {{x}}')->fieldKeys(),
        );
        self::assertSame([], FilenameTemplate::parse('{Series Title} - S{season:00}E{episode:00}')->fieldKeys());
    }
}
