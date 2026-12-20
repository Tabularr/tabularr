<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\ListWords;

/**
 * Matches a subtitle file to the video it belongs to. The inventory uses it for the files
 * beside a video, and received files use it for the files a user drops.
 *
 * A user's placement wins, then a name that starts with the video's stem, then the episodes
 * the name names. A name that names two episodes matches only a video holding exactly those
 * two, and two videos holding the one episode named are ambiguous. Runtime is never
 * evidence. See docs/SUBTITLE_MANAGER.md "The inventory".
 */
final readonly class VideoMatcher
{
    public function __construct(
        private EpisodeEvidenceParser $episodeParser,
    ) {}

    /** @param list<VideoMatchCandidate> $candidates */
    public function match(string $fileName, array $candidates, ?int $placedVideoId = null): VideoMatch
    {
        if ($placedVideoId !== null) {
            foreach ($candidates as $candidate) {
                if ($candidate->videoId === $placedVideoId) {
                    return VideoMatch::matched([$candidate], new MatchEvidence(MatchEvidenceKind::UserPlacement));
                }
            }
        }

        return $this->matchMany([$fileName], $candidates)[$fileName];
    }

    /**
     * Match every file of one folder against the same videos, indexing their stems once.
     *
     * @param list<string> $fileNames
     * @param list<VideoMatchCandidate> $candidates
     * @return array<string, VideoMatch> keyed by file name
     */
    public function matchMany(array $fileNames, array $candidates): array
    {
        $byStem = [];
        foreach ($candidates as $candidate) {
            if ($candidate->stem !== '') {
                $byStem[strtolower($candidate->stem)][] = $candidate;
            }
        }

        $matches = [];
        foreach ($fileNames as $fileName) {
            $stemMatches = self::longestStemMatch($fileName, $byStem);
            $matches[$fileName] = $stemMatches !== []
                ? VideoMatch::matched($stemMatches, new MatchEvidence(MatchEvidenceKind::ExactStem))
                : $this->matchByEpisode($fileName, $candidates);
        }

        return $matches;
    }

    /**
     * The candidates whose stem the name starts with, followed by a dot. Only the longest
     * such stem counts, so `Film.Part2.en.srt` belongs to `Film.Part2.mkv` rather than to
     * `Film.mkv`. Each dot of the name is one lookup.
     *
     * @param array<string, non-empty-list<VideoMatchCandidate>> $byStem
     * @return list<VideoMatchCandidate>
     */
    private static function longestStemMatch(string $fileName, array $byStem): array
    {
        $name = strtolower($fileName);
        $dot = strrpos($name, '.');
        while ($dot !== false && $dot > 0) {
            $prefix = substr($name, 0, $dot);
            if (isset($byStem[$prefix])) {
                return $byStem[$prefix];
            }
            $dot = strrpos($name, '.', $dot - strlen($name) - 1);
        }

        return [];
    }

    /** @param list<VideoMatchCandidate> $candidates */
    private function matchByEpisode(string $fileName, array $candidates): VideoMatch
    {
        $references = $this->episodeParser->parse($fileName);
        if ($references === []) {
            return VideoMatch::unmatched(MatchOutcome::NoEvidence, 'No episode number in the name.');
        }

        $named = self::distinctEpisodes($references);
        $matches = array_values(array_filter(
            $candidates,
            static fn(VideoMatchCandidate $candidate): bool => self::holds($candidate, $references),
        ));

        if (count($matches) === 1) {
            $evidence = new MatchEvidence(MatchEvidenceKind::fromNotation($references[0]->notation), $references[0]->text);

            return VideoMatch::matched($matches, $evidence);
        }

        if (count($named) > 1) {
            return VideoMatch::unmatched(MatchOutcome::Ambiguous, sprintf(
                'The name holds %s episodes, %s.',
                CountFormatter::format(count($named)),
                ListWords::joined($named),
            ));
        }

        if ($matches !== []) {
            return VideoMatch::unmatched(MatchOutcome::Ambiguous, sprintf('%s videos match %s.', CountFormatter::format(count($matches)), $named[0]));
        }

        return VideoMatch::unmatched(MatchOutcome::NoVideo, sprintf('No video matches %s.', $named[0]));
    }

    /**
     * Whether a video holds the episodes a name names, each in the season it names, or in any
     * season where it names none. A name naming several episodes matches only a video holding
     * exactly those.
     *
     * @param non-empty-list<EpisodeReference> $references
     */
    private static function holds(VideoMatchCandidate $candidate, array $references): bool
    {
        $isNamed = static fn(array $episode, EpisodeReference $reference): bool => $episode[1] === $reference->episode
            && ($reference->season === null || $episode[0] === $reference->season);
        if (!array_all($references, static fn(EpisodeReference $reference): bool => array_any($candidate->episodes, static fn(array $episode): bool => $isNamed($episode, $reference)))) {
            return false;
        }

        $first = $references[0];

        return array_all($references, static fn(EpisodeReference $reference): bool => [$reference->season, $reference->episode] === [$first->season, $first->episode])
            || array_all($candidate->episodes, static fn(array $episode): bool => array_any($references, static fn(EpisodeReference $reference): bool => $isNamed($episode, $reference)));
    }

    /**
     * Each episode named, written as `S01E04`, or as `episode 5` when no season is named.
     *
     * @param non-empty-list<EpisodeReference> $references
     * @return non-empty-list<string>
     */
    private static function distinctEpisodes(array $references): array
    {
        $codes = [];
        foreach ($references as $reference) {
            $codes[] = $reference->season === null
                ? 'episode ' . $reference->episode
                : EpisodeCode::episode($reference->season, $reference->episode);
        }

        return array_values(array_unique($codes));
    }
}
