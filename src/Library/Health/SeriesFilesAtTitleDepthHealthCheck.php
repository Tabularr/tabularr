<?php

declare(strict_types=1);

namespace App\Library\Health;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\Changes\SharedCountSource;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Libraries\TitleFolderEvidenceRepository;
use Override;

/**
 * Reports each Series path whose episode files sit where its series folders belong, so each such
 * file is a title of its own, with no series and no episodes.
 *
 * A Series path keeps each series in a folder, and a video file at the depth its Series Folders
 * names is read as a title, as a film kept loose in a movie path is. A movie path and a path of
 * no kind keep such files on purpose, so only a Series path is asked about. Moving the files into
 * series folders, or choosing the depth the path keeps its series at, clears the item after the
 * next scan. The item is dismissable, and its fingerprint is the paths with their counts, so more
 * files bring it back. See docs/LIBRARY_SCAN_CONTRACT.md "Title folder exceptions".
 *
 * Every page asks the health checks, and a path's count costs a seek for each title under it,
 * so the counts are stored once for every worker and counted again by the process that changed a
 * table or column they read, as {@see SharedCounts} describes, and a scan's commits to other
 * tables leave them current.
 */
final readonly class SeriesFilesAtTitleDepthHealthCheck implements HealthCheck, SharedCountSource
{
    public const string KEY = 'library.series_files_at_title_depth';

    /** How many paths the message names before it summarizes the rest. */
    private const int MAX_LISTED = 5;

    public function __construct(
        private LibraryRegistry $libraryRegistry,
        private TitleFolderEvidenceRepository $repository,
        private ResultHandler $resultHandler,
        private SharedCounts $kept,
    ) {}

    /** Counts again, when a write left them stale, the counts {@see issues()} reads. */
    #[Override]
    public function refreshSharedCounts(): void
    {
        $this->findings();
    }

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $findings = $this->findings($unread);
        $notChecked = $unread
            ? [HealthIssue::notChecked(self::KEY, NameMark::fromStars('Could not check where the *Series* paths keep their episode files'), 'the files in its database', NameMark::fromStars('a *Series* path holds episode files where its series folders belong'))]
            : [];
        if ($findings === []) {
            return $notChecked;
        }

        $count = count($findings);
        $fingerprint = [];
        foreach ($findings as $finding) {
            $fingerprint[] = PathNormalizer::onDiskKey($finding['path']) . '=' . $finding['count'];
        }
        sort($fingerprint);

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : $count === 1
                    ? sprintf(
                        '%s holds %s where its series folders belong',
                        PathNormalizer::forDisplay($findings[0]['path']),
                        CountFormatter::withNoun($findings[0]['count'], 'episode file', 'episode files'),
                    )
                    : CountFormatter::format($count) . ' Series paths hold episode files where their series folders belong',
                message    : self::message($findings),
                actionUrl  : $count === 1 ? '/settings/libraries?title_depth=' . rawurlencode($findings[0]['path']) : '/settings/libraries',
                actionLabel: $count === 1 ? 'Edit Path' : 'Review Library Paths',
                dismissable: true,
                fingerprint: implode(',', $fingerprint),
            ),
            ...$notChecked,
        ];
    }

    /**
     * Each Series path holding such files, in the order of the configured paths. A path whose
     * read failed is left out and sets `$unread`, so the check says what it could not check.
     *
     * @param-out bool $unread
     * @return list<array{path: string, count: int, first: string}>
     */
    private function findings(?bool &$unread = null): array
    {
        $unread = false;
        $paths = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                if ($libraryPath->kind() === MediaKind::Series) {
                    $paths[] = PathNormalizer::normalize($libraryPath->path);
                }
            }
        }
        // Every page asks, so the reads of all the paths are kept as one value, which one look at
        // the change counts holds, where a value for each path took one look each. A read that
        // fails keeps nothing, and the paths are then read one at a time, so the others still count.
        $all = $this->kept->remember('series-files-at-title-depth:' . sha1(implode("\0", $paths)), function () use ($paths): Result {
            $reads = [];
            foreach ($paths as $path) {
                $read = $this->repository->titlesThatAreVideoFiles($path);
                if ($read->isFailure()) {
                    return $read;
                }
                $reads[$path] = $read->getValue();
            }

            return Result::successWithArray($reads, 'Series paths read.', LogLevel::Debug);
        });
        $findings = [];
        foreach ($paths as $path) {
            $read = $all->isSuccess() && isset($all->getValue()[$path])
                ? Result::successWithArray($all->getValue()[$path], 'Read with the others.', LogLevel::Debug)
                : $this->repository->titlesThatAreVideoFiles($path)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                $unread = true;
                continue;
            }
            if ($read->getValue()['count'] < 1) {
                continue;
            }
            $findings[] = ['path' => $path, 'count' => $read->getValue()['count'], 'first' => $read->getValue()['first']];
        }

        return $findings;
    }

    /**
     * The effect, one sentence per path with an example file, then the fix.
     *
     * @param non-empty-list<array{path: string, count: int, first: string}> $findings
     */
    private static function message(array $findings): string
    {
        $sentences = [];
        foreach (array_slice($findings, 0, self::MAX_LISTED) as $finding) {
            $example = substr($finding['first'], strlen($finding['path']) + 1);
            $sentences[] = $finding['count'] === 1
                ? sprintf('%s holds 1 such file, %s.', PathNormalizer::forDisplay($finding['path']), $example)
                : sprintf('%s holds %s such files, such as %s.', PathNormalizer::forDisplay($finding['path']), CountFormatter::format($finding['count']), $example);
        }
        if (count($findings) > self::MAX_LISTED) {
            $more = count($findings) - self::MAX_LISTED;
            $sentences[] = sprintf('%s more %s the same.', CountFormatter::format($more), $more === 1 ? 'path holds' : 'paths hold');
        }

        return NameMark::fromStars('Tabularr makes a title of each folder where a *Series* path keeps its series, so an episode file that sits there')
            . ' instead of inside a series folder becomes a title of its own, with no series and no episodes. '
            . implode(' ', $sentences)
            . ' Move each file into a folder named for its series. When the path keeps its series at another depth,'
            . ' edit the library path on the ' . NameMark::of(SettingsPath::Libraries->value) . ' page and choose that depth for its ' . NameMark::of('Series Folders') . '.';
    }
}
