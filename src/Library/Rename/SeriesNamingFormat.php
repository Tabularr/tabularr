<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Config\Model\NamingFormat;
use App\Config\Model\SonarrSeriesType;
use App\Core\Files\NamingFormatOfFile;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\SeriesTypes\SeriesTypeRepository;

/**
 * The episode format of a file by the type Sonarr gives its series, as
 * {@see SonarrSeriesType::episodeFormat()} decides it.
 *
 * The season and the episodes are read from the file's name, because the name may be one the file
 * is about to get, which no library record holds yet. A name that holds no `S01E01` in a daily or
 * an anime series is one its own format made, with an air date or an absolute number, because
 * the Standard format numbers every episode by its season. A series whose type is not known yet,
 * or that no Sonarr manages, has the Standard format.
 */
final readonly class SeriesNamingFormat implements NamingFormatOfFile
{
    /** The season and every episode of a name such as `S01E01`, `S01E01-E03`, or `S01E01E02`. */
    private const string EPISODES = '/(?<![\pL\pN])S(?<season>\d{1,4})E(?<first>\d{1,4})(?<rest>(?:-?E\d{1,4}|-\d{1,4}(?![\da-z]))*)/iu';

    public function __construct(
        private TitlePathResolver $titlePaths,
        private SeriesTypeRepository $seriesTypes,
        private ResultHandler $resultHandler,
    ) {}

    #[\Override]
    public function formatOf(string $path): ?NamingFormat
    {
        $titlePath = $this->titlePaths->getTitlePath($path);
        if ($titlePath === '') {
            return null;
        }
        $held = $this->seriesTypes->heldAt($titlePath)->log($this->resultHandler, __METHOD__);
        $series = $held->isSuccess() ? $held->getValue() : null;
        if ($series === null) {
            return null;
        }
        $type = $series->type ?? SonarrSeriesType::Standard;
        if ($type === SonarrSeriesType::Standard) {
            return NamingFormat::StandardEpisode;
        }
        if (preg_match(self::EPISODES, basename($path), $match) !== 1) {
            return $type->episodeFormat(null, true);
        }
        $season = (int) $match['season'];

        return $type->episodeFormat($season, $type === SonarrSeriesType::Anime && $this->allNumbered($series->mediaTitleId, $season, self::episodes($match['first'], $match['rest'])));
    }

    /** @param list<int> $episodes */
    private function allNumbered(int $mediaTitleId, int $season, array $episodes): bool
    {
        $numbered = $this->seriesTypes->haveAbsoluteNumbers($mediaTitleId, $season, $episodes)->log($this->resultHandler, __METHOD__);

        return $numbered->isSuccess() && $numbered->getValue();
    }

    /**
     * The episodes of `S01E01`, or of the range from its first to its last, which `-E03` and `-03`
     * end and `E02E03` lists.
     *
     * @return list<int>
     */
    private static function episodes(string $first, string $rest): array
    {
        preg_match_all('/\d+/', $rest, $others);
        $numbers = [(int) $first, ...array_map(intval(...), $others[0])];
        $last = max($numbers);

        return $last - (int) $first < 100 ? range(min($numbers), $last) : $numbers;
    }
}
