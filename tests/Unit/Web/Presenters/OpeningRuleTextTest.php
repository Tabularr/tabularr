<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Library\Extensions\OpeningRules\OpeningChoice;
use App\Library\Extensions\OpeningRules\OpeningChoiceKind;
use App\Library\Extensions\OpeningRules\OpeningRule;
use App\Web\Presenters\OpeningRuleText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OpeningRuleTextTest extends TestCase
{
    public function testAGroupReadsAsATitle(): void
    {
        self::assertSame('Video', OpeningRuleText::groupTitle('video'));
        self::assertSame('Everything Else', OpeningRuleText::groupTitle(OpeningRule::EVERYTHING_ELSE));
    }

    /** @return iterable<string, array{OpeningChoice, string}> */
    public static function sentenceProvider(): iterable
    {
        yield 'a view' => [new OpeningChoice(OpeningChoiceKind::SubtitleManager), 'Opens in Edit Subtitles.'];
        yield 'the default app' => [new OpeningChoice(OpeningChoiceKind::DefaultApp, browserFallback: OpeningChoiceKind::Preview), 'Opens in the Default App. A browser shows Preview.'];
        yield 'asking, with no view' => [new OpeningChoice(OpeningChoiceKind::Ask), 'Opens the chosen app, with Ask Each Time. A browser offers Download.'];
        yield 'a named app' => [new OpeningChoice(OpeningChoiceKind::UserApp, 'VLC', OpeningChoiceKind::SubtitleManager), 'Opens in VLC. A browser shows Edit Subtitles.'];
    }

    #[DataProvider('sentenceProvider')]
    public function testARuleReadsAsASentence(OpeningChoice $choice, string $expected): void
    {
        self::assertSame($expected, strip_tags(OpeningRuleText::sentenceHtml($choice)));
    }

    public function testAnAppNameIsEscaped(): void
    {
        $html = OpeningRuleText::sentenceHtml(new OpeningChoice(OpeningChoiceKind::UserApp, '<b>x</b>'));

        self::assertStringContainsString('<span class="option-name">&lt;b&gt;x&lt;/b&gt;</span>', $html);
    }

    public function testARuleWithExtensionsAndTheLastRuleHaveNothingToExplain(): void
    {
        self::assertSame('', OpeningRuleText::nothingLeft($this->rule('video'), ['mkv'], [], true));
        self::assertSame('', OpeningRuleText::nothingLeft($this->rule(OpeningRule::EVERYTHING_ELSE), [], [], true));
    }

    /** @return iterable<string, array{list<array{extension: string, group: string}>, bool, string}> */
    public static function nothingProvider(): iterable
    {
        $many = array_map(static fn(int $number): array => ['extension' => 'e' . $number, 'group' => 'video'], range(1, 6));
        yield 'a deleted group' => [[], false, 'Opens nothing. The group photos no longer exists.'];
        yield 'an empty group' => [[], true, 'Opens nothing. The group photos has no extensions.'];
        yield 'one rule above' => [[['extension' => 'jpg', 'group' => 'image']], true, 'Opens nothing. The image rule above opens jpg.'];
        yield 'two rules above' => [[['extension' => 'jpg', 'group' => 'image'], ['extension' => 'mkv', 'group' => 'video']], true, 'Opens nothing. The image and video rules above open jpg and mkv.'];
        yield 'many extensions' => [$many, true, 'Opens nothing. The video rule above opens all 6 of its extensions.'];
    }

    /** @param list<array{extension: string, group: string}> $taken */
    #[DataProvider('nothingProvider')]
    public function testARuleThatOpensNothingSaysWhy(array $taken, bool $groupExists, string $expected): void
    {
        self::assertSame($expected, OpeningRuleText::nothingLeft($this->rule('photos'), [], $taken, $groupExists));
    }

    public function testABrowserWithNoViewOffersADownload(): void
    {
        self::assertSame('Download', OpeningRuleText::browserLabel(null));
        self::assertSame('Preview', OpeningRuleText::browserLabel(OpeningChoiceKind::Preview));
    }

    private function rule(string $group): OpeningRule
    {
        return new OpeningRule('r1', $group, new OpeningChoice(OpeningChoiceKind::Preview));
    }
}
