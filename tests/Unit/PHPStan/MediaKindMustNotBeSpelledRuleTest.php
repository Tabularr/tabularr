<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use App\Config\Model\MediaKind;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\MediaKindMustNotBeSpelledRule;
use Tests\Support\Config\FakeMediaKind;

/**
 * Pins the rule on a fixture tree, and its exemptions against the real `src/`.
 *
 * No file may decide by a spelling. A method where a spelling is another word is a
 * `NOT_A_KIND` entry, and an entry whose method no longer holds the spelling fails here.
 *
 * @extends RuleTestCase<MediaKindMustNotBeSpelledRule>
 */
final class MediaKindMustNotBeSpelledRuleTest extends RuleTestCase
{
    private const string FIXTURE_ROOT = __DIR__ . '/../../PHPStan/data/media-kind-must-not-be-spelled';
    private const string REPOSITORY_ROOT = __DIR__ . '/../../..';

    /** @var \Closure(): MediaKindMustNotBeSpelledRule */
    private \Closure $ruleFactory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ruleFactory = static fn(): MediaKindMustNotBeSpelledRule => new MediaKindMustNotBeSpelledRule(
            self::createReflectionProvider(),
            ['App\Domain\NotAKind::tokenNeedsNumber' => ['spellings' => ['episode'], 'reason' => 'The fixture skips it.']],
            MediaKind::class,
            ['App\Domain\KindCatalog'],
            self::FIXTURE_ROOT,
        );
    }

    protected function getRule(): Rule
    {
        return ($this->ruleFactory)();
    }

    public function testFlagsEveryKindDecisionInAppOutsideTheExemptions(): void
    {
        $this->analyse(
            [
                self::FIXTURE_ROOT . '/src/Domain/Decisions.php',
                self::FIXTURE_ROOT . '/src/Domain/Queries.php',
                self::FIXTURE_ROOT . '/src/Domain/NotAKind.php',
                self::FIXTURE_ROOT . '/src/Domain/KindCatalog.php',
                self::FIXTURE_ROOT . '/src/Domain/NewSpelling.php',
                self::FIXTURE_ROOT . '/src/Connections/Plex/Adapter.php',
                self::FIXTURE_ROOT . '/src/Connections/Registry/Catalog.php',
                self::FIXTURE_ROOT . '/src/Core/Database/Migration/Steps/V1Fixture.php',
                self::FIXTURE_ROOT . '/src/Core/Database/Schema/SchemaFixture.php',
                self::FIXTURE_ROOT . '/src/Web/Views/template.php',
                self::FIXTURE_ROOT . '/Outside/Script.php',
            ],
            [
                [self::message('series'), 13],
                [self::message('album'), 13],
                [self::message('music'), 13],
                [self::message('movie'), 13],
                [self::message('Season'), 18],
                [self::message('episode'), 18],
                [self::message('track'), 22],
                [self::message('music'), 27],
                [self::message('album'), 27],
                [self::message('album'), 12],
                [self::message('series'), 13],
                [self::message('album'), 13],
                [self::message('movie'), 14],
                [self::message('music'), 15],
                [self::message('track'), 13],
                [self::message('episode'), 19],
                [self::message('series'), 13],
                [self::message('album'), 8],
            ],
        );
    }

    /** The spellings come from the enum, so one a new method returns needs no edit to the rule. */
    public function testFlagsASpellingThatTheEnumsCasesAndMethodsProduce(): void
    {
        $this->ruleFactory = static fn(): MediaKindMustNotBeSpelledRule => new MediaKindMustNotBeSpelledRule(
            self::createReflectionProvider(),
            [],
            FakeMediaKind::class,
            [],
            self::FIXTURE_ROOT,
        );

        $this->analyse(
            [self::FIXTURE_ROOT . '/src/Domain/NewSpelling.php'],
            [[self::message('chapter'), 12], [self::message('audiobook'), 12]],
        );
    }

    /** Every string `MediaKind` produces is a spelling, so the rule covers each layer's word. */
    public function testTheSpellingsAreEveryStringMediaKindProduces(): void
    {
        $spellings = MediaKindMustNotBeSpelledRule::spellingsOf(self::createReflectionProvider(), MediaKind::class);

        foreach (MediaKind::cases() as $kind) {
            self::assertContains($kind->value, $spellings);
            self::assertContains($kind->titleKind(), $spellings);
            self::assertContains($kind->pluralNoun(), $spellings);
            if ($kind->entrySearchType() !== null) {
                self::assertContains($kind->entrySearchType(), $spellings);
            }
        }
        self::assertNotContains(MediaKind::UNKNOWN_PATH_TYPE, $spellings);
    }

    /** An entry whose method no longer holds its spelling skips nothing, so it is deleted. */
    public function testEveryNotAKindEntryStillSkipsAHit(): void
    {
        $this->ruleFactory = static fn(): MediaKindMustNotBeSpelledRule => new MediaKindMustNotBeSpelledRule(
            self::createReflectionProvider(),
            [],
            MediaKind::class,
            MediaKindMustNotBeSpelledRule::EXEMPT_CLASSES,
            self::REPOSITORY_ROOT,
        );

        $files = [];
        foreach (array_keys(MediaKindMustNotBeSpelledRule::NOT_A_KIND) as $method) {
            $reflection = \ReflectionMethod::createFromMethodName($method);
            $files[$method] = [(string) $reflection->getFileName(), (int) $reflection->getStartLine(), (int) $reflection->getEndLine()];
        }

        $errors = $this->gatherAnalyserErrors(array_values(array_unique(array_column($files, 0))));
        foreach (MediaKindMustNotBeSpelledRule::NOT_A_KIND as $method => $entry) {
            [$file, $start, $end] = $files[$method];
            foreach ($entry['spellings'] as $spelling) {
                $skipped = array_filter(
                    $errors,
                    static fn($error): bool => $error->getIdentifier() === 'mediaKind.spelled'
                        && realpath($error->getFilePath()) === realpath($file)
                        && $error->getLine() >= $start && $error->getLine() <= $end
                        && $error->getMessage() === self::message($spelling),
                );
                self::assertNotSame([], $skipped, $method . ' no longer holds "' . $spelling . '", so its entry is stale. Delete it.');
            }
            self::assertMatchesRegularExpression('/^[A-Z][^\n]+\.$/', $entry['reason'], $method . ': the reason is one sentence.');
        }
    }

    private static function message(string $spelling): string
    {
        return \sprintf(
            '"%s" spells a media kind where it decides something. Compare a MediaKind case, or ask MediaKind for the rule. See docs/MEDIA_KINDS.md.',
            $spelling,
        );
    }
}
