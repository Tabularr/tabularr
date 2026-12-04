<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Library\Exclusions\FileFilter;
use App\Tasks\Contracts\Task;
use App\Tasks\User\Find\FindAbnormalEpisodeDuration;
use App\Tasks\User\Find\FindMixedAudioLanguage;
use App\Tasks\User\Find\FindMixedReleaseGroups;
use App\Tasks\User\Find\FindMixedResolution;
use App\Tasks\User\Find\FindMixedVideoQuality;
use App\Tasks\User\Find\SpecialsPathFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

/**
 * The season finders leave the Specials folder out through a default `exclude_paths`
 * pattern, which the run can edit, rather than a filter in the task body.
 */
final class SpecialsPathFilterTest extends TestCase
{
    /** @return array<string, array{class-string}> */
    public static function seasonFinders(): array
    {
        return [
            'FindMixedReleaseGroups'      => [FindMixedReleaseGroups::class],
            'FindMixedVideoQuality'       => [FindMixedVideoQuality::class],
            'FindMixedResolution'         => [FindMixedResolution::class],
            'FindMixedAudioLanguage'      => [FindMixedAudioLanguage::class],
            'FindAbnormalEpisodeDuration'     => [FindAbnormalEpisodeDuration::class],
        ];
    }

    /** @param class-string $class */
    #[DataProvider('seasonFinders')]
    public function testTheFinderDefaultsToTheSpecialsPathFilter(string $class): void
    {
        $task = (new \ReflectionClass($class))->getAttributes(Task::class)[0]->newInstance();

        self::assertSame(SpecialsPathFilter::EXCLUDE_PATHS, $task->defaults['exclude_paths'] ?? null);
    }

    /** @param class-string $class */
    #[DataProvider('seasonFinders')]
    public function testTheFinderNoLongerFiltersInItsBody(string $class): void
    {
        self::assertFalse(method_exists($class, 'excludeMediaItems'), 'the base class hook is gone');
    }

    public function testThePatternDropsTheSpecialsFolderAndKeepsEverythingElse(): void
    {
        $filter = FileFilter::fromRunOptions(RunOptionsFactory::with(['exclude_paths' => SpecialsPathFilter::EXCLUDE_PATHS]));

        self::assertFalse($filter->accepts('/library/Show/Specials/Show S00E01.mkv'));
        self::assertTrue($filter->accepts('/library/Show/Season 01/Show S01E01.mkv'));
        self::assertTrue($filter->accepts('/library/Show Specials/Season 01/Show S01E01.mkv'), 'a title named Specials is not the folder');
        self::assertTrue($filter->accepts('/library/Show/Season 01/Show Specials Night.mkv'), 'a filename is not the folder');
    }
}
