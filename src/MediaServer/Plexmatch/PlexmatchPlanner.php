<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\MetadataProvider\EpisodeMap\EpisodeMatch;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderMembers;

/**
 * Plans the lines of a series for the order Plex shows it in.
 *
 * A file gets a line where the episode map is sure of its one episode, the order lists that
 * episode, and the file's name says another number. A line never puts a file on a number another
 * file keeps, because Plex takes two files at one number for two versions of one episode. A
 * release's sample beside a file of its episode that a media manager lists is left out, and so is a
 * short one beside a longer file of its episode where no media manager lists either.
 */
final class PlexmatchPlanner
{
    /**
     * @param list<PlexmatchSourceFile> $files
     * @param array<int, EpisodeMatch> $matches Keyed by entry id.
     */
    public static function plan(array $files, array $matches, EpisodeOrderMembers $order): PlexmatchPlan
    {
        $files = self::withoutSamples($files);
        $numbers = self::numbers($order);
        $doubles = 0;
        $unsure = 0;
        $right = 0;
        $wanted = [];
        $kept = [];
        $own = [];
        foreach ($files as $file) {
            if ($file->named && count($file->ownPlaces) === 1) {
                $own[$file->path] = $file->ownPlaces[0];
            }
            $match = $file->holdsOneEpisode() && !self::breaksTheLine($file->path) ? $matches[$file->entryIds[0]] ?? null : null;
            $target = $match === null ? null : self::target($match, $numbers);
            if ($target === null) {
                $doubles += $file->holdsOneEpisode() ? 0 : 1;
                $unsure += $file->holdsOneEpisode() ? 1 : 0;
                $kept[] = $file;
                continue;
            }
            $line = new PlexmatchLine($file->path, $target[0], $target[1]);
            if ($file->named && $file->ownPlaces === [$line->place()]) {
                $right++;
                $kept[] = $file;
                continue;
            }
            $wanted[] = ['file' => $file, 'line' => $line];
        }
        $lines = self::withoutTaken($wanted, $kept);
        usort($lines, static fn(PlexmatchLine $a, PlexmatchLine $b): int => strnatcmp($a->path, $b->path));

        return new PlexmatchPlan($lines, array_map(static fn(PlexmatchSourceFile $file): string => $file->path, $files), $right, $doubles, $unsure, count($wanted) - count($lines), $own);
    }

    /**
     * The lines of exactly the files Plex shows as the wrong episode, each at the number Plex's own
     * listing has its episode at, for a series whose order has every file at its own number while
     * Plex shows some wrong. A file keeps no line where another file keeps that number, as in
     * {@see plan()}, and every other file keeps its own number.
     *
     * @param list<PlexmatchSourceFile> $files
     * @param array<string, array{int, int}|null> $places The number of each file Plex shows wrong, by its path in the series folder, null where Plex's listing gives it none.
     */
    public static function shownWrong(array $files, array $places): PlexmatchPlan
    {
        $files = self::withoutSamples($files);
        $wanted = [];
        $kept = [];
        $own = [];
        $unsure = 0;
        $doubles = 0;
        $notListed = 0;
        foreach ($files as $file) {
            if ($file->named && count($file->ownPlaces) === 1) {
                $own[$file->path] = $file->ownPlaces[0];
            }
            $notListed += array_key_exists($file->path, $places) && $places[$file->path] === null ? 1 : 0;
            $place = $places[$file->path] ?? null;
            if ($place === null || !$file->holdsOneEpisode() || self::breaksTheLine($file->path)) {
                $doubles += $place !== null && !$file->holdsOneEpisode() ? 1 : 0;
                $unsure += $place !== null && $file->holdsOneEpisode() ? 1 : 0;
                $kept[] = $file;
                continue;
            }
            $wanted[] = ['file' => $file, 'line' => new PlexmatchLine($file->path, $place[0], $place[1])];
        }
        $lines = self::withoutTaken($wanted, $kept);
        usort($lines, static fn(PlexmatchLine $a, PlexmatchLine $b): int => strnatcmp($a->path, $b->path));

        return new PlexmatchPlan($lines, array_map(static fn(PlexmatchSourceFile $file): string => $file->path, $files), count($files) - count($wanted) - $unsure - $doubles - $notListed, $doubles, $unsure, count($wanted) - count($lines), $own, shownWrong: true, notListed: $notListed);
    }

    /**
     * The files without a release's sample that no media manager lists where a media manager lists
     * another file of the same episodes, or, where none lists either, where the sample is a short one,
     * {@see PlexmatchSourceFile::isShortSample()}, beside a longer file of the same episodes. The
     * library keeps such a sample as a second video of its episode, which Remove Release Leftover
     * Files cleans up, and it is no video of the episode to Plex's order: the episode keeps its line
     * and the sample gets none.
     *
     * @param list<PlexmatchSourceFile> $files
     * @return list<PlexmatchSourceFile>
     */
    private static function withoutSamples(array $files): array
    {
        $listed = [];
        $longest = [];
        foreach ($files as $file) {
            $episodes = implode(',', $file->entryIds);
            if ($file->listed) {
                $listed[$episodes] = true;
            }
            if (!$file->sample && $file->seconds !== null) {
                $longest[$episodes] = max($longest[$episodes] ?? 0.0, $file->seconds);
            }
        }

        return array_values(array_filter($files, static function (PlexmatchSourceFile $file) use ($listed, $longest): bool {
            if (!$file->sample || $file->listed) {
                return true;
            }
            $episodes = implode(',', $file->entryIds);

            return !isset($listed[$episodes]) && !($file->isShortSample() && ($longest[$episodes] ?? 0.0) > $file->seconds);
        }));
    }

    /** A name with a control character cannot stand on one line of the file. */
    private static function breaksTheLine(string $path): bool
    {
        return preg_match('/[[:cntrl:]]/', $path) === 1;
    }

    /**
     * Where the order puts the match's episode, or null when nothing is sure or it is not there.
     *
     * @param array<string, array{int, int}> $numbers
     * @return array{int, int}|null
     */
    private static function target(EpisodeMatch $match, array $numbers): ?array
    {
        $decided = $match->state === EpisodeMatchState::Sure || $match->state === EpisodeMatchState::Person;

        return $decided && count($match->providerIds) === 1 ? $numbers[$match->providerIds[0]] ?? null : null;
    }

    /**
     * The one place of each episode in the order. An episode the order lists twice has none, and
     * neither has one that shares its number with another, because the line could reach the other.
     *
     * @return array<string, array{int, int}>
     */
    private static function numbers(EpisodeOrderMembers $order): array
    {
        $places = [];
        $at = [];
        foreach ($order->members as $member) {
            if ($member['id'] !== '') {
                $place = $member['season'] . ':' . $member['number'];
                $places[$member['id']][$place] = [$member['season'], $member['number']];
                $at[$place][$member['id']] = true;
            }
        }
        $numbers = [];
        foreach ($places as $id => $of) {
            foreach (count($of) === 1 ? $of : [] as $place => $pair) {
                if (count($at[$place]) === 1) {
                    $numbers[(string) $id] = $pair;
                }
            }
        }

        return $numbers;
    }

    /**
     * The lines whose number no other episode's file holds. A file that loses its line keeps its
     * own number, which another line may want, so this repeats until nothing is dropped. Two files
     * of one episode may share a number, and two episodes the provider joins may not.
     *
     * @param list<array{file: PlexmatchSourceFile, line: PlexmatchLine}> $wanted
     * @param list<PlexmatchSourceFile> $kept
     * @return list<PlexmatchLine>
     */
    private static function withoutTaken(array $wanted, array $kept): array
    {
        do {
            $holders = [];
            foreach ($kept as $file) {
                foreach ($file->ownPlaces as $place) {
                    $holders[$place][$file->entryIds[0] ?? 0] = true;
                }
            }
            foreach ($wanted as ['file' => $file, 'line' => $line]) {
                $holders[$line->place()][$file->entryIds[0] ?? 0] = true;
            }
            $stay = [];
            foreach ($wanted as $one) {
                if (count($holders[$one['line']->place()]) > 1) {
                    $kept[] = $one['file'];
                } else {
                    $stay[] = $one;
                }
            }
            $dropped = count($stay) < count($wanted);
            $wanted = $stay;
        } while ($dropped);

        return array_column($wanted, 'line');
    }
}
