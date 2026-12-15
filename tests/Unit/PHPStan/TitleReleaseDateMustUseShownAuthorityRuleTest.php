<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\PHPStan\Rules\TitleReleaseDateMustUseShownAuthorityRule;

/**
 * Pins which strings read a title's release date as a column, and that every class the rule allows
 * still reads it, so the list never keeps a class that no longer needs the title's own date.
 *
 * @extends RuleTestCase<TitleReleaseDateMustUseShownAuthorityRule>
 */
final class TitleReleaseDateMustUseShownAuthorityRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new TitleReleaseDateMustUseShownAuthorityRule(
            ['Tests\\PHPStan\\data\\TitleReleaseDate\\AllowedTitleReleaseDateReader' => 'The fixture reads the title\'s own date.'],
            'Tests\\PHPStan\\data\\TitleReleaseDate\\',
            ['Tests\\PHPStan\\data\\TitleReleaseDate\\Schema\\'],
            'Tests\\PHPStan\\data\\TitleReleaseDate\\TitleReleaseDateAuthority',
        );
    }

    public function testFlagsAColumnReadOfTheDateOutsideTheAuthority(): void
    {
        $message = static fn(string $read): string => $read . ' reads the title\'s own release date, which is empty while only a search match knows it. '
            . 'Read the date a person sees through ShownTitleIdentity, or list the class in '
            . 'TitleReleaseDateMustUseShownAuthorityRule::ALLOWED with the reason it needs the title\'s own date.';

        $this->analyse([__DIR__ . '/../../PHPStan/data/title-release-date-must-use-shown-authority.php'], [
            [$message('mtd.release_date'), 12],
            [$message('_smtd."release_date'), 13],
            [$message('mtd.release_date'), 14],
            [$message('media_title_details"."release_date'), 15],
            [$message('{$alias}d.release_date'), 16],
        ]);
    }

    /** @return array<string, array{class-string}> */
    public static function allowedClasses(): array
    {
        $classes = [];
        foreach (array_keys(TitleReleaseDateMustUseShownAuthorityRule::ALLOWED) as $class) {
            $classes[$class] = [$class];
        }

        return $classes;
    }

    /**
     * A class the rule allows still reads the title's own date as a column, so its entry still says something.
     *
     * @param class-string $class
     */
    #[DataProvider('allowedClasses')]
    public function testEveryAllowedClassStillReadsTheTitlesOwnDate(string $class): void
    {
        $file = (new \ReflectionClass($class))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertMatchesRegularExpression(
            TitleReleaseDateMustUseShownAuthorityRule::SOURCE_PATTERN,
            $source,
            $class . ' no longer reads the title\'s own date, so remove it from TitleReleaseDateMustUseShownAuthorityRule::ALLOWED.',
        );
    }
}
