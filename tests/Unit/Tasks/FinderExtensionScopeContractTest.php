<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Find\FindAbnormalEpisodeSize;
use App\Tasks\User\Find\FindUntrackedEpisodeFiles;
use App\Tasks\User\Report\ListLibraryFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * A finder that reads a file's streams declares the extensions it reads. An empty
 * Required extensions means every extension, so subtitle sidecars entered each season
 * and read as abnormal episodes, as measured on real media.
 */
final class FinderExtensionScopeContractTest extends TestCase
{
    /** The finders that pick their files by another rule. List Library File History reads only the history. */
    private const array CHOOSE_THEIR_OWN_FILES = [
        FindUntrackedEpisodeFiles::class,
        ListLibraryFiles::class,
    ];

    public function testEveryOtherFinderDeclaresTheExtensionsItReads(): void
    {
        $scanner = new TaskClassScanner();
        $offenders = [];
        $checked = 0;
        foreach ((new TaskRegistry())->all() as $definition) {
            $class = $definition->getClassName();
            if ($definition->getResultProfile() !== TaskResultProfile::Finder || in_array($class, self::CHOOSE_THEIR_OWN_FILES, true)) {
                continue;
            }
            $attribute = $scanner->getAttribute($class);
            self::assertInstanceOf(Task::class, $attribute, $class);
            $checked++;
            $extensions = $attribute->defaults['include_extensions'] ?? [];
            if (!is_array($extensions) || $extensions === []) {
                $offenders[] = $class;
            }
        }

        self::assertGreaterThanOrEqual(18, $checked, 'The registry must include every finder.');
        self::assertSame([], $offenders, 'A finder that reads streams declares include_extensions.');
    }

    public function testAnEpisodeFinderReadsVideoFilesOnly(): void
    {
        $defaults = (new TaskRegistry())->get(TaskKeys::of(FindAbnormalEpisodeSize::class))?->getDefaultOptions();

        self::assertSame(['@video'], $defaults['include_extensions'] ?? null);
    }
}
