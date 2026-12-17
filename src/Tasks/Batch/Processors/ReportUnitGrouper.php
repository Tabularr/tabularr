<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Config\Model\MediaKind;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\PathNormalizer;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Models\ReportUnitGroup;
use App\Tasks\Execution\History\JobReportUnitRepository;

/**
 * Puts the files a run found into the seasons or titles the task reports by, in the order the run
 * found them, so each unit's place is that of its first file.
 *
 * A title is the title folder. A season is the title folder and the season folder above the file,
 * or the season the library database places the file in when no season folder holds it, which
 * joins the title's folder of that season when it has one, and a
 * movie or an album is a season of its own title. A file that sits in no title folder, directly in
 * a library root or outside every library, is a unit of its own named by its file name, rather than
 * one unit of every such file, which a title batch makes of them.
 */
class ReportUnitGrouper
{
    /** The season key of a series file that neither a folder nor the library database places. */
    public const string UNKNOWN_SEASON = 'Unknown Season';

    public function __construct(
        private readonly TitlePathResolver       $titlePathResolver,
        private readonly MediaTypeClassifier     $mediaTypeClassifier,
        private readonly JobReportUnitRepository $units,
        private readonly LoggerInterface         $logger,
    ) {}

    /**
     * @param list<string> $files
     * @return list<ReportUnitGroup>
     */
    public function group(array $files, ReportUnit $unit): array
    {
        if (!$unit->groupsFiles()) {
            return [];
        }

        // Each title folder is held once, and each file keeps only the number of its title folder,
        // negative for a file that is a unit of its own, because an array for each file of a run
        // over a few hundred thousand files took over 100 MB.
        /** @var list<string> $titlePaths */
        $titlePaths = [];
        /** @var array<string, int> $titleNumber */
        $titleNumber = [];
        /** @var list<int> $titleOf */
        $titleOf = [];
        $seriesTitles = [];
        $unplaced = [];
        /** @var array<string, array<int, string>> $folderOf each title's season folders by the season they hold */
        $folderOf = [];
        foreach ($files as $file) {
            $titlePath = $this->titlePathResolver->getTitlePath($file);
            $own = $titlePath === '' || PathNormalizer::equalsOnDisk(PathNormalizer::normalize($titlePath), PathNormalizer::normalize($file));
            if (!isset($titleNumber[$titlePath])) {
                $titleNumber[$titlePath] = count($titlePaths);
                $titlePaths[] = $titlePath;
            }
            $titleOf[] = $own ? -1 - $titleNumber[$titlePath] : $titleNumber[$titlePath];
            if ($unit === ReportUnit::Season && !$own) {
                $seriesTitles[$titlePath] ??= $this->mediaTypeClassifier->getMediaKind($file) === MediaKind::Series;
                $folder = $seriesTitles[$titlePath] ? $this->titlePathResolver->extractSeasonFolder($file) : null;
                if ($seriesTitles[$titlePath] && $folder === null) {
                    $unplaced[] = $file;
                } elseif ($folder !== null) {
                    $number = TitlePathResolver::seasonFolderNumber($file);
                    if ($number !== null) {
                        $folderOf[$titlePath][$number] ??= $folder;
                    }
                }
            }
        }
        $dbSeasons = $this->seasonsOf($unplaced);

        // Each unit's files are gathered in a plain list and the unit is made once at the end, so
        // adding a file never copies the files gathered before it.
        /** @var array<string, array{string, string, ?string}> $units each unit's label, title folder, and season, by its key */
        $units = [];
        /** @var array<string, list<string>> $paths */
        $paths = [];
        foreach ($files as $index => $file) {
            $number = $titleOf[$index];
            $own = $number < 0;
            $titlePath = $titlePaths[$own ? -1 - $number : $number];
            if ($own) {
                $key = $file;
                $units[$key] ??= [basename(PathNormalizer::toUnix($file)), $titlePath, null];
            } elseif ($unit === ReportUnit::Season && ($seriesTitles[$titlePath] ?? false)) {
                // A file the database places in a season one of the title's season folders holds
                // joins that folder, so the season is one row whatever the folder's spelling.
                $seasonKey = $this->titlePathResolver->extractSeasonFolder($file)
                    ?? (isset($dbSeasons[$file])
                        ? ($folderOf[$titlePath][$dbSeasons[$file]] ?? ($dbSeasons[$file] === 0 ? 'Specials' : 'Season ' . $dbSeasons[$file]))
                        : self::UNKNOWN_SEASON);
                $key = $titlePath . '|' . $seasonKey;
                $units[$key] ??= [basename(PathNormalizer::toUnix($titlePath)) . ': ' . $seasonKey, $titlePath, $seasonKey];
            } else {
                $key = $titlePath;
                $units[$key] ??= [basename(PathNormalizer::toUnix($titlePath)), $titlePath, null];
            }
            $paths[$key][] = $file;
        }

        $groups = [];
        foreach ($units as $key => [$label, $titlePath, $seasonKey]) {
            $groups[] = new ReportUnitGroup((string) $key, $label, $titlePath, $seasonKey, $paths[$key]);
        }

        return $groups;
    }

    /**
     * The season the library database places each file in, for files no season folder holds. A
     * failed read places none of them, and they share the unknown season.
     *
     * @param list<string> $files
     * @return array<string, int>
     */
    private function seasonsOf(array $files): array
    {
        if ($files === []) {
            return [];
        }
        $read = $this->units->seasonNumbersOf($files);
        if ($read->isFailure()) {
            $this->logger->warning('The library database could not say which season each file belongs to, so the files outside a season folder share one row: ' . $read->getMessage(), LogCategory::forClass(self::class));

            return [];
        }

        return $read->getValue();
    }
}
