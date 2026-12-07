<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\PathNormalizer;
use App\Library\Identity\LooseSideFileTitles;
use App\Library\Paths\TitlePathResolver;

/**
 * A scan-scoped memo over {@see TitlePathResolver::getTitlePath()}.
 *
 * The title path is a function of the file's directory whenever the title folder lies at or
 * above that directory, because every file in one folder then resolves to the same title
 * path, so a scan that walks thousands of files in a folder would otherwise recompute the
 * identical library-path match that many times. This class adds no resolution logic of its
 * own.
 *
 * A file sitting exactly at title depth is its own title, so its title path contains its own
 * filename and no sibling shares it. {@see resolve()} therefore memoizes only an answer that
 * is an ancestor of, or equal to, the directory, which is the rule
 * {@see TitlePathResolver::getTitlePath()}'s own directory memo applies at its write site. A
 * directory of loose files caches nothing and pays one resolution per file.
 *
 * Without that rule the second loose file in a folder took the first file's path as its
 * `title_path`, so ten loose episodes became one title holding nine files it does not name,
 * and a library root of loose films became one title named after whichever film sorted first.
 *
 * A side file of a film kept loose on a Movie path takes its film's title path, as
 * {@see LooseSideFileTitles} reads it. That answer names a file, so it is never memoized either.
 *
 * The memo is valid for one library configuration, so {@see reset()} clears it at the start of
 * each scan. A caller not scoped to a scan injects {@see TitlePathResolver} directly rather
 * than this cache, or a long-lived worker serves stale title paths.
 *
 * At title_depth 1, a library of /media/Series/ANIME and a file at
 * /media/Series/ANIME/ShowName/Season 01/ep.mkv resolve to /media/Series/ANIME/ShowName. At
 * title_depth 2, a library of /media/Series and a file at
 * /media/Series/CHINESE/ShowName/Season 01/ep.mkv resolve to /media/Series/CHINESE/ShowName.
 */
class ScanTitlePathCache
{
    /**
     * The per-directory memo of resolved title paths, keyed by the file's parent directory.
     *
     * A directory is absent from it either because it has not been seen or because its files
     * are their own titles, and both cases resolve per file, so no second map is needed to
     * tell them apart.
     *
     * @var array<string, string>
     */
    private array $titlePathByDir = [];

    public function __construct(
        private readonly TitlePathResolver    $titlePathResolver,
        private readonly LoggerInterface      $logger,
        private readonly ?LooseSideFileTitles $looseSideFileTitles = null,
    ) {}

    /**
     * The side files of a loose film whose film the database did not answer about, with the
     * failure, keyed by the file's path. {@see resolve()} fills it and clears an entry once the read
     * answers.
     *
     * @var array<string, string>
     */
    private array $unansweredByPath = [];

    /**
     * The title path of `$filePath`. A side file of a loose film takes the film's title path. When
     * the database does not answer which film it joins, it keeps the path its folders give, and
     * {@see unansweredReason()} says so to the caller that must not act on that path.
     *
     * @phpstan-impure
     */
    public function resolve(string $filePath): string
    {
        $titlePath = $this->resolveByFolder($filePath);
        $joined = $this->looseSideFileTitles?->titlePathFor($filePath, $titlePath);
        if ($joined === null || $joined->isSuccess()) {
            unset($this->unansweredByPath[$filePath]);

            return $joined?->getValue() ?? $titlePath;
        }
        $this->unansweredByPath[$filePath] = $joined->getMessage();

        return $titlePath;
    }

    /**
     * Why the last {@see resolve()} of `$filePath` could not say which loose film the side file
     * joins, or null when it could. The scan's classifier asks it, so it leaves such a file's row
     * as it is rather than take the file off its film.
     */
    public function unansweredReason(string $filePath): ?string
    {
        return $this->unansweredByPath[$filePath] ?? null;
    }

    /** The title path the folders give, before a side file joins its loose film. */
    private function resolveByFolder(string $filePath): string
    {
        $dir = dirname($filePath);
        if (array_key_exists($dir, $this->titlePathByDir)) {
            return $this->titlePathByDir[$dir];
        }

        $titlePath = $this->titlePathResolver->getTitlePath($filePath);
        $this->logger->debug('Resolved title_path=' . LogText::path($titlePath), LogCategory::forClass(self::class));

        // The containment test is the on-disk one, because the two sides can be spelled
        // differently and still name the same folder. See TitlePathResolver::getTitlePath(),
        // which makes the same comparison for the same reason. An empty answer, from a path no
        // library owns, is directory-determined too, because matching is prefix-based and a
        // library root never extends past the parent directory into a filename.
        if ($titlePath === ''
            || PathNormalizer::isAncestorOrEqualOnDisk($titlePath, PathNormalizer::normalize($dir))
        ) {
            $this->titlePathByDir[$dir] = $titlePath;
        }

        return $titlePath;
    }

    /**
     * Clears the per-directory memo. It is called at the start of each scan, so a long-lived
     * worker never serves a title path computed against a previous library configuration.
     */
    public function reset(): void
    {
        $this->titlePathByDir = [];
        $this->unansweredByPath = [];
    }
}
