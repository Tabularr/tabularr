<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\NameMark;

/** The words, phrases and trigger labels a history search matches. */
final class TaskHistorySearch
{
    /** How a run started and from where, by the job's origin. */
    public const array TRIGGER_LABELS = [
        'manual' => 'Started manually',
        'search-bar' => 'Started manually from the search bar',
        'scan-all' => 'Started manually by ' . NameMark::OPEN . 'Scan Libraries' . NameMark::CLOSE,
        'schedule-manual' => 'Started manually from its schedule',
        'cli' => 'Started manually from the command line',
        'read-detailed-retry' => 'Started manually by ' . NameMark::OPEN . 'Read Detailed MediaInfo and Run Again' . NameMark::CLOSE,
        'schedule' => 'Started on schedule',
        'schedule-catchup' => 'Started on schedule as a catch-up run',
        'auto' => 'Started automatically',
        'auto-missing' => 'Started automatically',
        'watch' => 'Started automatically after files changed',
        'recent-changes' => 'Started automatically by ' . NameMark::OPEN . 'Get Recent Changes from Managers and Servers' . NameMark::CLOSE,
        'script' => 'Started automatically by a script trigger',
        'external' => 'Started automatically by the API',
    ];

    /**
     * How a run started and from where, from its origin, such as "Started automatically by the API".
     * A label the caller chose that differs from the origin follows in parentheses, as in
     * "Started automatically by the API (servarr)", so no label reads as a person or a schedule.
     */
    public static function startedLabel(string $origin, string $label = ''): string
    {
        $descriptor = ConnectionTypes::find($origin);
        $text = $descriptor !== null ? self::connectionLabel($descriptor) : null;
        $text ??= self::TRIGGER_LABELS[$origin] ?? 'Started by ' . ucfirst($origin);
        $label = trim($label);

        return $label !== '' && $label !== $origin ? $text . ' (' . $label . ')' : $text;
    }

    /** @return list<string> Whitespace separates words outside double quotes. */
    public static function words(string $search): array
    {
        $count = preg_match_all('/"([^"]*)"|([^\s"]+)/u', $search, $matches, PREG_SET_ORDER);
        if ($count === false) {
            return [$search];
        }
        $words = [];
        foreach ($matches as $match) {
            $phrase = $match[1] ?? '';
            $word = $phrase !== '' ? $phrase : ($match[2] ?? '');
            if (trim($word) !== '') {
                $words[] = $word;
            }
        }

        return array_values(array_unique($words));
    }

    /** @return list<string> Origins whose displayed label contains this word or phrase. */
    public static function origins(string $word): array
    {
        $labels = self::TRIGGER_LABELS;
        foreach (ConnectionTypes::all() as $descriptor) {
            $text = self::connectionLabel($descriptor);
            if ($text !== null) {
                $labels[$descriptor->type] = $text;
            }
        }

        // A label marks the names it holds, so the search reads its words alone.
        return array_keys(array_filter($labels, static fn(string $label): bool => stripos(NameMark::plain($label), $word) !== false));
    }

    /**
     * The label of a run that a connection's webhook started, such as "Started automatically by
     * a Sonarr import", or null for a role whose webhook starts no run.
     */
    private static function connectionLabel(ConnectionTypeDescriptor $descriptor): ?string
    {
        return match ($descriptor->role) {
            ConnectionRole::MediaManager => 'Started automatically by a ' . $descriptor->label . ' import',
            ConnectionRole::SubtitleManager => 'Started automatically by a ' . $descriptor->label . ' download',
            default => null,
        };
    }
}
