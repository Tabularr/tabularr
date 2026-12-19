<?php

declare(strict_types=1);

namespace App\Library\Health;

use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;
use App\Library\Libraries\LibraryPathDepthFinding;
use App\Library\Libraries\TitleFolderEvidence;
use Override;

/**
 * Reports each library path that is itself a Sonarr, Radarr or Lidarr root folder while its
 * Title Folders reads the titles at another depth, as a music path read Directly Under Path
 * finds no album under a Lidarr root folder.
 *
 * {@see TitleFolderEvidence::pathFindings()} compares the last root folder read with the
 * current setting, so choosing the depth clears the item on the next read. The item is
 * dismissable, and its fingerprint is the paths with their depths.
 */
final readonly class LibraryPathTitleDepthHealthCheck implements HealthCheck
{
    public const string KEY = 'library.path_title_depth';

    /** How many paths the message names before it summarizes the rest. */
    private const int MAX_LISTED = 5;

    /** How a manager's depth reads in a sentence, counted from the path. */
    private const array DEPTH_PHRASES = [
        1 => 'directly under it',
        2 => 'one folder down',
        3 => 'two folders down',
    ];

    public function __construct(
        private TitleFolderEvidence $evidence,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $findings = $this->evidence->pathFindings();
        if ($findings === null) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check the title folders of the library paths', 'the root folders of the media managers', 'a library path reads its titles at the wrong depth')];
        }
        if ($findings === []) {
            return [];
        }

        $count = count($findings);
        $fingerprint = [];
        foreach ($findings as $finding) {
            $fingerprint[] = PathNormalizer::onDiskKey($finding->libraryPath) . '=' . $finding->titleDepth;
        }
        sort($fingerprint);

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : $count === 1
                    ? PathNormalizer::forDisplay($findings[0]->libraryPath) . ' reads its titles at the wrong depth'
                    : CountFormatter::format($count) . ' library paths read their titles at the wrong depth',
                message    : self::message($findings),
                actionUrl  : $count === 1 ? '/settings/libraries?title_depth=' . rawurlencode($findings[0]->libraryPath) : '/settings/libraries',
                actionLabel: $count === 1 ? 'Edit Path' : 'Review Library Paths',
                dismissable: true,
                fingerprint: implode(',', $fingerprint),
            ),
        ];
    }

    /**
     * The effect, one sentence pair per path, then where the option is.
     *
     * @param non-empty-list<LibraryPathDepthFinding> $findings
     */
    private static function message(array $findings): string
    {
        $sentences = [];
        foreach (array_slice($findings, 0, self::MAX_LISTED) as $finding) {
            $sentences[] = sprintf(
                '%s keeps %s in %s, so its titles sit %s. Choose %s for its %s.',
                $finding->source,
                $finding->itemLabel !== '' ? $finding->itemLabel : 'titles',
                PathNormalizer::forDisplay($finding->libraryPath),
                self::DEPTH_PHRASES[$finding->titleDepth] ?? '',
                NameMark::of(LibraryPath::TITLE_DEPTH_LABELS[$finding->titleDepth] ?? ''),
                NameMark::of(self::fieldLabel($finding->mediaType)),
            );
        }
        if (count($findings) > self::MAX_LISTED) {
            $more = count($findings) - self::MAX_LISTED;
            $sentences[] = sprintf('%s more %s the same way.', CountFormatter::format($more), $more === 1 ? 'path reads' : 'paths read');
        }

        return 'Tabularr reads the titles under each path below at the wrong depth, so their files are grouped under the wrong titles. '
            . implode(' ', $sentences)
            . (count($findings) === 1
                ? ' To change it, edit the library path on the ' . NameMark::of(SettingsPath::Libraries->value) . ' page.'
                : ' To change them, edit each library path on the ' . NameMark::of(SettingsPath::Libraries->value) . ' page.');
    }

    /** The name the path dialog gives Title Folders for this media type. */
    private static function fieldLabel(string $mediaType): string
    {
        return match (MediaKind::fromPathType($mediaType)) {
            MediaKind::Movie  => 'Movie Folders',
            MediaKind::Series => 'Series Folders',
            MediaKind::Music  => 'Album Folders',
            null              => 'Title Folders',
        };
    }
}
