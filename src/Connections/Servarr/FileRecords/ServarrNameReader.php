<?php

declare(strict_types=1);

namespace App\Connections\Servarr\FileRecords;

use App\Connections\Servarr\Clients\ServarrFileRecordClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Cache\LruMemoryCache;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaManager\FileRecords\FileRecordDetails;

/**
 * Tells what a file name states from what Sonarr and Radarr assume for it.
 *
 * Both write a quality and a language of their own when a name states none, so their record does not say
 * which of the two it is. They take that quality from the file's extension and that language from the audio
 * tracks. So the name is given to their own name reader, `GET /parse`, which looks at no file, with an
 * extension they know no quality for. An unstated quality is then Unknown, and an unstated language too.
 *
 * The titles of the series, the episodes, or the movie are taken out of the name first, because a word of a
 * title can be read as a language or a group, as in The French Dispatch. A name that holds nothing else but
 * its numbers states nothing, so nobody is asked about it, and names that differ only in their numbers and
 * titles are asked about once.
 */
class ServarrNameReader
{
    /** An extension that stands for no quality in Sonarr and Radarr. */
    private const string NEUTRAL_EXTENSION = '.webm';

    /** A season with its episodes, such as S01E02, S01E02-E03, or S01E02E03. */
    private const string NUMBERS = '/(?<![\p{L}\p{N}])S(?<season>\d{1,4})[ ._]?E(?<first>\d{1,4})(?<more>(?:[ ._]?-?[ ._]?(?:S\d{1,4})?E\d{1,4}(?!\d)|-\d{1,3}(?![\dpi]))*)(?![\p{L}\p{N}])/iu';

    private const string RESOLUTION = '/(?<!\d)(?:\d{3,4}[pi]|\d{3,4}x\d{3,4}|4k|uhd)(?![\p{L}\p{N}])/iu';

    /** Television, which both also assume for a name with a resolution alone. */
    private const string TELEVISION = '/(?:hd|sd|pd|ds)tv|tv[ ._-]?rip|(?<!\p{L})(?:dsr|tv)(?!\p{L})/iu';

    /** The ID of a title at a provider, as a folder or a file name can carry it. */
    private const string PROVIDER_ID = '/[\[{(](?:tvdb|tmdb|imdb)(?:id)?[-=][^\]})]*[\]})]/iu';

    /** @var LruMemoryCache<array<string, mixed>> */
    private readonly LruMemoryCache $answers;

    public function __construct(private readonly ServarrFileRecordClient $client)
    {
        $this->answers = new LruMemoryCache(256);
    }

    /**
     * What the name states of a release.
     *
     * @param list<string> $titles The titles the name can hold, the series' or the movie's first.
     * @return Result<ServarrNameReading>
     */
    public function details(ServarrContext $context, string $name, array $titles): Result
    {
        $probe = $this->probe($context, $name, $titles);
        if ($probe === null) {
            return self::read(new ServarrNameReading());
        }
        $parsed = $this->parse($context, $probe);
        if ($parsed->isFailure()) {
            return $parsed;
        }
        $info = self::infoOf($parsed->getValue());
        $details = FileRecordDetails::from($info);
        $quality = $details->qualityItself();
        $source = strtolower(Cast::toString($quality['source'] ?? ''));

        return self::read(new ServarrNameReading(
            $details->qualityId() > 0 ? $quality : null,
            !in_array($source, ['television', 'tv'], true) || preg_match(self::TELEVISION, $probe) === 1,
            preg_match(self::RESOLUTION, $probe) === 1,
            $details->hasRevision() ? $details->revision() : null,
            array_any($details->languageIds(), static fn(int $id): bool => $id > 0) ? $details->languages : null,
            $details->releaseGroup,
            $details->edition,
        ));
    }

    /**
     * The quality the media manager gives a file of this name when the name is all it knows.
     *
     * @return Result<FileRecordDetails>
     */
    public function assumed(ServarrContext $context, string $name): Result
    {
        $parsed = $this->parse($context, $name);

        return $parsed->isFailure() ? $parsed : Result::successWithObject(FileRecordDetails::from(self::infoOf($parsed->getValue())), 'The name is read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The IDs of the episodes the name numbers, as Sonarr reads them, or [] when it numbers none of the
     * series'. A season and an episode number are found without Sonarr, unless the series has numbers of its
     * own in release names, and every other form, such as an air date or an absolute number, is read by it.
     *
     * @param list<array<string, mixed>> $episodes The series' episodes as Sonarr answers them.
     * @return Result<list<int>>
     */
    public function episodes(ServarrContext $context, int $seriesId, string $name, array $episodes): Result
    {
        $hasSceneNumbers = array_any($episodes, static fn(array $episode): bool => isset($episode['sceneEpisodeNumber']) || isset($episode['sceneAbsoluteEpisodeNumber']));
        if (!$hasSceneNumbers && preg_match_all(self::NUMBERS, $name, $matches, PREG_SET_ORDER) === 1 && preg_match_all('/\d+/', $matches[0]['more'], $more) <= 1) {
            $first = (int) $matches[0]['first'];
            $next = isset($more[0][0]) ? (int) $more[0][0] : $first;
            if ($next === $first || $next === $first + 1) {
                return self::ids(self::numbered($episodes, (int) $matches[0]['season'], [$first, $next]));
            }
        }
        // Never from the cache, because the series can have other episodes by then.
        $parsed = $this->client->parse($context, $name);
        if ($parsed->isFailure()) {
            return $parsed;
        }
        $answer = $parsed->getValue();
        $series = is_array($answer['series'] ?? null) ? $answer['series'] : [];
        $found = is_array($answer['episodes'] ?? null) ? $answer['episodes'] : [];
        if ($found !== [] && Cast::toInt($series['id'] ?? 0) === $seriesId) {
            return self::ids(array_map(static fn(mixed $episode): int => is_array($episode) ? Cast::toInt($episode['id'] ?? 0) : 0, array_values($found)));
        }
        // The name can give the series a title Sonarr does not know, and the series is known here.
        $info = self::infoOf($answer);
        $numbers = self::ints($info['episodeNumbers'] ?? null);
        if ($numbers !== []) {
            return self::ids(self::numbered($episodes, Cast::toInt($info['seasonNumber'] ?? 0), $numbers));
        }
        $absolute = self::ints($info['absoluteEpisodeNumbers'] ?? null);
        $airDate = Cast::toString($info['airDate'] ?? '');

        return self::ids(self::where($episodes, static fn(array $episode): bool => ($absolute !== [] && in_array(Cast::toInt($episode['absoluteEpisodeNumber'] ?? 0), $absolute, true))
            || ($airDate !== '' && Cast::toString($episode['airDate'] ?? '') === $airDate)));
    }

    /**
     * The name as the media manager's reader is given it, or null when nothing but titles and numbers is in it.
     *
     * @param list<string> $titles
     */
    private function probe(ServarrContext $context, string $name, array $titles): ?string
    {
        $stem = (string) preg_replace(self::PROVIDER_ID, ' ', pathinfo($name, PATHINFO_FILENAME));
        $isSeries = $context->isSonarr();
        $marker = $isSeries ? 'Show' : 'Movie';
        $isMarked = false;
        foreach ($titles as $index => $title) {
            $pattern = self::patternOf($title);
            if ($pattern === null) {
                continue;
            }
            // Only the first title names the series or the movie, so the others go without a mark.
            $replacement = $index === 0 ? $marker : ' ';
            $stem = (string) preg_replace($pattern, $replacement, $stem, 1, $count);
            $isMarked = $isMarked || ($index === 0 && $count > 0);
        }
        $numbers = $isSeries ? self::NUMBERS : '/(?<!\d)(?:19|20)\d{2}(?!\d|[pi](?!\p{L}))/u';
        $mark = $isSeries ? 'S01E01' : '2000';
        $stem = (string) preg_replace($numbers, $mark, $stem, 1, $isNumbered);
        $rest = str_replace([$isMarked ? $marker : "\0", $isNumbered > 0 ? $mark : "\0"], ' ', $stem);
        if ($isSeries && $isNumbered === 0) {
            $rest = (string) preg_replace('/(?<!\d)(?:\d{4}[ ._-]\d{2}[ ._-]\d{2}|\d{1,4})(?![\p{L}\p{N}])/u', ' ', $rest);
        }
        if (preg_match('/[\p{L}\p{N}]/u', $rest) !== 1) {
            return null;
        }
        // A group in brackets is read at the start of a name, so the name keeps its order where it can.
        $keepsOrder = $isMarked && ($isNumbered > 0 || str_starts_with($stem, '['));

        return ($keepsOrder ? $stem : ($isSeries ? 'Show - S01E01 - ' : 'Movie (2000) ') . trim($rest)) . self::NEUTRAL_EXTENSION;
    }

    /** A pattern that finds a title whatever stands between its words, or null for one without a word. */
    private static function patternOf(string $title): ?string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $title, -1, PREG_SPLIT_NO_EMPTY);

        return $words === false || $words === [] ? null
            : '/(?<![\p{L}\p{N}])' . implode('[^\p{L}\p{N}]*', array_map(static fn(string $word): string => preg_quote($word, '/'), $words)) . '(?![\p{L}\p{N}])/iu';
    }

    /** @return Result<array<string, mixed>> */
    private function parse(ServarrContext $context, string $name): Result
    {
        $key = $context->getConnectionKey() . "\0" . $name;
        $known = $this->answers->get($key);
        if ($known !== null) {
            return Result::successWithArray($known, 'The name was read before.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $read = $this->client->parse($context, $name);
        if ($read->isSuccess()) {
            $this->answers->put($key, $read->getValue());
        }

        return $read;
    }

    /**
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private static function infoOf(array $answer): array
    {
        return Cast::toStringKeyedArray($answer['parsedEpisodeInfo'] ?? $answer['parsedMovieInfo'] ?? []);
    }

    /** @return list<int> */
    private static function ints(mixed $values): array
    {
        return is_array($values) ? array_values(array_map(Cast::toInt(...), $values)) : [];
    }

    /**
     * @param list<array<string, mixed>> $episodes
     * @param list<int> $numbers
     * @return list<int>
     */
    private static function numbered(array $episodes, int $season, array $numbers): array
    {
        return self::where($episodes, static fn(array $episode): bool => Cast::toInt($episode['seasonNumber'] ?? -1) === $season && in_array(Cast::toInt($episode['episodeNumber'] ?? -1), $numbers, true));
    }

    /**
     * @param list<array<string, mixed>> $episodes
     * @param \Closure(array<string, mixed>): bool $is
     * @return list<int>
     */
    private static function where(array $episodes, \Closure $is): array
    {
        return array_map(static fn(array $episode): int => Cast::toInt($episode['id'] ?? 0), array_values(array_filter($episodes, $is)));
    }

    /**
     * @param list<int> $ids
     * @return Result<list<int>>
     */
    private static function ids(array $ids): Result
    {
        $ids = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        sort($ids);

        return Result::successWithArray($ids, 'The name numbers ' . count($ids) . ' episodes.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<ServarrNameReading> */
    private static function read(ServarrNameReading $reading): Result
    {
        return Result::successWithObject($reading, 'The name is read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
