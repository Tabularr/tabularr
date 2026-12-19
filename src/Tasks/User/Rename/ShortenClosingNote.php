<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Utils\NameMark;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;

/**
 * The closing sentence of a run of Shorten Long Paths for Windows: which title folders Shorten
 * the Title Folder renamed or kept, how many files failed because their show's title would no
 * longer match the other episodes in their folder, which files an earlier run cut differently from
 * the other episodes in their folder, and which folders to shorten for the files that still did
 * not fit.
 *
 * Each list names at most {@see ListWords::LISTED} folders, the ones that need the most, and says
 * how many there are in all, because the Task Dashboard row, the toast, the Events page, and a
 * notification show the sentence, and Run Info lists each folder with the files in it. A list of
 * a few names each folder in a sentence of its own.
 */
final class ShortenClosingNote
{
    /**
     * @param int $tooLong How many files of the run could not be shortened enough.
     * @param array<string, array{loss: int, enough: bool}> $foldersToShorten By folder name, the
     *        most characters any of its files needs it to lose, and whether a shorter name can
     *        make room at all.
     * @param list<TitleFolderPlan> $plans What Shorten the Title Folder decided for each title.
     * @param int $unmatched How many files of the run fit only with a show's title the other
     *        episodes in their folder do not have.
     * @param list<string> $cutEarlier The names of the files whose show's title an earlier run cut
     *        shorter than the other episodes' in their folder.
     */
    public static function of(bool $dryRun, int $tooLong, array $foldersToShorten, array $plans, int $unmatched = 0, array $cutEarlier = []): string
    {
        $sentences = [
            ...self::renamed(array_values(array_filter($plans, static fn(TitleFolderPlan $plan): bool => $plan->changes())), $dryRun),
            ...self::kept(array_values(array_filter($plans, static fn(TitleFolderPlan $plan): bool => !$plan->changes()))),
        ];
        if ($tooLong > 0) {
            $files = CountFormatter::withNoun($tooLong, 'file', 'files');
            $sentences[] = $dryRun
                ? sprintf('%s would fail, because %s cannot be shortened enough.', $files, $tooLong === 1 ? 'its name' : 'their names')
                : sprintf('%s failed, because %s could not be shortened enough.', $files, $tooLong === 1 ? 'its name' : 'their names');
        }
        if ($unmatched > 0) {
            $files = CountFormatter::withNoun($unmatched, 'file', 'files');
            $sentences[] = $dryRun
                ? sprintf('%s would fail, because %s would no longer match the other episodes in %s.', $files, $unmatched === 1 ? 'its show\'s title' : 'their show\'s titles', $unmatched === 1 ? 'its folder' : 'their folders')
                : sprintf('%s failed, because %s would no longer match the other episodes in %s.', $files, $unmatched === 1 ? 'its show\'s title' : 'their show\'s titles', $unmatched === 1 ? 'its folder' : 'their folders');
        }
        if ($cutEarlier !== []) {
            $sentences[] = self::cutEarlier($dryRun, $cutEarlier);
        }
        if ($tooLong > 0 || $unmatched > 0) {
            $sentences = [...$sentences, ...self::toShorten($foldersToShorten)];
        }

        return implode(' ', $sentences);
    }

    /**
     * The files whose show's title an earlier run cut differently, by name, or three of them and how
     * many there are in all.
     *
     * @param list<string> $names
     */
    private static function cutEarlier(bool $dryRun, array $names): string
    {
        $verb = $dryRun ? 'would fail' : 'failed';
        $count = count($names);

        return match (true) {
            $count === 1                => sprintf('The file %s %s, because an earlier run cut its show\'s title differently from the other episodes in its folder.', self::quoted($names), $verb),
            $count <= ListWords::LISTED => sprintf('The files %s %s, because an earlier run cut their show\'s titles differently from the other episodes in their folders.', self::quoted($names), $verb),
            default                     => sprintf(
                NameMark::fromStars('%s files %s, such as %s, because an earlier run cut their show\'s titles differently from the other episodes in their folders; *Run Info* lists each one.'),
                CountFormatter::format($count),
                $verb,
                self::quoted(array_slice($names, 0, ListWords::LISTED)),
            ),
        };
    }

    /**
     * One sentence for each title folder renamed, or in a dry run to be renamed, with how many
     * files of the run that lets fit, or one for them all, with the three that let the most fit.
     *
     * @param list<TitleFolderPlan> $plans
     * @return list<string>
     */
    private static function renamed(array $plans, bool $dryRun): array
    {
        if (count($plans) <= ListWords::LISTED) {
            return array_map(static function (TitleFolderPlan $plan) use ($dryRun): string {
                $files = CountFormatter::withNoun(count($plan->fitted), 'file', 'files');

                return $dryRun
                    ? sprintf('The title folder "%s" would be renamed to "%s" through %s, which would let %s of this run fit.', $plan->oldName(), $plan->newName, $plan->manager, $files)
                    : sprintf('The title folder "%s" was renamed to "%s" through %s, which let %s of this run fit.', $plan->oldName(), $plan->newName, $plan->manager, $files);
            }, $plans);
        }
        usort($plans, static fn(TitleFolderPlan $a, TitleFolderPlan $b): int => count($b->fitted) <=> count($a->fitted));
        $files = CountFormatter::withNoun(array_sum(array_map(static fn(TitleFolderPlan $plan): int => count($plan->fitted), $plans)), 'file', 'files');

        return [sprintf(
            NameMark::fromStars('%s title folders %s through %s, such as %s, which %s %s of this run fit; *Run Info* lists each one.'),
            CountFormatter::format(count($plans)),
            $dryRun ? 'would be renamed' : 'were renamed',
            ListWords::bounded(array_values(array_unique(array_map(static fn(TitleFolderPlan $plan): string => $plan->manager, $plans)))),
            self::quoted(array_map(static fn(TitleFolderPlan $plan): string => $plan->oldName(), array_slice($plans, 0, ListWords::LISTED))),
            $dryRun ? 'would let' : 'let',
            $files,
        )];
    }

    /**
     * One sentence for each title folder that keeps its name, with why, or one for the most common
     * reason, with three of its folders, and a count of the folders kept for other reasons.
     *
     * @param list<TitleFolderPlan> $plans
     * @return list<string>
     */
    private static function kept(array $plans): array
    {
        if (count($plans) <= ListWords::LISTED) {
            return array_map(static fn(TitleFolderPlan $plan): string => sprintf('The title folder "%s" keeps its name, because %s.', $plan->oldName(), $plan->reason), $plans);
        }
        $byReason = [];
        foreach ($plans as $plan) {
            $byReason[$plan->reason][] = $plan->oldName();
        }
        // The most common reason first, and of reasons as common, the one met first.
        $reasons = array_keys($byReason);
        usort($reasons, static fn(int|string $a, int|string $b): int => count($byReason[$b]) <=> count($byReason[$a]));
        $reason = (string) $reasons[0];
        $named = $byReason[$reason];
        $sentences = [match (true) {
            count($named) === 1                  => sprintf('The title folder "%s" keeps its name, because %s.', $named[0], $reason),
            count($named) <= ListWords::LISTED   => sprintf('The title folders %s keep their names, each because %s.', self::quoted($named), $reason),
            default                              => sprintf('%s title folders keep their names, such as %s, each because %s.', CountFormatter::format(count($named)), self::quoted(array_slice($named, 0, ListWords::LISTED)), $reason),
        }];
        $others = count($plans) - count($named);
        if ($others > 0) {
            $sentences[] = $others === 1
                ? '1 more title folder keeps its name for another reason.'
                : CountFormatter::format($others) . ' more title folders keep their names for other reasons.';
        }
        $sentences[] = NameMark::fromStars('*Run Info* lists each one.');

        return $sentences;
    }

    /**
     * The folders to shorten for the files that failed, the ones that need the most first.
     *
     * @param array<string, array{loss: int, enough: bool}> $folders
     * @return list<string>
     */
    private static function toShorten(array $folders): array
    {
        $sentences = [];
        $enough = [];
        $notEnough = [];
        foreach ($folders as $folder => $need) {
            if ($need['enough']) {
                $enough[(string) $folder] = $need['loss'];
            } else {
                $notEnough[(string) $folder] = $need['loss'];
            }
        }
        // arsort keeps the order folders were met in among those that need as much.
        arsort($enough);
        arsort($notEnough);

        $byLoss = [];
        foreach (array_slice($enough, 0, ListWords::LISTED, true) as $folder => $loss) {
            $byLoss[] = sprintf('"%s" by at least %s', $folder, CountFormatter::withNoun($loss, 'character', 'characters'));
        }
        $count = count($enough);
        $sentences[] = match (true) {
            $count === 0                 => '',
            $count === 1                 => 'Shorten the name of the folder ' . ListWords::joined($byLoss) . '.',
            $count <= ListWords::LISTED  => 'Shorten the names of the folders ' . ListWords::joined($byLoss) . '.',
            default                      => sprintf(NameMark::fromStars('Shorten the names of %s folders, such as %s; *Run Info* lists each one.'), CountFormatter::format($count), ListWords::joined($byLoss)),
        };

        $names = self::quoted(array_map(strval(...), array_keys(array_slice($notEnough, 0, ListWords::LISTED, true))));
        $sentences[] = match (true) {
            $notEnough === []                      => '',
            count($notEnough) <= ListWords::LISTED => sprintf(
                'A shorter name for the folder %s does not make enough room on its own, because %s file names are too long even with the fewest characters kept.',
                $names,
                count($notEnough) === 1 ? 'its' : 'their',
            ),
            default                                => sprintf(
                NameMark::fromStars('A shorter name does not make enough room on its own for %s folders, such as %s, because their file names are too long even with the fewest characters kept; *Run Info* lists each one.'),
                CountFormatter::format(count($notEnough)),
                $names,
            ),
        };

        return array_values(array_filter($sentences, static fn(string $sentence): bool => $sentence !== ''));
    }

    /**
     * The names in quotation marks, joined as a sentence lists them.
     *
     * @param list<string> $names
     */
    private static function quoted(array $names): string
    {
        return ListWords::joined(array_map(static fn(string $name): string => '"' . $name . '"', $names));
    }
}
