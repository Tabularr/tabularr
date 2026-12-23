<?php

declare(strict_types=1);

namespace App\MetadataProvider\Matching;

use App\Config\Model\MediaKind;
use App\Core\Files\FileExtension;
use App\Core\Files\FileTypeService;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Library\Scanner\FolderIdParser;
use App\Library\Scanner\TitleMetadataParser;

/**
 * One title the matcher searches for: its kind, the name and year a folder gives, and the files'
 * evidence.
 *
 * A cut name is one that ended in "..." or "…", as Sonarr writes a folder name too long for
 * its limit. Its name holds the part before the cut, and its title signal compares only that
 * much of each candidate's title.
 */
final readonly class MatchQuery
{
    private const string CUT_PATTERN = '/\s*(?:\.{3,}|…)$/u';

    public function __construct(
        public MediaKind $kind,
        public string $name,
        public ?int $year,
        public MatchEvidence $evidence,
        public bool $cut = false,
    ) {}

    /** The query for a name as a person or a folder wrote it, with a trailing "..." read as a cut. */
    public static function named(MediaKind $kind, string $name, ?int $year, MatchEvidence $evidence): self
    {
        $prefix = trim(preg_replace(self::CUT_PATTERN, '', $name) ?? $name);
        $cut = $prefix !== '' && $prefix !== trim($name);

        return new self($kind, $cut ? $prefix : $name, $year, $evidence, $cut);
    }

    /**
     * The query a title folder gives: its name with the id tokens cut, parsed into a title and a
     * year. A film kept loose in a movie path has its file as its title path, so a last part that
     * ends in a video or audio extension is parsed as the scan parses a loose file, without the
     * extension. A folder name such as `Mr.Robot` or `Se7en.1995` ends in no such extension and
     * keeps its last word.
     */
    public static function fromFolder(MediaKind $kind, string $titlePath, MatchEvidence $evidence): self
    {
        $last = basename(PathNormalizer::normalize($titlePath));
        $folder = FolderIdParser::stripTokens($last);
        $folder = trim(preg_replace('/\s+/', ' ', $folder) ?? $folder);
        ['title' => $name, 'year' => $year] = FileTypeService::isPrimaryMediaExtension(FileExtension::of($last))
            ? TitleMetadataParser::looseFileTitleAndYear($folder)
            : TitleMetadataParser::folderTitleAndYear($folder);

        return self::named($kind, $name, $year, $evidence);
    }

    /** The same title searched by another form of its name, still cut when this one is. */
    public function withName(string $name): self
    {
        return new self($this->kind, $name, $this->year, $this->evidence, $this->cut);
    }

    /**
     * A hash of all the matcher searches and scores by, the matcher's own version included. A
     * title whose hash is unchanged since its last attempt is not searched again. The runtime counts in whole minutes, so a remux that
     * moves it by a second keeps the hash. A cut name hashes without its "...", which already
     * tells it from the name as the folder wrote it.
     */
    public function inputsHash(): string
    {
        $seasons = $this->evidence->seasonEpisodes;
        ksort($seasons);
        $runtime = $this->evidence->runtimeSeconds;

        return hash('xxh128', Json::encodeStored([
            $this->kind === MediaKind::Series ? MetadataProviderMatcher::SERIES_VERSION : MetadataProviderMatcher::VERSION,
            $this->kind->value,
            $this->name,
            $this->year,
            $seasons,
            $runtime === null ? null : (int) round($runtime / 60),
            $this->evidence->audioLanguages,
        ]) ?? '');
    }
}
