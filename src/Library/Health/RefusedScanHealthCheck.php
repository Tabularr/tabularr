<?php

declare(strict_types=1);

namespace App\Library\Health;

use App\Config\AppSettingsRepository;
use App\Config\Registry\LibraryRegistry;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Cleanup\MissingFilesGuard;
use App\Library\Cleanup\MissingFilesGuardState;
use App\Library\Cleanup\MissingFilesRefusal;
use Override;

/**
 * Reports the scans Bulk Delete Guard refused, until a later scan of their folders is not.
 *
 * The message carries both readings, because the app cannot tell files that are gone from a
 * folder that is not where the app looks. It reads what {@see MissingFilesGuard} wrote down, one
 * settings row, and counts nothing. A folder no library holds any more is left out.
 */
final class RefusedScanHealthCheck implements HealthCheck
{
    public const string KEY = 'library.refused_scan';

    public function __construct(
        private readonly AppSettingsRepository $settings,
        private readonly LibraryRegistry       $libraryRegistry,
        private readonly ResultHandler         $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $stored = $this->settings->getByKey(MissingFilesGuard::STATE_KEY)->log($this->resultHandler, __METHOD__);
        if ($stored->isFailure()) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check for stopped scans', 'the record of the scans that stopped before marking files missing', 'a scan stopped before marking files missing')];
        }
        $value = $stored->getValue()['value'] ?? [];
        $refusals = MissingFilesGuardState::fromStored(is_array($value) ? $value : [])->refusals;
        $refusals = $refusals === [] ? [] : $this->stillInLibraries($refusals);
        if ($refusals === []) {
            return [];
        }

        $alone = array_any($refusals, static fn(MissingFilesRefusal $refusal): bool => $refusal->earlier === 0);

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : count($refusals) === 1
                    ? 'A scan stopped before marking files missing'
                    : CountFormatter::format(count($refusals)) . ' scans stopped before marking files missing',
                message    : sprintf(
                    '%s Nothing was marked. If the files are there, check that every folder is'
                    . ' mounted and spelled as this machine sees it, and scan again. If they really'
                    . ' are gone, %s',
                    self::describe($refusals),
                    $alone
                        ? NameMark::fromStars('raise *Bulk Delete Guard* on ') . NameMark::of(SettingsPath::Scanning->value) . ' and scan again.'
                        : NameMark::fromStars('scan your libraries yourself, and raise *Bulk Delete Guard* on')
                            . ' ' . NameMark::of(SettingsPath::Scanning->value) . ' if that scan stops too.',
                ),
                actionUrl  : '/settings/libraries',
                actionLabel: 'Review Libraries',
            ),
        ];
    }

    /** @param non-empty-list<MissingFilesRefusal> $refusals */
    private static function describe(array $refusals): string
    {
        $latest = array_last($refusals);
        $paths = array_merge(...array_map(static fn(MissingFilesRefusal $refusal): array => $refusal->paths, $refusals));
        $everyLibrary = array_any($refusals, static fn(MissingFilesRefusal $refusal): bool => $refusal->paths === []);
        $where = $everyLibrary
            ? 'your libraries'
            : ListWords::firstAndMore(array_map(PathNormalizer::forDisplay(...), array_values(array_unique($paths))));
        $many = count($refusals) > 1;

        return sprintf(
            $many
                ? '%s scans of %s stopped. The last would have marked %s missing.%s'
                : '%s scan of %s stopped, because it would have marked %s missing.%s',
            $many ? CountFormatter::format(count($refusals)) : 'A',
            $where,
            $latest->earlier > 0
                ? CountFormatter::withNoun($latest->files, 'file', 'files')
                : sprintf(
                    '%s of %s indexed files (%.1f%%)',
                    CountFormatter::format($latest->files),
                    CountFormatter::format($latest->liveTotal),
                    $latest->liveTotal > 0 ? $latest->files * 100 / $latest->liveTotal : 0.0,
                ),
            $latest->earlier > 0
                ? sprintf(
                    ' With the %s that automatic scans marked in the 24 hours before it, that is'
                    . ' %.1f%% of %s indexed files.',
                    CountFormatter::format($latest->earlier),
                    ($latest->files + $latest->earlier) * 100 / ($latest->liveTotal + $latest->earlier),
                    CountFormatter::format($latest->liveTotal + $latest->earlier),
                )
                : '',
        );
    }

    /**
     * The refusals with a folder some library still holds. A refusal over every library stays.
     *
     * @param list<MissingFilesRefusal> $refusals
     * @return list<MissingFilesRefusal>
     */
    private function stillInLibraries(array $refusals): array
    {
        $libraryPaths = [];
        foreach ($this->libraryRegistry->getLibrariesAndWorkFolders() as $library) {
            foreach ($library->paths as $path) {
                $libraryPaths[] = $path->path;
            }
        }

        $kept = [];
        foreach ($refusals as $refusal) {
            $paths = array_values(array_filter(
                $refusal->paths,
                static fn(string $path): bool => array_any(
                    $libraryPaths,
                    static fn(string $libraryPath): bool => PathNormalizer::pathsOverlap($libraryPath, $path),
                ),
            ));
            if ($paths !== [] || $refusal->paths === []) {
                $kept[] = $refusal->overFolders($paths);
            }
        }

        return $kept;
    }
}
