<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexCategory;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexProfile;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use App\Tasks\Execution\Models\SubtitleCleaningTaskOption;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\TestCase;

/**
 * Keeps the sections of the shipped `SubtitleCleanerRegex.php`, their option defaults and the
 * option fields the cleaning tasks declare equal, in file order.
 *
 * A task option is a constant expression, so each category is declared in code as well as
 * in the file. A section added to the file with no option is scored and cannot be turned
 * off, and an option with no section turns off nothing.
 */
final class SubtitleRegexCategoryCatalogTest extends TestCase
{
    private const array TASKS = [CleanSubtitleFiles::class, CleanEmbeddedSubtitles::class, FixSubtitleFiles::class, FixEmbeddedSubtitles::class];

    private const string PROFILE = __DIR__ . '/../../../../../' . SubtitleRegexProfile::SHIPPED;

    public function testEverySectionOfTheShippedProfileHasAnOption(): void
    {
        $profile = self::shippedProfile();

        self::assertSame([], $profile->unknownSections, 'Every section of the profile names a kind or is META.');
        self::assertSame(
            array_map(static fn(SubtitleRegexCategory $category): string => $category->optionKey(), $profile->categories),
            array_keys(SubtitleCleaningOptions::REGEX_CATEGORY_DEFAULTS),
        );
    }

    public function testTheFieldsListTheCategoriesInFileOrder(): void
    {
        $keys = array_keys(SubtitleCleaningOptions::REGEX_CATEGORY_DEFAULTS);

        foreach ([SubtitleCleaningTaskOption::REGEX_CATEGORY_FIELDS, SubtitleCleaningTaskOption::FIX_REGEX_CATEGORY_FIELDS] as $fields) {
            self::assertSame($keys, array_column($fields, 'key'));
            self::assertSame(array_fill(0, count($keys), 'checkbox'), array_column($fields, 'type'));
            self::assertSame(array_fill(0, count($keys), true), array_column($fields, 'folded'), 'The categories sit in the closed fold.');
        }
        self::assertSame(
            array_map(static fn(string $key): string => match (true) {
                str_starts_with($key, 'keep_') => 'Keep List Patterns',
                str_starts_with($key, 'flag_') => 'Always Warn Patterns',
                str_starts_with($key, 'score_') => 'Warning Patterns',
                default => 'Removal Patterns',
            }, $keys),
            array_column(SubtitleCleaningTaskOption::REGEX_CATEGORY_FIELDS, 'heading'),
            'Each category sits under the heading of its kind.',
        );
        self::assertSame(array_fill(0, count($keys), 'Cleaning'), array_column(SubtitleCleaningTaskOption::FIX_REGEX_CATEGORY_FIELDS, 'heading'));
    }

    /**
     * Every category is on by default, except that a fix keeps credits, which
     * SubFixerTaskOptionsMapper::CLEANING_DEFAULTS turns off for the tasks that fix.
     */
    public function testEveryCleaningTaskDeclaresEveryCategoryOnByDefault(): void
    {
        $registry = new TaskRegistry();
        $keys = array_keys(SubtitleCleaningOptions::REGEX_CATEGORY_DEFAULTS);

        foreach (self::TASKS as $taskClass) {
            $definition = $registry->forClass($taskClass);
            self::assertNotNull($definition, $taskClass);
            $declared = array_values(array_filter(
                array_column($definition->getOptionsSchema(), 'key'),
                static fn(mixed $key): bool => in_array($key, $keys, true),
            ));

            self::assertSame($keys, $declared, $taskClass);
            $fixes = array_key_exists(SubFixerTaskOptionsMapper::CLEAN_FIRST_OPTION, $definition->getDefaultOptions());
            foreach ($keys as $key) {
                $expected = $fixes ? (SubFixerTaskOptionsMapper::CLEANING_DEFAULTS[$key] ?? true) : true;
                self::assertSame($expected, $definition->getDefaultOptions()[$key] ?? null, $taskClass . ' ' . $key);
            }
        }
    }

    /** A run turns a category off by its option, and the rest stay on. */
    public function testACategoryOptionTurnsItsSectionOff(): void
    {
        self::assertSame([], SubtitleCleaningOptions::fromValues([])->disabledRegexCategories);
        foreach (self::shippedProfile()->categories as $category) {
            $key = $category->optionKey();
            self::assertSame([$category->section], SubtitleCleaningOptions::fromValues([$key => '0'])->disabledRegexCategories, $key);
            self::assertSame([$category->section], SubtitleCleaningOptions::fromValues([$key => false], false)->disabledRegexCategories, $key);
        }
    }

    private static function shippedProfile(): SubtitleRegexProfile
    {
        $profile = SubtitleRegexProfile::fromFile(self::PROFILE);
        self::assertTrue($profile->isSuccess(), $profile->getMessage());

        return $profile->getValue();
    }
}
