<?php

declare(strict_types=1);

namespace App\Library\Health;

use App\Config\SettingsRegistry;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Files\MediaFileRemovalRepository;
use Override;

/**
 * Reports live files recorded under folders that belong to no library.
 *
 * A task registered such files on one title with an empty `title_path` until the registrar
 * refused them, and no scan reaches them, so they stay until the user purges them. The count
 * compares paths against the active library paths rather than `media_files.library_id`, which
 * the affinity recompute can leave stale. It stops at
 * {@see SettingsRegistry::OUTSIDE_LIBRARY_HEALTH_COUNT_LIMIT}, because it runs on every page.
 */
final class OutsideLibraryFilesHealthCheck implements HealthCheck
{
    public const string KEY = 'library.files_outside_libraries';

    public function __construct(
        private readonly MediaFileRemovalRepository $removalRepository,
        private readonly ResultHandler              $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $limit = SettingsRegistry::OUTSIDE_LIBRARY_HEALTH_COUNT_LIMIT;
        $countResult = $this->removalRepository->countLiveOrphanedFiles($limit + 1)
            ->log($this->resultHandler, __METHOD__);
        if ($countResult->isFailure()) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check for files outside the libraries', 'the files in its database', 'any file is recorded outside every library')];
        }
        if ($countResult->getValue() <= 0) {
            return [];
        }

        $count = $countResult->getValue();
        $files = match (true) {
            $count > $limit => 'More than ' . CountFormatter::format($limit) . ' files are',
            $count === 1    => '1 file is',
            default         => CountFormatter::format($count) . ' files are',
        };

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : 'Files recorded outside every library',
                message    : $files . ' recorded in folders that belong to no library, and no scan updates them.'
                    . NameMark::fromStars(' *Purge Orphaned Files* on ') . NameMark::of(SettingsPath::Database->value) . ' removes them along with older records of deleted files.',
                actionUrl  : '/settings/database#maintenance',
                actionLabel: 'Open Database Settings',
            ),
        ];
    }
}
