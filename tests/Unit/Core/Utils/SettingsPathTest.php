<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Connections\Registry\TitleQuestion;
use App\Connections\Servarr\ServarrModule;
use App\Core\Files\LongNamePolicy;
use App\Core\Process\ToolAvailability;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Web\Config\SettingsDestination;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A Settings page's name in a sentence never leaves "Settings →" at the end of a line, and a
 * name too long for a line still wraps inside itself.
 */
final class SettingsPathTest extends TestCase
{
    /** Every Settings page has a path of the same name, written as `of()` holds it together. */
    public function testEveryPageHasAPathThatMatchesItsDestination(): void
    {
        $paths = [];
        foreach (SettingsPath::cases() as $path) {
            $paths[$path->name] = $path->value;
        }
        $expected = [];
        foreach (SettingsDestination::pages() as $page) {
            $expected[$page->name] = SettingsPath::of('Settings', $page->label());
        }

        self::assertSame($expected, $paths);
    }

    public function testThePageNameReadsWithPlainSpaces(): void
    {
        self::assertSame('Media Table', SettingsPath::MediaTable->page());
        self::assertSame('Status', SettingsPath::Status->page());
    }

    public function testAPathHoldsSettingsTheArrowAndThePageNameTogether(): void
    {
        self::assertSame("Settings\u{00A0}→\u{00A0}Media\u{00A0}Table", SettingsPath::MediaTable->value);
        self::assertSame("Settings\u{00A0}→\u{00A0}UI", SettingsPath::of('Settings', 'UI'));
        self::assertSame("System\u{00A0}Settings\u{00A0}→\u{00A0}Privacy\u{00A0}&\u{00A0}Security", SettingsPath::of('System Settings', 'Privacy & Security'));
    }

    public function testALaterStepMayStartALineBeforeItsArrowButNeverAfterIt(): void
    {
        self::assertSame(
            "Settings\u{00A0}→\u{00A0}Media\u{00A0}Tools →\u{00A0}Custom\u{00A0}Executable\u{00A0}Paths",
            SettingsPath::Tools->then('Custom Executable Paths'),
        );
        self::assertSame(
            "Settings\u{00A0}→\u{00A0}Apps →\u{00A0}Startup",
            SettingsPath::of('Settings', 'Apps', 'Startup'),
        );
    }

    public function testAStepLongerThanALineHoldsKeepsItsSpacesSoItCanWrapInsideItself(): void
    {
        $long = 'A Section Name Longer Than Any Box';
        self::assertGreaterThan(SettingsPath::HELD_LENGTH, mb_strlen($long));

        self::assertSame("Settings\u{00A0}→\u{00A0}" . $long, SettingsPath::of('Settings', $long));
        self::assertSame("Settings\u{00A0}→\u{00A0}Trash →\u{00A0}" . $long, SettingsPath::Trash->then($long));
        self::assertSame("Twenty\u{00A0}Four\u{00A0}Characters\u{00A0}X", SettingsPath::held('Twenty Four Characters X'), 'Exactly the limit stays held.');
    }

    /** A path a constant needs is written out of the parts `then()` and `of()` use, so it must read exactly as they would. */
    public function testThePathsWrittenAsConstantsMatchWhatTheMethodsWrite(): void
    {
        self::assertSame(NameMark::of(SettingsPath::FileNaming->then('Long Name Handling')), LongNamePolicy::SETTINGS_REFERENCE);
        self::assertSame('Set its location under ' . NameMark::of(SettingsPath::Tools->then('Custom Executable Paths')) . '.', ToolAvailability::FIX_HINT);

        $radarr = array_values(array_filter(ServarrModule::descriptors(), static fn($type): bool => $type->type === 'radarr'))[0];
        self::assertStringContainsString(SettingsPath::of('Settings', 'UI') . ' in Radarr', $radarr->titleQuestionAnswers[TitleQuestion::Language->value]);
        self::assertStringContainsString(SettingsPath::of('Settings', 'Metadata') . ' in Radarr', $radarr->titleQuestionAnswers[TitleQuestion::RatingCountry->value]);
    }

    /**
     * Whatever the steps, no line can end at an arrow, and the longest part that cannot wrap is
     * one held step with an arrow on each side.
     *
     * @param list<string> $steps
     */
    #[DataProvider('stepLists')]
    public function testNoLineEndsAtAnArrowAndNoHeldPartIsLongerThanALineHolds(array $steps): void
    {
        $path = SettingsPath::of(...$steps);

        self::assertDoesNotMatchRegularExpression('/→ | →(?!\x{00A0})/u', $path, 'A plain space after an arrow lets the line end there.');
        self::assertStringNotContainsString(' ' . "\u{00A0}", $path);
        foreach (explode(' ', $path) as $unbroken) {
            $limit = SettingsPath::HELD_LENGTH * 2 + mb_strlen(SettingsPath::FIRST_ARROW) + 1;
            self::assertLessThanOrEqual($limit, mb_strlen($unbroken), 'The part "' . $unbroken . '" cannot wrap.');
        }
        self::assertSame(implode(' → ', $steps), str_replace("\u{00A0}", ' ', $path), 'Only the kind of space changes.');
    }

    /** @return iterable<string, array{list<string>}> */
    public static function stepLists(): iterable
    {
        mt_srand(20261128);
        $words = ['Settings', 'Media', 'Tools', 'A', 'Custom', 'Executable', 'Paths', 'Privacy', '&', 'Security', 'Extremely', 'Long'];
        for ($case = 0; $case < 60; $case++) {
            $steps = [];
            for ($step = 0, $count = mt_rand(2, 4); $step < $count; $step++) {
                $name = [];
                for ($word = 0, $length = mt_rand(1, 6); $word < $length; $word++) {
                    $name[] = $words[mt_rand(0, count($words) - 1)];
                }
                $steps[] = implode(' ', $name);
            }
            yield 'case ' . $case => [$steps];
        }
    }
}
