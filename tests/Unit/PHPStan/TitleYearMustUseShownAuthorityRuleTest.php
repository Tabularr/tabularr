<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\PHPStan\Rules\TitleYearMustUseShownAuthorityRule;

/**
 * Pins which strings read a title's year as a column, and that every class the rule allows still
 * reads it, so the list never keeps a class that no longer needs the title's own year.
 *
 * @extends RuleTestCase<TitleYearMustUseShownAuthorityRule>
 */
final class TitleYearMustUseShownAuthorityRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new TitleYearMustUseShownAuthorityRule(
            ['Tests\\PHPStan\\data\\TitleYear\\AllowedTitleYearReader' => 'The fixture reads the title\'s own year.'],
            'Tests\\PHPStan\\data\\TitleYear\\',
            ['Tests\\PHPStan\\data\\TitleYear\\Schema\\'],
            'Tests\\PHPStan\\data\\TitleYear\\TitleYearAuthority',
        );
    }

    public function testFlagsAColumnReadOfTheYearOutsideTheAuthority(): void
    {
        $message = static fn(string $read): string => $read . ' reads the title\'s own year, which is empty while only a search match knows it. '
            . 'Read the year a person sees through ShownTitleIdentity, or list the class in '
            . 'TitleYearMustUseShownAuthorityRule::ALLOWED with the reason it needs the title\'s own year.';

        $this->analyse([__DIR__ . '/../../PHPStan/data/title-year-must-use-shown-authority.php'], [
            [$message('mt.release_year'), 12],
            [$message('t."release_year'), 13],
            [$message('mt.release_year'), 14],
            [$message('x.release_year'), 15],
            [$message('{$alias}.release_year'), 18],
            [$message('<alias>.release_year'), 19],
            [$message('<alias>."release_year'), 20],
        ]);
    }

    /** @return array<string, array{class-string}> */
    public static function allowedClasses(): array
    {
        $classes = [];
        foreach (array_keys(TitleYearMustUseShownAuthorityRule::ALLOWED) as $class) {
            $classes[$class] = [$class];
        }

        return $classes;
    }

    /** A class the rule allows still reads the title's own year as a column, so its entry still says something. */
    /** @param class-string $class */
    #[DataProvider('allowedClasses')]
    public function testEveryAllowedClassStillReadsTheTitlesOwnYear(string $class): void
    {
        $file = (new \ReflectionClass($class))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertMatchesRegularExpression(
            TitleYearMustUseShownAuthorityRule::SOURCE_PATTERN,
            $source,
            $class . ' no longer reads the title\'s own year, so remove it from TitleYearMustUseShownAuthorityRule::ALLOWED.',
        );
    }
}
