<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionTypes;
use App\Core\TitlePage;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\Json;
use App\Core\Utils\ListWords;
use App\MetadataProvider\NfoIds\NfoAlbumIdConflicts;
use App\Nfo\Reading\NfoProblem;
use App\Nfo\Reading\NfoState;
use App\Nfo\Source\NfoColumnGroups;
use App\Nfo\Writing\NfoFieldName;

/**
 * The sentences the Sources tab says of a title's NFO files, one per thing worth knowing. A release's
 * text file that is no NFO has none, because nothing is wrong.
 *
 * @phpstan-type Line = array{tone: StatusTone, text: string, href: string}
 */
final class NfoSourceText
{
    /** The tags one sentence names before it counts the rest. */
    private const int TAGS_NAMED = 8;

    /**
     * What became of one file.
     *
     * @param array<string, mixed> $file a row of `NfoDetailRepository`
     * @param list<string> $tags the tags that come from the file, where Tabularr wrote it
     * @return list<Line>
     */
    public static function file(array $file, array $tags = []): array
    {
        $name = Cast::toString($file['file_name'] ?? '');
        $statuses = Json::decodeArrayOrEmpty(Cast::toString($file['status_json'] ?? ''));
        $lines = [];
        if (in_array('written', $statuses, true)) {
            $lines[] = self::line(StatusTone::Neutral, self::written($name, $tags));
        } elseif (in_array('numbers_differ', $statuses, true)) {
            $lines[] = self::line(StatusTone::Warning, self::numbers($name, $file));
        } elseif (in_array('unreadable', $statuses, true)) {
            $lines[] = self::line(StatusTone::Warning, self::unreadable($name, $file));
        }
        if (in_array('locked', $statuses, true)) {
            $lines[] = self::line(StatusTone::Neutral, $name . ' is marked locked, which asks tools to leave it as it is.');
        }

        return $lines;
    }

    /**
     * Whom an `artist.nfo` speaks of, where it speaks of nobody.
     *
     * @param array<string, mixed> $file a row of `NfoDetailRepository::artistFile()`
     * @return list<Line>
     */
    public static function artist(array $file): array
    {
        $fileName = Cast::toString($file['file_name'] ?? '');
        $name = Cast::toString($file['name'] ?? '');
        $artist = $name === '' ? 'the one it names' : 'called ' . $name;
        $kind = Cast::toString($file['join_kind'] ?? '');
        $text = match ($kind) {
            'unknown'  => 'No artist here is ' . $artist . ', so ' . $fileName . ' is not used.',
            'several'  => 'More than one artist here is ' . $artist . ', so ' . $fileName . ' is not used.',
            'other_id' => $name . ' has another MusicBrainz ID here than in ' . $fileName . ', so the file is not used.',
            'name', 'musicbrainz' => Cast::toInt($file['is_winner'] ?? 0) === 1 || self::sameArtist($file) ? '' : 'Another ' . $fileName . ' speaks for ' . $name . ', so this one is not used.',
            default    => '',
        };
        // Two libraries, or a copy in an album's folder, give one artist a second file, and nothing is wrong.
        $tone = in_array($kind, ['name', 'musicbrainz'], true) ? StatusTone::Neutral : StatusTone::Warning;

        return [...self::file($file), ...($text === '' ? [] : [self::line($tone, $text)])];
    }

    /** @param array<string, mixed> $file */
    private static function sameArtist(array $file): bool
    {
        $own = strtolower(Cast::toString($file['musicbrainz_artist_id'] ?? ''));

        return $own !== '' && $own === strtolower(Cast::toString($file['winner_artist_id'] ?? ''));
    }

    /**
     * An ID of a file that is left out because its provider holds nothing under it, with when the
     * provider was asked.
     *
     * @param string $scheme the ID's name, such as `TMDB`
     * @param string $provider the provider's name, such as `TMDB` or `TheTVDB`
     * @param string $asked when the provider was asked, in the date setting's absolute form
     * @return Line
     */
    public static function unheldId(string $fileName, string $scheme, string $id, string $provider, string $asked): array
    {
        return self::line(StatusTone::Warning, sprintf(
            'The %s ID %s in %s is left out, because %s holds nothing under it. %s was asked %s.',
            $scheme,
            $id,
            $fileName,
            $provider,
            $provider,
            $asked,
        ));
    }

    /**
     * The IDs of an album's file that are not used, because Lidarr or the tracks' tags name others.
     *
     * @param list<array{field: string, source: string, file: string, other: string}> $conflicts
     * @return list<Line>
     */
    public static function albumIds(string $fileName, array $conflicts): array
    {
        return array_map(static fn(array $conflict): array => self::line(StatusTone::Warning, $conflict['field'] === 'musicbrainz_release_id' ? sprintf(
            'The IDs of %s are not used, because the NFO file of %s names the same MusicBrainz release, and the two albums%s.',
            $fileName,
            $conflict['other'],
            $conflict['source'] === NfoAlbumIdConflicts::ALBUM_TITLE ? ' have other titles' : '\' tracks name other releases',
        ) : sprintf(
            'The IDs of %s are not used, because its MusicBrainz %s ID is not the one %s.',
            $fileName,
            $conflict['field'] === 'musicbrainz_artist_id' ? 'artist' : 'release group',
            $conflict['source'] === NfoAlbumIdConflicts::TAGS ? 'in the tracks\' tags' : (ConnectionTypes::find($conflict['source'])->label ?? $conflict['source']) . ' gives',
        )), $conflicts);
    }

    /**
     * What a series' episodes take from their NFO files.
     *
     * @param array{episodes: int, speaking: int, written: int, differ: int, unreadable: int} $counts
     * @param int $fromWritten the episodes that take values from a file Tabularr wrote
     * @return list<Line>
     */
    public static function series(array $counts, int $titleId, int $fromWritten = 0): array
    {
        $lines = [];
        if ($counts['speaking'] > 0) {
            $lines[] = self::line(StatusTone::Success, sprintf(
                '%s of %s %s values from an NFO file.',
                CountFormatter::format($counts['speaking']),
                CountFormatter::withNoun(max($counts['episodes'], $counts['speaking']), 'episode', 'episodes'),
                $counts['speaking'] === 1 ? 'takes' : 'take',
            ));
        }
        if ($counts['written'] > 0) {
            $lines[] = self::line(StatusTone::Neutral, 'Tabularr wrote ' . CountFormatter::withNoun($counts['written'], 'episode NFO file', 'episode NFO files') . '. ' . match (true) {
                $fromWritten === 0 => 'Other sources have all ' . ($counts['written'] === 1 ? 'its' : 'their') . ' values.',
                $fromWritten === 1 => '1 episode takes values from its file that no other source has.',
                default            => CountFormatter::format($fromWritten) . ' episodes take values from their files that no other source has.',
            }, 'written', $titleId);
        }
        if ($counts['differ'] > 0) {
            $lines[] = self::line(StatusTone::Warning, $counts['differ'] === 1
                ? '1 NFO file holds another episode number than its video\'s name, so it gives no values.'
                : CountFormatter::format($counts['differ']) . ' NFO files hold another episode number than their video\'s name, so they give no values.', 'numbers_differ', $titleId);
        }
        if ($counts['unreadable'] > 0) {
            $lines[] = self::line(
                StatusTone::Warning,
                CountFormatter::withNoun($counts['unreadable'], 'NFO file', 'NFO files') . ' could not be read.',
                'unreadable',
                $titleId,
            );
        }

        return $lines;
    }

    /** @param list<string> $tags */
    private static function written(string $name, array $tags): string
    {
        if ($tags === []) {
            return 'Tabularr wrote ' . $name . ', and other sources have all its values.';
        }
        $labels = array_map(NfoFieldName::label(...), array_slice($tags, 0, self::TAGS_NAMED));
        $more = count($tags) - count($labels);

        return sprintf(
            'Tabularr wrote %s. %s %s from it, because no other source has %s.',
            $name,
            ListWords::joined($more > 0 ? [...$labels, CountFormatter::format($more) . ' more'] : $labels),
            count($tags) === 1 ? 'comes' : 'come',
            count($tags) === 1 ? 'it' : 'them',
        );
    }

    /**
     * Why a block gives no values. A block that names an episode of the video speaks for it, so a
     * wrong one is compared with the episodes no block of the file speaks for.
     *
     * @param array<string, mixed> $file a row of `NfoDetailRepository::episodeFile()`
     */
    private static function numbers(string $name, array $file): string
    {
        $wrong = [];
        $spoken = [];
        $spokenIds = [];
        foreach (Json::decodeArrayOrEmpty(Cast::toString($file['blocks'] ?? '')) as $block) {
            [$season, $first, $last, $fits, $entryId] = is_array($block) ? [...array_values($block), null, null, null, null, null] : [null, null, null, null, null];
            if ($season === null || $first === null || $fits === null) {
                continue;
            }
            $spokenIds[] = Cast::toInt($entryId);
            foreach (range(Cast::toInt($first), max(Cast::toInt($first), Cast::toInt($last))) as $number) {
                if (Cast::toInt($fits) === 1) {
                    $spoken[] = [Cast::toInt($season), $number];
                } else {
                    $wrong[] = [Cast::toInt($season), $number];
                }
            }
        }
        $episodes = self::episodes($file);
        $held = self::numbersOf($episodes);
        if ($wrong === [] || $held === []) {
            return $name . ' holds another episode number than its video\'s name, so it gives no values.';
        }
        $left = self::numbersOf(array_filter($episodes, static fn(array $episode): bool => !in_array($episode[2], $spokenIds, true) && !in_array([$episode[0], $episode[1]], $spoken, true)));
        $those = static fn(int $count): string => $count === 1 ? ' for that episode.' : ' for those episodes.';
        $says = EpisodeCode::ofFile($wrong);

        return match (true) {
            $spoken === [] => sprintf('The NFO file says %s and its video\'s name says %s, so it gives no values.', $says, EpisodeCode::ofFile($held)),
            $left === []   => sprintf('The NFO file also says %s, which its video\'s name does not, so it gives no values%s', $says, $those(count($wrong))),
            default        => sprintf('The NFO file says %s where its video\'s name says %s, so it gives no values%s', $says, EpisodeCode::ofFile($left), $those(count($left))),
        };
    }

    /**
     * @param array<int, array{int, int, int}> $episodes
     * @return list<array{int, int}>
     */
    private static function numbersOf(array $episodes): array
    {
        return array_map(static fn(array $episode): array => [$episode[0], $episode[1]], array_values($episodes));
    }

    /**
     * The episodes of the file's video, each with its season, its number, and its entry's ID.
     *
     * @param array<string, mixed> $file a row of `NfoDetailRepository::episodeFile()`
     * @return list<array{int, int, int}>
     */
    public static function episodes(array $file): array
    {
        return array_map(
            static fn(array $episode): array => [Cast::toInt($episode[0] ?? null), Cast::toInt($episode[1] ?? null), Cast::toInt($episode[2] ?? null)],
            array_values(array_filter(Json::decodeArrayOrEmpty(Cast::toString($file['episodes'] ?? '')), is_array(...))),
        );
    }

    /** @param array<string, mixed> $file */
    private static function unreadable(string $name, array $file): string
    {
        $line = Cast::toInt($file['problem_line'] ?? 0);
        $problem = NfoProblem::tryFrom(Cast::toString($file['problem_kind'] ?? ''))?->sentence() ?? match (NfoState::tryFrom(Cast::toString($file['state_kind'] ?? ''))) {
            NfoState::TooLarge  => 'The file is too large.',
            NfoState::WrongRoot => 'The file speaks of something else than its place and name say.',
            default             => '',
        };

        return trim($name . ' could not be read' . ($line > 0 ? ', at line ' . $line : '') . '. ' . $problem);
    }

    /** @return Line */
    private static function line(StatusTone $tone, string $text, string $status = '', int $titleId = 0): array
    {
        return ['tone' => $tone, 'text' => $text, 'href' => $status === '' ? '' : self::filesHref($status, $titleId)];
    }

    /** The table of a title's videos whose NFO file has a status. It names the title by its id, because a folder's name may not be UTF-8. */
    private static function filesHref(string $status, int $titleId): string
    {
        return TitlePage::path($titleId, query: [
            'temp_filters'     => Json::encodeValue([
                ['source' => NfoColumnGroups::FILE, 'field' => 'state', 'operator' => 'eq', 'values' => [$status], 'connector' => 'and', 'enabled' => true],
            ], JSON_UNESCAPED_SLASHES) ?? '[]',
            'filter_preset_id' => '__none__',
            'library_ids'      => '__all__',
            'type'             => MediaKind::Series->value,
        ]);
    }
}
