<?php

declare(strict_types=1);

namespace App\Library\Health;

use App\Config\Model\TitleFolderException;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;
use App\Library\Libraries\TitleFolderEvidence;
use App\Library\Libraries\TitleFolderFinding;
use Override;

/**
 * Reports each folder directly under a library path that holds titles of its own while the
 * path reads it as one title, or reads its titles at another depth.
 *
 * {@see TitleFolderEvidence} names such a folder from a Sonarr, Radarr or Lidarr root folder
 * or from id tags on its subfolders, and compares it with the current layout, so setting the
 * exception clears the item on the next read. The item is dismissable, and its fingerprint is
 * the folders with their depths, so a new folder brings it back. See
 * docs/LIBRARY_SCAN_CONTRACT.md "Title folder exceptions".
 */
final readonly class TitleFoldersHoldTitlesHealthCheck implements HealthCheck
{
    public const string KEY = 'library.title_folders_hold_titles';

    /** How many folders the message names before it summarizes the rest. */
    private const int MAX_LISTED = 5;

    public function __construct(
        private TitleFolderEvidence $evidence,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $findings = $this->evidence->findings();
        if ($findings === null) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check the title folders under the library paths', 'the root folders of the media managers and the folders that carry an ID', 'a folder reads its titles at the wrong depth')];
        }
        if ($findings === []) {
            return [];
        }

        $count = count($findings);
        $paths = [];
        $fingerprint = [];
        foreach ($findings as $finding) {
            $paths[PathNormalizer::onDiskKey($finding->libraryPath)] = $finding->libraryPath;
            $fingerprint[] = PathNormalizer::onDiskKey($finding->libraryPath . '/' . $finding->folder) . '=' . $finding->titleDepth;
        }
        sort($fingerprint);
        $onePath = count($paths) === 1 ? reset($paths) : null;
        $oneTitleEach = self::eachIsReadAsOneTitle($findings);

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : match (true) {
                    $count === 1 && $oneTitleEach => $findings[0]->folder . ' is read as one title',
                    $count === 1 => $findings[0]->folder . ' reads its titles at the wrong depth',
                    $oneTitleEach => CountFormatter::format($count) . ' folders are each read as one title',
                    default => CountFormatter::format($count) . ' folders read their titles at the wrong depth',
                },
                message    : self::message($findings, $oneTitleEach),
                actionUrl  : $onePath === null ? '/settings/libraries' : '/settings/libraries?title_folders=' . rawurlencode($onePath),
                actionLabel: $onePath === null ? 'Review Library Paths' : 'Edit Exceptions',
                dismissable: true,
                fingerprint: implode(',', $fingerprint),
            ),
        ];
    }

    /**
     * Whether the layout reads every folder itself as the title. A folder read below itself,
     * as a music path reads each artist under a Lidarr root folder, is not one title.
     *
     * @param list<TitleFolderFinding> $findings
     */
    private static function eachIsReadAsOneTitle(array $findings): bool
    {
        foreach ($findings as $finding) {
            if (($finding->readDepth ?? 0) !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * One sentence per folder, then the fix.
     *
     * @param non-empty-list<TitleFolderFinding> $findings
     */
    private static function message(array $findings, bool $oneTitleEach): string
    {
        $sentences = [];
        foreach (array_slice($findings, 0, self::MAX_LISTED) as $finding) {
            $sentences[] = sprintf(
                '%s in %s holds titles of its own, because %s. Choose %s for it.',
                $finding->folder,
                PathNormalizer::forDisplay($finding->libraryPath),
                $finding->reason(),
                NameMark::of(TitleFolderException::DEPTH_LABELS[$finding->titleDepth] ?? ''),
            );
        }
        if (count($findings) > self::MAX_LISTED) {
            $sentences[] = sprintf('%s more folders read the same way.', CountFormatter::format(count($findings) - self::MAX_LISTED));
        }

        $fix = count($findings) === 1
            ? ' To change it, edit the library path on the ' . NameMark::of(SettingsPath::Libraries->value) . NameMark::fromStars(' page and add the folder under *Title Folder Exceptions*.')
            : ' To change them, edit each library path on the ' . NameMark::of(SettingsPath::Libraries->value) . NameMark::fromStars(' page and add each folder under *Title Folder Exceptions*.')
                . NameMark::fromStars(' When every folder of a path reads this way, change the path\'s *Title Folders* setting instead.');

        $lead = $oneTitleEach
            ? 'Tabularr reads each folder below as one title, so the titles inside it merge into one. '
            : 'Tabularr reads the titles in each folder below at the wrong depth, so their files are grouped under the wrong titles. ';

        return $lead
            . implode(' ', $sentences)
            . $fix;
    }
}
