<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskQueueRepository;

/**
 * Who asked for a queued scan that later launches joined, as a sentence such as "Sonarr asked for
 * this scan 41 times and the file watcher 12 times.", for the task list and the task monitor. A
 * scan one launch queued has no line. See {@see TaskQueueRepository::joinQueuedScan()}.
 */
final class ScanSources
{
    /** What the sentence calls the scan the launches asked for, on the card of a queued scan. */
    public const string THIS_SCAN = 'this scan';

    /**
     * What the sentence calls the scan the launches asked for, on the card of a running scan that
     * takes in the folders of queued scans, because the line before it names those folders.
     */
    public const string THOSE_FOLDERS = 'a scan of those folders';

    /**
     * Who asked, for each source that is not a connection, by trigger source, written as it
     * reads inside a sentence. A schedule's scan and a scan from the command line can wait and
     * take launches in, so their own source is counted in the line and has a name here too.
     */
    private const array NAMES = [
        'manual' => 'a person',
        'search-bar' => 'a search',
        'scan-all' => 'Scan Libraries',
        'schedule' => 'a schedule',
        'schedule-catchup' => 'a schedule catching up',
        'schedule-manual' => 'a schedule a person ran',
        'cli' => 'the command line',
        'auto' => 'Tabularr',
        'auto-missing' => 'Check Files on Disk',
        'watch' => 'the file watcher',
        'recent-changes' => 'Get Recent Changes from Managers and Servers',
        'script' => 'a script trigger',
        'external' => 'the API',
    ];

    /**
     * The sentence that says who asked for the scan and how many times, the most first, or ''
     * when one launch queued it.
     *
     * @param array<string, int> $joins the launches that joined the job, by trigger source
     */
    public static function line(TaskJob $job, array $joins): string
    {
        return $joins === [] ? '' : self::words(self::counts($job, $joins));
    }

    /**
     * The launches of each source in a queued scan, the one that queued it and those that joined it.
     *
     * @param array<string, int> $joins the launches that joined the job, by trigger source
     * @return array<string, int>
     */
    public static function counts(TaskJob $job, array $joins): array
    {
        $counts = $joins;
        $counts[$job->triggerSource] = ($counts[$job->triggerSource] ?? 0) + 1;

        return $counts;
    }

    /**
     * The counts as one sentence, the most first, as in "Sonarr asked for this scan 41 times, the
     * file watcher 12 times, and a person once." Each count follows its name with the word
     * "times", so a name that ends in a word such as "Disk" never reads as if the number were part
     * of it.
     *
     * @param array<string, int> $counts launches by trigger source
     * @param string $scan what the sentence calls the scan, {@see THIS_SCAN} or {@see THOSE_FOLDERS}
     */
    public static function words(array $counts, string $scan = self::THIS_SCAN): string
    {
        $counts = array_filter($counts, static fn(int $launches): bool => $launches > 0);
        if ($counts === []) {
            return '';
        }
        arsort($counts);
        $parts = [];
        foreach ($counts as $source => $launches) {
            $times = self::times($launches);
            $parts[] = $parts === []
                ? ucfirst(self::name((string) $source)) . ' asked for ' . $scan . ' ' . $times
                : self::name((string) $source) . ' ' . $times;
        }

        return ListWords::joined($parts) . '.';
    }

    /** How many times, as "once", "twice", or "41 times". */
    private static function times(int $launches): string
    {
        return match ($launches) {
            1 => 'once',
            2 => 'twice',
            default => CountFormatter::format($launches) . ' times',
        };
    }

    /** Who asked, a connection's label for Sonarr, Radarr, Lidarr, or Bazarr. */
    private static function name(string $source): string
    {
        return self::NAMES[$source] ?? ConnectionTypes::find($source)->label ?? ucfirst($source);
    }
}
