<?php

declare(strict_types=1);

namespace App\MediaManager\Health;

use App\Config\SettingsRegistry;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\FileRecords\OwedFileRecord;
use App\MediaManager\FileRecords\OwedFileRecordRepository;
use Override;

/**
 * Names each title whose renamed files wait for their details at Sonarr, Radarr, or Lidarr, with the reason
 * of the last attempt. Tabularr tries again by itself, and the row goes once the media manager has them.
 */
final class RenamedFileRecordsHealthCheck implements HealthCheck
{
    public const string KEY = 'mediamanager.renamed_files';

    public function __construct(
        private readonly OwedFileRecordRepository $owed,
        private readonly KeptFileRecords          $records,
        private readonly ResultHandler            $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $rows = $this->owed->all()->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check for renamed files that wait for their media manager', 'the renames in its database', 'any renamed file waits for its media manager')];
        }
        $titles = [];
        foreach ($rows->getValue() as $row) {
            if ($row->note->why !== '') {
                $titles[$row->titlePath][] = $row;
            }
        }
        $issues = [];
        foreach (array_slice($titles, 0, SettingsRegistry::STOPPED_RENAME_HEALTH_LIMIT, true) as $titlePath => $files) {
            $manager = $this->records->managerOf((string) $titlePath);
            $count = max(1, count(array_filter($files, static fn(OwedFileRecord $file): bool => $file->oldPath !== $file->newPath)));
            $issues[] = new HealthIssue(
                self::KEY . '.' . $files[0]->id,
                HealthSeverity::Warning,
                $manager . ' does not have the details of renamed files yet',
                sprintf(
                    'Tabularr renamed %s of %s and has not given their quality, languages, and release group back to %s yet, because %s. Check that %s is running and that Tabularr can reach it. Tabularr tries again by itself, at most 15 minutes after the last attempt.',
                    CountFormatter::withNoun($count, 'file', 'files'),
                    basename((string) $titlePath),
                    $manager,
                    rtrim($files[0]->note->why, '.'),
                    $manager,
                ),
            );
        }
        $more = count($titles) - count($issues);

        return $more < 1 ? $issues : [...$issues, new HealthIssue(
            self::KEY . '.more',
            HealthSeverity::Warning,
            'More renamed files wait for their media manager',
            sprintf('The renamed files of %s wait for their details too.', CountFormatter::withNoun($more, 'more title', 'more titles')),
        )];
    }
}
