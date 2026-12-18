<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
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
 *
 * Units of one name, such as a series whose folders of one name sit in two libraries, name where
 * each is after the title, because a person cannot act on a row they cannot tell from another: the
 * library first, then the library's folder when one library holds both, then the folder that holds
 * the title. A unit whose name no other unit of the run shares keeps its name.
 */
class ReportUnitGrouper
{
    /** The season key of a series file that neither a folder nor the library database places. */
    public const string UNKNOWN_SEASON = 'Unknown Season';

    public function __construct(
        private readonly TitlePathResolver       $titlePathResolver,
        private readonly MediaTypeClassifier     $mediaTypeClassifier,
        private readonly JobReportUnitRepository $units,
        private readonly LibraryRegistry         $libraries,
        private readonly LoggerInterface         $logger,
    ) {}

    /**
     * With `$distinct` false the units keep their own names even where two share one, for a run
     * that groups a few titles at a time and names the units that share a name once it grouped
     * them all, through {@see distinctLabels()}.
     *
     * @param list<string> $files
     * @return list<ReportUnitGroup>
     */
    public function group(array $files, ReportUnit $unit, bool $distinct = true): array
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
        /** @var array<string, array{string, string, ?string, string}> $units each unit's label, title folder, season, and the folder or file it names, by its key */
        $units = [];
        /** @var array<string, list<string>> $paths */
        $paths = [];
        foreach ($files as $index => $file) {
            $number = $titleOf[$index];
            $own = $number < 0;
            $titlePath = $titlePaths[$own ? -1 - $number : $number];
            if ($own) {
                $key = $file;
                $units[$key] ??= [basename(PathNormalizer::toUnix($file)), $titlePath, null, $file];
            } elseif ($unit === ReportUnit::Season && ($seriesTitles[$titlePath] ?? false)) {
                // A file the database places in a season one of the title's season folders holds
                // joins that folder, so the season is one row whatever the folder's spelling.
                $seasonKey = $this->titlePathResolver->extractSeasonFolder($file)
                    ?? (isset($dbSeasons[$file])
                        ? ($folderOf[$titlePath][$dbSeasons[$file]] ?? ($dbSeasons[$file] === 0 ? 'Specials' : 'Season ' . $dbSeasons[$file]))
                        : self::UNKNOWN_SEASON);
                $key = $titlePath . '|' . $seasonKey;
                $units[$key] ??= [basename(PathNormalizer::toUnix($titlePath)) . ': ' . $seasonKey, $titlePath, $seasonKey, $titlePath];
            } else {
                $key = $titlePath;
                $units[$key] ??= [basename(PathNormalizer::toUnix($titlePath)), $titlePath, null, $titlePath];
            }
            $paths[$key][] = $file;
        }

        $labels = $distinct
            ? $this->distinctLabels(array_map(
                static fn(array $unit): array => [$unit[0], $unit[3], $unit[2]],
                $units,
            ))
            : array_map(static fn(array $unit): string => $unit[0], $units);
        $groups = [];
        foreach ($units as $key => [, $titlePath, $seasonKey]) {
            $groups[] = new ReportUnitGroup((string) $key, $labels[$key], $titlePath, $seasonKey, $paths[$key]);
        }

        return $groups;
    }

    /**
     * Each unit's label, with where it is named after the title for units that share a label.
     *
     * The library's name tells units in two libraries apart, the library's folder units in two
     * folders of one library, and the folder that holds the title or file every other pair, such
     * as two title folders of one name at different depths of one library folder, or two outside
     * every library.
     *
     * @param array<string, array{string, string, ?string}> $units each unit's label, the folder or file it names, and its season, by its key
     * @return array<string, string>
     */
    public function distinctLabels(array $units): array
    {
        /** @var array<string, list<string>> $byLabel */
        $byLabel = [];
        foreach ($units as $key => [$label]) {
            $byLabel[$label][] = (string) $key;
        }
        $labels = array_map(static fn(array $unit): string => $unit[0], $units);
        foreach ($byLabel as $keys) {
            if (count($keys) < 2) {
                continue;
            }
            $places = [];
            foreach ($keys as $key) {
                $places[$key] = $this->placesOf($units[$key][1]);
            }
            for ($level = 0; $level < 3; $level++) {
                $chosen = array_map(static fn(array $place): string => $place[$level], $places);
                if ($level === 2 || count(array_unique($chosen)) === count($chosen)) {
                    foreach ($chosen as $key => $place) {
                        $labels[$key] = self::withPlace($units[$key][0], $units[$key][2], $place);
                    }
                    break;
                }
            }
        }

        return $labels;
    }

    /**
     * The three ways to say where a folder or file is, from the shortest: in its library, in its
     * library's folder, and in the folder that holds it. Outside every library each is that folder.
     *
     * @return array{string, string, string}
     */
    private function placesOf(string $path): array
    {
        $parent = PathNormalizer::forDisplay(dirname(PathNormalizer::toUnix($path)));
        $owner = $this->libraries->findLibraryForPath($path);
        if ($owner === null) {
            return [$parent, $parent, $parent];
        }
        [$library, $root] = $owner;

        return [
            $library->name,
            'the ' . PathNormalizer::baseName($root->path) . ' folder of ' . $library->name,
            $parent,
        ];
    }

    /** A unit's label with its place after the title, before a season's name. */
    private static function withPlace(string $label, ?string $seasonKey, string $place): string
    {
        $season = $seasonKey === null ? '' : ': ' . $seasonKey;
        if ($season === '' || !str_ends_with($label, $season)) {
            return $label . ' in ' . $place;
        }

        return substr($label, 0, -strlen($season)) . ' in ' . $place . $season;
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
