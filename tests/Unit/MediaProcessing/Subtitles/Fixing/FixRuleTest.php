<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\MediaProcessing\Subtitles\Fixing\FixPreviewGroup;
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Fixing\FixRule;
use App\Tasks\User\Subtitles\FixBuiltInPresets;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\FixPreviewFactory;

/**
 * Every rule of Fix that can change a cue has a name and a sentence a person reads, and the Fix
 * preview says, for each changed group, one sentence for each rule that changed it.
 *
 * A text rule is a case of {@see FixRule}, which each call of the text passes names, and every
 * other change is a step of a {@see FixReason}, which has its own sentence.
 */
#[AllowMockObjectsWithoutExpectations]
final class FixRuleTest extends TestCase
{
    /** The files whose text rules each name a case of FixRule. */
    private const array RULE_FILES = ['CueTextTransformer.php', 'SrtFile.php', 'OcrMisreadings.php'];

    private ?FixPreview $preview = null;

    public function testEveryRuleAndEveryStepHasASentenceThatNamesItsOptionFirst(): void
    {
        foreach ([...FixRule::cases(), ...FixReason::cases()] as $case) {
            $sentence = $case->sentence();
            $label = $case instanceof FixRule ? $case->reason()->label() : $case->label();
            self::assertStringStartsWith($label . ' ', $sentence, $case->name);
            self::assertMatchesRegularExpression('/^[^.]+[^ ]\.$/su', str_replace(['e.g.', 'such as &amp;', 'L.A.'], '', $sentence), $case->name . ' is one sentence that ends with a period.');
            self::assertDoesNotMatchRegularExpression('/[\x{2014}\x{2013}]/u', $sentence, $case->name . ' uses no dash.');
        }
        self::assertSame(count(FixRule::cases()), count(array_unique(array_map(static fn(FixRule $rule): string => $rule->sentence(), FixRule::cases()))), 'No two rules share a sentence.');
    }

    /** Every call of a text rule names its rule rather than the line it stands on. */
    public function testEveryTextRuleOfThePassesNamesItsRule(): void
    {
        $named = [];
        foreach (self::RULE_FILES as $file) {
            $source = (string) file_get_contents(dirname(__DIR__, 5) . '/src/MediaProcessing/Subtitles/Fixing/' . $file);
            $code = (string) preg_replace('~^\h*//.*$~m', '', $source);
            self::assertSame(0, preg_match_all('/apply(?:Init)?(?:Replacements|Rewrites)\([^;]*__LINE__/s', $code), $file . ' names no rule by its line.');
            preg_match_all('/FixRule::(\w+)/', $code, $matches);
            $named = [...$named, ...$matches[1]];
        }
        $cases = array_map(static fn(FixRule $rule): string => $rule->name, FixRule::cases());

        self::assertSame([], array_values(array_diff($cases, $named)), 'Every rule is named by a call of the passes.');
    }

    /** Cue 176 of Enzo (2025): Repair Text Errors closes its italic tag, which shows nothing in either pane. */
    public function testAnItalicTagClosedAtTheEndOfACueSaysSo(): void
    {
        $group = $this->changedGroups(['<i>Yes?'], FixBuiltInPresets::STANDARD)[0];

        self::assertSame([FixRule::UnclosedItalic], $group->rules);
        self::assertSame(['Repair Text Errors closed an italic tag the cue opened and never closed.'], $group->sentences());
    }

    public function testACueTwoRulesChangedSaysBoth(): void
    {
        $group = $this->changedGroups(['<i>Fish &amp; chips?'], FixBuiltInPresets::STANDARD)[0];

        self::assertSame([FixRule::HtmlEscapeCodes->sentence(), FixRule::UnclosedItalic->sentence()], $group->sentences());
    }

    public function testARemovedCueSaysWhyItWasRemoved(): void
    {
        $groups = $this->changedGroups(['Hello.', '<i></i>', 'Goodbye.'], [...FixBuiltInPresets::STANDARD, 'clean_first' => false]);

        self::assertCount(1, $groups);
        self::assertSame([], $groups[0]->after);
        self::assertSame([FixRule::EmptyTag->sentence(), FixReason::EmptyRemoved->sentence()], $groups[0]->sentences());
    }

    /**
     * Greek written as UTF-8 and read as Windows-1253 keeps every byte, as a capital Xi or
     * Omicron and a symbol for each letter, so Restyle turns it back into the Greek it was. A run
     * that holds a character no byte stood for, here the replacement character a reader wrote for
     * the byte of the capital Kappa, cannot turn back, and Restyle removes it alone.
     */
    public function testRestyleRepairsGreekAWrongCharacterSetBrokeAndRemovesOnlyARunItCannot(): void
    {
        $broken = "\u{039E}\u{201C}\u{039E}\u{00B5}\u{039E}\u{0389}\u{039E}\u{00B1} \u{039F}\u{0192}\u{039E}\u{038F}\u{039F}\u{2026} \u{039F}\u{2020}\u{039E}\u{2015}\u{039E}\u{00BB}\u{039E}\u{00B5}.";
        $lost = "\u{039E}\u{FFFD}\u{039E}\u{00B1}\u{039E}\u{00BB}\u{039E}\u{00B7} everybody.";
        $options = [...FixBuiltInPresets::STANDARD, 'restyle_text' => true];
        $groups = $this->changedGroups([$broken, $lost], $options);
        $after = $this->preview()->fromText("1\n00:00:01,000 --> 00:00:04,000\n{$broken}\n\n2\n00:00:05,000 --> 00:00:08,000\n{$lost}\n\n", 'show.en.srt', $options)->getValue()['after']->cues;

        self::assertSame(['Γεια σου φίλε.', 'Everybody.'], array_map(static fn($cue): string => $cue->markup, array_values($after)));
        self::assertCount(2, $groups);
        self::assertSame([FixRule::BrokenGreek], $groups[0]->rules);
        self::assertSame(['Restyle Punctuation and Capitals repaired Greek text that a wrong character set broke.'], $groups[0]->sentences());
        self::assertSame(FixRule::UnrepairableGreek, $groups[1]->rules[0]);
        self::assertSame('Restyle Punctuation and Capitals removed Greek text that a wrong character set broke past repair.', $groups[1]->sentences()[0]);
    }

    /**
     * The changed groups of a subtitle of these cues after the fix.
     *
     * @param list<string> $cues
     * @param array<string, mixed> $options
     * @return list<FixPreviewGroup>
     */
    private function changedGroups(array $cues, array $options): array
    {
        $text = '';
        foreach ($cues as $i => $cue) {
            $start = 1 + $i * 4;
            $text .= ($i + 1) . "\n" . sprintf('00:00:%02d,000 --> 00:00:%02d,000', $start, $start + 3) . "\n" . $cue . "\n\n";
        }
        $result = $this->preview()->fromText($text, 'show.en.srt', $options);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return array_values(array_filter($result->getValue()['groups'], static fn(FixPreviewGroup $group): bool => $group->changed));
    }

    private function preview(): FixPreview
    {
        if ($this->preview === null) {
            $config = self::createStub(Config::class);
            $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
            $this->preview = (new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview;
        }

        return $this->preview;
    }
}
