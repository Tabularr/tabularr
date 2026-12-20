<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/** The sentences a run of locks reports a series or a movie with. */
final class LockText
{
    /** How the line of a library that shows the series or movie as another one ends. */
    public const string SHOWN_AS_ANOTHER_WORK = ' library shows it as another series or movie, and is skipped.';

    /**
     * What a run says of the locks it kept on another server than the one the connection reaches
     * now, as the server's own ID tells them apart.
     *
     * @param string $app The server's product name, such as Plex.
     */
    public static function elsewhere(string $app): string
    {
        return 'Tabularr locked fields here on another ' . $app . ' server than the one at this address now, by the ID the server gives itself. They are left, and Undo Lock and Unlock reach them once that server answers here again. When it will not come back, Forget Earlier Server in ' . NameMark::of(SettingsPath::Connections->value) . ' forgets them.';
    }

    /** @param array<string, int> $counts by field */
    public static function counted(array $counts): string
    {
        return ListWords::joined(self::words($counts));
    }

    /**
     * What a run did, by the fields it changed and how many items of each kind it changed them of,
     * such as "the titles and summaries of 1 series and 13 episodes", or "14 titles and 13 summaries
     * of 1 series and 13 episodes" where a field was not changed of every item. It counts items
     * rather than fields alone, because one series of 13 episodes is not 13 titles.
     *
     * @param array<string, int> $items by kind
     * @param array<string, int> $counts by field
     */
    public static function of(array $items, array $counts): string
    {
        $total = array_sum($items);
        $changed = array_values(array_filter(LockField::cases(), static fn(LockField $field): bool => ($counts[$field->value] ?? 0) > 0));
        $each = array_all($changed, static fn(LockField $field): bool => $counts[$field->value] === $total);
        $fields = array_map(
            static fn(LockField $field): string => $each ? ($total === 1 ? $field->value : $field->plural()) : $field->counted($counts[$field->value]),
            $changed,
        );
        $kinds = [];
        foreach ([LockItemKind::Show, LockItemKind::Season, LockItemKind::Episode, LockItemKind::Movie] as $kind) {
            if (($items[$kind->value] ?? 0) > 0) {
                $kinds[] = $kind->counted($items[$kind->value]);
            }
        }

        return $fields === [] || $kinds === [] ? '' : ($each ? 'the ' : '') . ListWords::joined($fields) . ' of ' . ListWords::joined($kinds);
    }

    /**
     * The row's summary of what a run did, such as "The title of 1 movie is locked".
     *
     * @param array<string, int> $items by kind
     * @param array<string, int> $counts by field
     * @param string $done What was done, as "locked".
     */
    public static function summary(array $items, array $counts, string $done, bool $dryRun): string
    {
        $several = array_sum($items) > 1 || count(array_filter($counts)) > 1 || max([0, ...$counts]) > 1;

        return ucfirst(self::of($items, $counts)) . ($dryRun ? ' would be ' : ($several ? ' are ' : ' is ')) . $done;
    }

    /** @return list<string> what a plan leaves of a series on a server of this connection type, and why */
    public static function left(LockPlan $plan, string $type): array
    {
        $app = ConnectionTypeCatalog::label($type);
        $lines = [];
        foreach (LockField::cases() as $field) {
            $count = $plan->already[$field->value] ?? 0;
            if ($count > 0) {
                $lines[] = $field->counted($count) . ($count === 1 ? ' is locked in ' . $app . ' already and stays so.' : ' are locked in ' . $app . ' already and stay so.');
            }
        }
        foreach (LockField::cases() as $field) {
            $count = $plan->empty[$field->value] ?? 0;
            if ($count > 0) {
                $lines[] = $field->counted($count) . ($count === 1 ? ' is empty in ' . $app . ', or only a number that it makes up such as Episode 5, and stays open.' : ' are empty in ' . $app . ', or only a number that it makes up such as Episode 5, and stay open.');
            }
        }
        $another = count($plan->another);
        $unmatched = count($plan->unmatched);
        if ($another + $unmatched > 0) {
            $parts = [...($another > 0 ? [CountFormatter::format($another) . ' as another episode'] : []), ...($unmatched > 0 ? [CountFormatter::format($unmatched) . ' with no match'] : [])];
            $lines[] = CountFormatter::withNoun($another + $unmatched, 'episode is skipped.', 'episodes are skipped.') . ' ' . $app . ' shows ' . ListWords::joined($parts) . '.';
        }
        if ($plan->anotherWork) {
            $lines[] = ($app === 'Emby' ? 'An ' : 'A ') . $app . self::SHOWN_AS_ANOTHER_WORK;
        }
        if ($plan->unmatchedMovies > 0) {
            $lines[] = $plan->unmatchedMovies === 1 ? $app . ' has no match for the movie, so it is skipped.' : $app . ' has no match for ' . CountFormatter::withNoun($plan->unmatchedMovies, 'movie', 'movies') . ', so they are skipped.';
        }
        if ($plan->changed > 0) {
            $lines[] = CountFormatter::withNoun($plan->changed, 'file is skipped, because ' . $app . ' shows another item for it than at the last sync.', 'files are skipped, because ' . $app . ' shows other items for them than at the last sync.') . ' Run ' . NameMark::of('Get Latest from All ' . $app . ' Libraries') . '.';
        }
        if ($plan->unseen > 0) {
            $lines[] = CountFormatter::withNoun($plan->unseen, 'item is skipped, because the dry run did not show it as it is now.', 'items are skipped, because the dry run did not show them as they are now.');
        }

        return $lines;
    }

    /** @return list<string> what an unlock leaves of a series on a server of this connection type, and why */
    public static function kept(UnlockPlan $plan, string $type): array
    {
        $app = ConnectionTypeCatalog::label($type);
        $lines = [];
        if ($plan->theirs > 0) {
            $lines[] = CountFormatter::withNoun($plan->theirs, 'text was changed in ' . $app . ' since and stays locked.', 'texts were changed in ' . $app . ' since and stay locked.');
        }
        if ($plan->others > 0) {
            $lines[] = CountFormatter::withNoun($plan->others, 'lock was set in ' . $app . ' or by another app and stays.', 'locks were set in ' . $app . ' or by another app and stay.');
        }
        if ($plan->elsewhere > 0) {
            $lines[] = self::elsewhere($app);
        }

        return $lines;
    }

    /**
     * @param array<string, int> $counts
     * @return list<string>
     */
    private static function words(array $counts): array
    {
        $words = [];
        foreach (LockField::cases() as $field) {
            if (($counts[$field->value] ?? 0) > 0) {
                $words[] = $field->counted($counts[$field->value]);
            }
        }

        return $words;
    }
}
